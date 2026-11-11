<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Repositories\CatalogMediaMigrationRepository;
use App\Services\Media\CatalogMediaMigrationService;
use App\Services\Media\CloudinaryClientContract;
use App\Services\Media\CloudinaryPublicMediaService;
use App\Services\Media\MediaKeyGenerator;
use App\Services\Media\MediaObject;
use App\Services\Media\MediaVisibility;
use App\Services\Media\PublicMediaReference;
use App\Services\Media\PublicMediaServiceContract;
use Cloudinary\Api\Exception\AlreadyExists;
use Cloudinary\Api\Exception\AuthorizationRequired;
use Cloudinary\Api\Exception\GeneralError;
use Cloudinary\Api\Exception\RateLimited;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');
    config()->set('app.url', 'http://localhost:8000');
    config()->set('media.public_driver', 'cloudinary');
    config()->set('media.public_disk', 'public');
    config()->set('media.cloudinary_url', 'cloudinary://key:secret@test-cloud');
});

/** @return array{product: Product, image: ProductImage, variant: ProductVariant|null} */
function catalogMigrationImage(string $reference, bool $withVariant = false): array
{
    $token = Str::lower(Str::random(10));
    $category = Category::query()->create([
        'name' => "Migration category {$token}",
        'slug' => "migration-category-{$token}",
        'is_active' => true,
    ]);
    $brand = Brand::query()->create([
        'name' => "Migration brand {$token}",
        'slug' => "migration-brand-{$token}",
        'is_active' => true,
    ]);
    $product = Product::query()->create([
        'category_id' => $category->id,
        'brand_id' => $brand->id,
        'name' => "Migration product {$token}",
        'slug' => "migration-product-{$token}",
        'is_active' => true,
        'is_featured' => false,
    ]);
    $variant = $withVariant ? ProductVariant::query()->create([
        'product_id' => $product->id,
        'name' => 'Variant',
        'sku' => 'MIGRATION-'.Str::upper($token),
        'price' => 100000,
        'weight' => 100,
        'sort_order' => 0,
        'is_active' => true,
    ]) : null;
    $image = ProductImage::query()->create([
        'product_id' => $product->id,
        'product_variant_id' => $variant?->id,
        'image_url' => $reference,
        'alt_text' => 'Migration alt text',
        'sort_order' => 7,
        'is_primary' => true,
    ]);

    return compact('product', 'image', 'variant');
}

function successfulCatalogMigrationMedia(int $expectedUploads = 1): MockInterface
{
    $references = app(PublicMediaReference::class);
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldReceive('put')->times($expectedUploads)->andReturnUsing(
        fn (string $key, mixed $contents, ?string $mimeType, ?string $originalName): MediaObject => new MediaObject(
            key: $references->cloudinaryFromLocal($key),
            visibility: MediaVisibility::Public,
            mimeType: $mimeType,
            extension: pathinfo($key, PATHINFO_EXTENSION),
            bytes: filesize($contents) ?: null,
            originalName: $originalName,
        ),
    );

    return $media;
}

/** @return array<string, mixed> */
function ownedCatalogMigrationAsset(string $publicId, ProductImage $image, string $contents): array
{
    return [
        'public_id' => $publicId,
        'resource_type' => 'image',
        'type' => 'upload',
        'context' => ['custom' => [
            'mizuki_migration' => 'catalog_media_migration_v1',
            'mizuki_product_image_id' => (string) $image->id,
            'mizuki_source_sha256' => hash('sha256', $contents),
        ]],
    ];
}

function interruptedCatalogMigrationMedia(Throwable $failure): MockInterface
{
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldReceive('put')->once()->andThrow($failure);
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);

    return $media;
}

function ownedCatalogLookup(ProductImage $image, string $contents): MockInterface
{
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('lookupAsset')->once()->andReturnUsing(
        fn (string $publicId): array => ownedCatalogMigrationAsset($publicId, $image, $contents),
    );
    app()->instance(CloudinaryClientContract::class, $client);

    return $client;
}

function expectCatalogCliCounter(string $output, string $metric, int $count): void
{
    expect($output)->toMatch('/\|\s*'.preg_quote($metric, '/').'\s*\|\s*'.$count.'\s*\|/');
}

test('catalog migration key is stable and changes with every source identity component', function (): void {
    Storage::disk('public')->put('catalog/products/key/a.jpg', 'first-image');
    $path = Storage::disk('public')->path('catalog/products/key/a.jpg');
    $firstHash = hash_file('sha256', $path);
    $keys = app(MediaKeyGenerator::class);
    $source = 'catalog/products/key/a.jpg';
    $key = $keys->catalogMigration(11, 21, null, $source, $firstHash, 'jpg');

    expect($keys->catalogMigration(11, 21, null, $source, $firstHash, 'jpg'))->toBe($key)
        ->and($keys->catalogMigration(12, 21, null, $source, $firstHash, 'jpg'))->not->toBe($key)
        ->and($keys->catalogMigration(11, 22, null, $source, $firstHash, 'jpg'))->not->toBe($key)
        ->and($keys->catalogMigration(11, 21, null, 'catalog/products/key/b.jpg', $firstHash, 'jpg'))->not->toBe($key)
        ->and($keys->catalogMigration(11, 21, 31, $source, $firstHash, 'jpg'))->not->toBe($key)
        ->and($keys->catalogMigration(11, 21, 32, $source, $firstHash, 'jpg'))
        ->not->toBe($keys->catalogMigration(11, 21, 31, $source, $firstHash, 'jpg'));

    Storage::disk('public')->put('catalog/products/key/a.jpg', 'changed-image');
    $changedHash = hash_file('sha256', $path);

    expect($keys->catalogMigration(11, 21, null, $source, $changedHash, 'jpg'))->not->toBe($key)
        ->and($key)->toMatch('~^public/products/21/gallery/[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.jpg$~')
        ->and($keys->catalogMigration(11, 21, 31, $source, $firstHash, 'jpg'))
        ->toMatch('~^public/products/21/variants/31/[0-9a-f-]{36}\.jpg$~')
        ->and(app(PublicMediaReference::class)->cloudinaryFromLocal($key))
        ->toBe('cloudinary:mizuki/'.substr($key, strlen('public/'), -strlen('.jpg')));
});

test('catalog migration retry reuses its key for equivalent local source references', function (): void {
    Storage::disk('public')->put('catalog/products/retry/1.jpg', 'retry-image');
    $context = catalogMigrationImage('http://localhost:8000/storage/catalog/products/retry/1.jpg');
    $uploadedKeys = [];
    $references = app(PublicMediaReference::class);
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldReceive('put')->twice()->andReturnUsing(
        function (string $key, mixed $contents, ?string $mimeType, ?string $originalName) use (&$uploadedKeys, $references): MediaObject {
            $uploadedKeys[] = $key;
            if (count($uploadedKeys) === 1) {
                throw new RuntimeException('Interrupted upload');
            }

            return new MediaObject(
                key: $references->cloudinaryFromLocal($key),
                visibility: MediaVisibility::Public,
                mimeType: $mimeType,
                extension: pathinfo($key, PATHINFO_EXTENSION),
                bytes: filesize($contents) ?: null,
                originalName: $originalName,
            );
        },
    );
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);

    $first = app(CatalogMediaMigrationService::class)->execute();
    expect($first['failed_uploads'])->toBe(1)
        ->and($context['image']->fresh()->image_url)
        ->toBe('http://localhost:8000/storage/catalog/products/retry/1.jpg');

    $context['image']->update(['image_url' => 'storage/catalog/products/retry/1.jpg']);
    $second = app(CatalogMediaMigrationService::class)->execute();

    expect($uploadedKeys)->toHaveCount(2)
        ->and($uploadedKeys[1])->toBe($uploadedKeys[0])
        ->and($second['db_updates'])->toBe(1)
        ->and($context['image']->fresh()->image_url)->toBe($references->cloudinaryFromLocal($uploadedKeys[0]));
});

test('catalog ownership context reaches the Cloudinary client and ordinary uploads have no migration marker', function (): void {
    Storage::disk('public')->put('catalog/products/marker/1.jpg', 'owned-image');
    $context = catalogMigrationImage('catalog/products/marker/1.jpg');
    $uploads = [];
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('upload')->twice()->andReturnUsing(
        function (mixed $contents, array $options) use (&$uploads): array {
            $uploads[] = $options;
            if (count($uploads) === 1) {
                expect(file_get_contents($contents))->toBe('owned-image');
            }

            return [
                'public_id' => $options['public_id'],
                'resource_type' => 'image',
                'format' => 'jpg',
                'bytes' => 11,
            ];
        },
    );
    $client->shouldNotReceive('destroy');
    app()->instance(CloudinaryClientContract::class, $client);
    $media = app(CloudinaryPublicMediaService::class);
    app()->instance(PublicMediaServiceContract::class, $media);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);
    $media->put(app(MediaKeyGenerator::class)->category(999, 'jpg'), 'ordinary-image', 'image/jpeg');

    expect($result['db_updates'])->toBe(1)
        ->and($uploads)->toHaveCount(2)
        ->and($uploads[0]['context'])->toBe([
            'mizuki_migration' => 'catalog_media_migration_v1',
            'mizuki_product_image_id' => (string) $context['image']->id,
            'mizuki_source_sha256' => hash('sha256', 'owned-image'),
        ])
        ->and($uploads[0]['public_id'])->toStartWith("mizuki/products/{$context['product']->id}/gallery/")
        ->and($uploads[0]['filename'])->toBe('1.jpg')
        ->and($uploads[1])->not->toHaveKey('context')
        ->and($uploads[1])->not->toHaveKey('filename');
});

test('catalog multipart filename uses a safe source basename and normalized extension', function (string $relative, string $expectedFilename): void {
    Storage::disk('public')->put($relative, 'filename-image');
    $context = catalogMigrationImage('storage/'.$relative);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('upload')->once()->andReturnUsing(
        function (mixed $contents, array $options) use ($relative, $expectedFilename, $context): array {
            expect($contents)->not->toBe(Storage::disk('public')->path($relative))
                ->and(file_get_contents($contents))->toBe('filename-image')
                ->and($options['filename'])->toBe($expectedFilename)
                ->and($options['filename'])->toMatch('/^[A-Za-z0-9_-]+\.(?:jpg|png|webp)$/')
                ->and($options['filename'])->not->toContain('..')
                ->and($options['filename'])->not->toContain('/')
                ->and($options['filename'])->not->toContain('\\')
                ->and($options['context']['mizuki_product_image_id'])->toBe((string) $context['image']->id)
                ->and($options['context']['mizuki_source_sha256'])->toBe(hash('sha256', 'filename-image'))
                ->and($options['overwrite'])->toBeFalse();

            return ['public_id' => $options['public_id'], 'resource_type' => 'image'];
        },
    );
    $client->shouldNotReceive('destroy');
    app()->instance(CloudinaryClientContract::class, $client);
    app()->instance(PublicMediaServiceContract::class, app(CloudinaryPublicMediaService::class));

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['db_updates'])->toBe(1);
})->with([
    'jpeg source' => ['catalog/products/filename/Beauty Set.JPEG', 'Beauty-Set.jpg'],
    'png source' => ['catalog/products/filename/Logo Final.PNG', 'Logo-Final.png'],
    'webp source' => ['catalog/products/filename/item_v2.webp', 'item_v2.webp'],
]);

test('catalog ownership context is stable on rerun and changes with image id or source content', function (): void {
    Storage::disk('public')->put('catalog/products/marker/retry.jpg', 'first-image');
    $first = catalogMigrationImage('catalog/products/marker/retry.jpg');
    $contexts = [];
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldReceive('put')->times(4)->andReturnUsing(
        function (string $key, mixed $contents, ?string $mimeType, ?string $originalName, array $options) use (&$contexts): MediaObject {
            $contexts[] = $options['context'];

            throw new RuntimeException('Simulated interrupted upload');
        },
    );
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);

    $migration = app(CatalogMediaMigrationService::class);
    $migration->execute(productIds: [$first['product']->id]);
    $migration->execute(productIds: [$first['product']->id]);

    Storage::disk('public')->put('catalog/products/marker/retry.jpg', 'changed-image');
    $migration->execute(productIds: [$first['product']->id]);

    $second = catalogMigrationImage('catalog/products/marker/retry.jpg');
    $migration->execute(productIds: [$second['product']->id]);

    expect($contexts)->toHaveCount(4)
        ->and($contexts[1])->toBe($contexts[0])
        ->and($contexts[2]['mizuki_source_sha256'])->not->toBe($contexts[0]['mizuki_source_sha256'])
        ->and($contexts[3]['mizuki_source_sha256'])->toBe($contexts[2]['mizuki_source_sha256'])
        ->and($contexts[3]['mizuki_product_image_id'])->not->toBe($contexts[2]['mizuki_product_image_id']);
});

test('catalog media dry-run plans local images without upload or database mutation', function (): void {
    Storage::disk('public')->put('catalog/products/101/1.jpg', 'dry-run-image');
    $sourceFiles = Storage::disk('public')->allFiles();
    $context = catalogMigrationImage('http://localhost:8000/storage/catalog/products/101/1.jpg');
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldNotReceive('put');
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    app()->instance(CloudinaryClientContract::class, $client);
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class)->makePartial();
    $repository->shouldNotReceive('replaceReference');
    $repository->shouldNotReceive('currentReference');
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $result = app(CatalogMediaMigrationService::class)->execute(dryRun: true);

    expect($result['products_inspected'])->toBe(1)
        ->and($result['image_records_inspected'])->toBe(1)
        ->and($result['eligible'])->toBe(1)
        ->and($result['planned_uploads'])->toBe(1)
        ->and($result['planned_db_updates'])->toBe(1)
        ->and($result['successful_uploads'])->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe($sourceFiles)
        ->and($context['image']->fresh()->image_url)->toBe($context['image']->image_url);
});

test('catalog upload hashes and uploads one immutable source snapshot', function (): void {
    $relative = 'catalog/products/snapshot/1.jpg';
    $originalBytes = 'original-snapshot-bytes';
    Storage::disk('public')->put($relative, $originalBytes);
    $context = catalogMigrationImage($relative);
    $snapshotPath = null;
    $references = app(PublicMediaReference::class);
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldReceive('put')->once()->andReturnUsing(
        function (string $key, mixed $contents, ?string $mimeType, ?string $originalName, array $options) use (&$snapshotPath, $relative, $originalBytes, $context, $references): MediaObject {
            $snapshotPath = $contents;
            expect($contents)->not->toBe(Storage::disk('public')->path($relative))
                ->and(file_get_contents($contents))->toBe($originalBytes)
                ->and($options['context']['mizuki_source_sha256'])->toBe(hash('sha256', $originalBytes))
                ->and($options['context']['mizuki_product_image_id'])->toBe((string) $context['image']->id)
                ->and($key)->toBe(app(MediaKeyGenerator::class)->catalogMigration(
                    $context['image']->id,
                    $context['product']->id,
                    null,
                    $relative,
                    hash('sha256', $originalBytes),
                    'jpg',
                ));
            Storage::disk('public')->put($relative, 'source-changed-after-snapshot');
            expect(file_get_contents($contents))->toBe($originalBytes);

            return new MediaObject(
                key: $references->cloudinaryFromLocal($key),
                visibility: MediaVisibility::Public,
                mimeType: $mimeType,
                extension: 'jpg',
                bytes: filesize($contents) ?: null,
                originalName: $originalName,
            );
        },
    );
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($snapshotPath)->toBeString();
    clearstatcache(true, $snapshotPath);
    expect($result['db_updates'])->toBe(1)
        ->and($result['total_source_bytes_uploaded'])->toBe(strlen($originalBytes))
        ->and(Storage::disk('public')->get($relative))->toBe('source-changed-after-snapshot')
        ->and(file_exists($snapshotPath))->toBeFalse();
});

test('catalog media migration skips already migrated and missing sources', function (): void {
    catalogMigrationImage('cloudinary:mizuki/products/1/gallery/550e8400-e29b-41d4-a716-446655440000');
    catalogMigrationImage('http://localhost:8000/storage/catalog/products/missing/1.jpg');
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldNotReceive('put');
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);

    $result = app(CatalogMediaMigrationService::class)->execute();

    expect($result['already_cloudinary'])->toBe(1)
        ->and($result['missing_source'])->toBe(1)
        ->and($result['skipped'])->toBe(2)
        ->and($result['db_updates'])->toBe(0);
});

test('successful migration preserves product and variant image metadata', function (): void {
    Storage::disk('public')->put('catalog/products/202/variant.png', 'variant-image');
    $context = catalogMigrationImage('/storage/catalog/products/202/variant.png', true);
    $media = successfulCatalogMigrationMedia();
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    app()->instance(CloudinaryClientContract::class, $client);

    $result = app(CatalogMediaMigrationService::class)->execute();
    $migrated = $context['image']->fresh();

    expect($result['successful_uploads'])->toBe(1)
        ->and($result['db_updates'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(0)
        ->and($migrated->image_url)->toMatch("~^cloudinary:mizuki/products/{$context['product']->id}/variants/{$context['variant']->id}/[0-9a-f-]{36}$~")
        ->and($migrated->product_id)->toBe($context['product']->id)
        ->and($migrated->product_variant_id)->toBe($context['variant']->id)
        ->and($migrated->alt_text)->toBe('Migration alt text')
        ->and($migrated->sort_order)->toBe(7)
        ->and($migrated->is_primary)->toBeTrue();
});

test('upload failure leaves the database reference unchanged and continues safely', function (): void {
    Storage::disk('public')->put('catalog/products/303/1.jpg', 'failed-upload');
    Storage::disk('public')->put('catalog/products/304/1.jpg', 'successful-upload');
    $failed = catalogMigrationImage('catalog/products/303/1.jpg');
    $succeeded = catalogMigrationImage('catalog/products/304/1.jpg');
    $attempt = 0;
    $references = app(PublicMediaReference::class);
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldReceive('put')->twice()->andReturnUsing(
        function (string $key, mixed $contents, ?string $mimeType, ?string $originalName) use (&$attempt, $references): MediaObject {
            if (++$attempt === 1) {
                throw new RuntimeException('Provider unavailable');
            }

            return new MediaObject(
                key: $references->cloudinaryFromLocal($key),
                visibility: MediaVisibility::Public,
                mimeType: $mimeType,
                extension: pathinfo($key, PATHINFO_EXTENSION),
                bytes: filesize($contents) ?: null,
                originalName: $originalName,
            );
        },
    );
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);

    $result = app(CatalogMediaMigrationService::class)->execute();

    expect($result['failed_uploads'])->toBe(1)
        ->and($result['successful_uploads'])->toBe(1)
        ->and($result['db_updates'])->toBe(1)
        ->and($failed['image']->fresh()->image_url)->toBe('catalog/products/303/1.jpg')
        ->and($succeeded['image']->fresh()->image_url)->toStartWith('cloudinary:mizuki/products/');
});

test('snapshot is released after upload failure', function (): void {
    Storage::disk('public')->put('catalog/products/snapshot/failure.jpg', 'snapshot-failure');
    $context = catalogMigrationImage('catalog/products/snapshot/failure.jpg');
    $snapshotPath = null;
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldReceive('put')->once()->andReturnUsing(
        function (string $key, mixed $contents) use (&$snapshotPath): never {
            $snapshotPath = $contents;
            throw new RuntimeException('Simulated upload failure');
        },
    );
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($snapshotPath)->toBeString();
    clearstatcache(true, $snapshotPath);
    expect($result['failed_uploads'])->toBe(1)
        ->and(file_exists($snapshotPath))->toBeFalse()
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/snapshot/failure.jpg');
});

test('interrupted or already existing catalog upload reconciles only an exactly owned asset', function (Throwable $failure): void {
    Storage::disk('public')->put('catalog/products/recovery/1.jpg', 'recovered-image');
    $context = catalogMigrationImage('catalog/products/recovery/1.jpg');
    interruptedCatalogMigrationMedia($failure);
    ownedCatalogLookup($context['image'], 'recovered-image');

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['successful_uploads'])->toBe(0)
        ->and($result['reconciled_uploads'])->toBe(1)
        ->and($result['db_updates'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(0)
        ->and($result['failures'])->toBe(0)
        ->and($context['image']->fresh()->image_url)->toStartWith('cloudinary:mizuki/products/');
})->with([
    'transport timeout' => [new ConnectException('timeout', new Request('POST', 'https://api.cloudinary.com'))],
    'asset already exists' => [new AlreadyExists('already exists')],
]);

test('wrong upload response reconciles only the exact expected and owned asset', function (string $lookupOutcome): void {
    Storage::disk('public')->put('catalog/products/recovery/response.jpg', 'response-image');
    $context = catalogMigrationImage('catalog/products/recovery/response.jpg');
    $expectedPublicId = null;
    $snapshotPath = null;
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('upload')->once()->andReturnUsing(
        function (mixed $contents, array $options) use (&$expectedPublicId, &$snapshotPath): array {
            $snapshotPath = $contents;
            $expectedPublicId = $options['public_id'];
            expect(hash_file('sha256', $contents))->toBe($options['context']['mizuki_source_sha256']);

            return ['public_id' => 'mizuki/products/other/gallery/wrong', 'resource_type' => 'image'];
        },
    );
    $client->shouldReceive('lookupAsset')->once()->andReturnUsing(
        function (string $publicId) use (&$expectedPublicId, $context, $lookupOutcome): array {
            expect($publicId)->toBe($expectedPublicId);
            if ($lookupOutcome === 'timeout') {
                throw new ConnectException('timeout', new Request('GET', 'https://api.cloudinary.com'));
            }
            if ($lookupOutcome === 'malformed') {
                return ['public_id' => 'another-asset'];
            }

            $asset = ownedCatalogMigrationAsset($publicId, $context['image'], 'response-image');
            if ($lookupOutcome === 'missing_marker') {
                unset($asset['context']['custom']['mizuki_source_sha256']);
            }

            return $asset;
        },
    );
    $client->shouldNotReceive('destroy');
    app()->instance(CloudinaryClientContract::class, $client);
    $media = app(CloudinaryPublicMediaService::class);
    app()->instance(PublicMediaServiceContract::class, $media);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($snapshotPath)->toBeString();
    clearstatcache(true, $snapshotPath);
    expect(file_exists($snapshotPath))->toBeFalse()
        ->and($result['successful_uploads'])->toBe(0)
        ->and($result['reconciled_uploads'])->toBe($lookupOutcome === 'owned' ? 1 : 0)
        ->and($result['db_updates'])->toBe($lookupOutcome === 'owned' ? 1 : 0)
        ->and($result['ownership_conflicts'])->toBe($lookupOutcome === 'missing_marker' ? 1 : 0)
        ->and($result['unresolved_uploads'])->toBe(in_array($lookupOutcome, ['timeout', 'malformed'], true) ? 1 : 0)
        ->and($result['manual_reconciliation_required'])->toBe($lookupOutcome === 'owned' ? 0 : 1)
        ->and($context['image']->fresh()->image_url)->toBe(
            $lookupOutcome === 'owned'
                ? 'cloudinary:'.$expectedPublicId
                : 'catalog/products/recovery/response.jpg',
        );
})->with([
    'owned' => ['owned'],
    'missing marker' => ['missing_marker'],
    'lookup timeout' => ['timeout'],
    'malformed lookup' => ['malformed'],
]);

test('missing asset after uncertain upload stays unresolved and leaves the local reference', function (): void {
    Storage::disk('public')->put('catalog/products/recovery/missing.jpg', 'missing-image');
    $context = catalogMigrationImage('catalog/products/recovery/missing.jpg');
    interruptedCatalogMigrationMedia(new ConnectException('timeout', new Request('POST', 'https://api.cloudinary.com')));
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('lookupAsset')->once()->andReturnNull();
    app()->instance(CloudinaryClientContract::class, $client);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['unresolved_uploads'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(1)
        ->and($result['reconciled_uploads'])->toBe(0)
        ->and($result['db_updates'])->toBe(0)
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/recovery/missing.jpg');
});

test('missing or incorrect ownership marker blocks reconciliation and deletion', function (string $markerChange): void {
    Storage::disk('public')->put('catalog/products/recovery/conflict.jpg', 'conflict-image');
    $context = catalogMigrationImage('catalog/products/recovery/conflict.jpg');
    interruptedCatalogMigrationMedia(new AlreadyExists('already exists'));
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('lookupAsset')->once()->andReturnUsing(
        function (string $publicId) use ($context, $markerChange): array {
            $asset = ownedCatalogMigrationAsset($publicId, $context['image'], 'conflict-image');
            if ($markerChange === 'missing') {
                unset($asset['context']['custom']['mizuki_source_sha256']);
            } else {
                $asset['context']['custom']['mizuki_product_image_id'] = 'other-image';
            }

            return $asset;
        },
    );
    app()->instance(CloudinaryClientContract::class, $client);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['ownership_conflicts'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(1)
        ->and($result['db_updates'])->toBe(0)
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/recovery/conflict.jpg');
})->with(['missing marker' => ['missing'], 'wrong marker' => ['wrong']]);

test('malformed or failed asset lookup stays unresolved', function (bool $throws): void {
    Storage::disk('public')->put('catalog/products/recovery/lookup.jpg', 'lookup-image');
    $context = catalogMigrationImage('catalog/products/recovery/lookup.jpg');
    interruptedCatalogMigrationMedia(new ConnectException('timeout', new Request('POST', 'https://api.cloudinary.com')));
    $client = Mockery::mock(CloudinaryClientContract::class);
    if ($throws) {
        $client->shouldReceive('lookupAsset')->once()->andThrow(new RuntimeException('lookup unavailable'));
    } else {
        $client->shouldReceive('lookupAsset')->once()->andReturn(['public_id' => 'another-asset']);
    }
    app()->instance(CloudinaryClientContract::class, $client);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['unresolved_uploads'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(1)
        ->and($result['db_updates'])->toBe(0)
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/recovery/lookup.jpg');
})->with(['lookup exception' => [true], 'malformed asset' => [false]]);

test('authentication rate limit and server lookup failures remain unresolved', function (Throwable $failure): void {
    Storage::disk('public')->put('catalog/products/recovery/provider.jpg', 'provider-image');
    $context = catalogMigrationImage('catalog/products/recovery/provider.jpg');
    interruptedCatalogMigrationMedia(new AlreadyExists('already exists'));
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('lookupAsset')->once()->andThrow($failure);
    app()->instance(CloudinaryClientContract::class, $client);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['unresolved_uploads'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(1)
        ->and($result['db_updates'])->toBe(0)
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/recovery/provider.jpg');
})->with([
    'authentication' => [new AuthorizationRequired('unauthorized')],
    'rate limit' => [new RateLimited('rate limited')],
    'server error' => [new GeneralError('server error')],
]);

test('migration never uploads external private or staging references', function (): void {
    catalogMigrationImage('https://cdn.example.test/product.jpg');
    catalogMigrationImage('private/refunds/1/evidence.jpg');
    catalogMigrationImage('staging/1/token/image.jpg');
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldNotReceive('put');
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);

    $result = app(CatalogMediaMigrationService::class)->execute();

    expect($result['external'])->toBe(1)
        ->and($result['non_public'])->toBe(2)
        ->and($result['skipped'])->toBe(3)
        ->and($result['db_updates'])->toBe(0);
});

test('database exception leaves the uploaded asset untouched when current DB state cannot be verified', function (): void {
    Storage::disk('public')->put('catalog/products/404/1.jpg', 'failed-database');
    $context = catalogMigrationImage('catalog/products/404/1.jpg');
    $snapshotPath = null;
    $references = app(PublicMediaReference::class);
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldReceive('put')->once()->andReturnUsing(
        function (string $key, mixed $contents, ?string $mimeType, ?string $originalName) use (&$snapshotPath, $references): MediaObject {
            $snapshotPath = $contents;

            return new MediaObject(
                key: $references->cloudinaryFromLocal($key),
                visibility: MediaVisibility::Public,
                mimeType: $mimeType,
                extension: pathinfo($key, PATHINFO_EXTENSION),
                bytes: filesize($contents) ?: null,
                originalName: $originalName,
            );
        },
    );
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);

    $repository = Mockery::mock(CatalogMediaMigrationRepository::class)->makePartial();
    $repository->shouldReceive('replaceReference')->once()->andThrow(new RuntimeException('Database unavailable'));
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $result = app(CatalogMediaMigrationService::class)->execute();

    expect($snapshotPath)->toBeString();
    clearstatcache(true, $snapshotPath);
    expect($result['db_failures'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(1)
        ->and($result['compensated_failures'])->toBe(0)
        ->and($result['compensation_failures'])->toBe(0)
        ->and($result['db_updates'])->toBe(0)
        ->and($result['items'][0]['status'])->toBe('manual_reconciliation_required')
        ->and($result['items'][0])->not->toHaveKey('reference')
        ->and(file_exists($snapshotPath))->toBeFalse()
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/404/1.jpg');
});

test('database read exception after CAS failure requires manual reconciliation without deletion', function (): void {
    Storage::disk('public')->put('catalog/products/cas/read-error.jpg', 'read-error-image');
    $context = catalogMigrationImage('catalog/products/cas/read-error.jpg');
    $media = successfulCatalogMigrationMedia();
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    app()->instance(CloudinaryClientContract::class, $client);
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class)->makePartial();
    $repository->shouldReceive('replaceReference')->once()->andReturn(false);
    $repository->shouldReceive('currentReference')->once()->andThrow(new RuntimeException('Database read unavailable'));
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['db_failures'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(1)
        ->and($result['compensation_failures'])->toBe(0)
        ->and($result['items'][0]['status'])->toBe('manual_reconciliation_required')
        ->and($result['items'][0])->not->toHaveKey('reference')
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/cas/read-error.jpg');
});

test('CAS failure is idempotent when the database already has the same canonical reference', function (): void {
    Storage::disk('public')->put('catalog/products/cas/same.jpg', 'same-image');
    $context = catalogMigrationImage('catalog/products/cas/same.jpg');
    $media = successfulCatalogMigrationMedia();
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    app()->instance(CloudinaryClientContract::class, $client);
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class)->makePartial();
    $repository->shouldReceive('replaceReference')->once()->andReturnUsing(
        function (ProductImage $image, string $expected, string $replacement): bool {
            ProductImage::query()->whereKey($image->id)->update(['image_url' => $replacement]);

            return false;
        },
    );
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['db_updates'])->toBe(0)
        ->and($result['db_failures'])->toBe(0)
        ->and($result['manual_reconciliation_required'])->toBe(0)
        ->and($result['compensated_failures'])->toBe(0)
        ->and($result['items'][0]['status'])->toBe('already_migrated')
        ->and($context['image']->fresh()->image_url)->toStartWith('cloudinary:mizuki/products/');
});

test('CAS failure with a different database reference keeps the asset for manual reconciliation', function (): void {
    Storage::disk('public')->put('catalog/products/cas/cleanup.jpg', 'cleanup-image');
    $context = catalogMigrationImage('catalog/products/cas/cleanup.jpg');
    $media = successfulCatalogMigrationMedia();
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    $client->shouldNotReceive('destroy');
    app()->instance(CloudinaryClientContract::class, $client);
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class)->makePartial();
    $repository->shouldReceive('replaceReference')->once()->andReturnUsing(
        function (ProductImage $image): bool {
            ProductImage::query()->whereKey($image->id)->update(['image_url' => 'https://example.test/new.jpg']);

            return false;
        },
    );
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['db_failures'])->toBe(1)
        ->and($result['failures'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(1)
        ->and($result['compensated_failures'])->toBe(0)
        ->and($result['compensation_failures'])->toBe(0)
        ->and($result['items'][0]['status'])->toBe('manual_reconciliation_required')
        ->and($result['items'][0])->not->toHaveKey('reference')
        ->and($context['image']->fresh()->image_url)->toBe('https://example.test/new.jpg');
});

test('CAS failure keeps a canonical asset referenced by another image', function (): void {
    Storage::disk('public')->put('catalog/products/cas/referenced.jpg', 'referenced-image');
    $context = catalogMigrationImage('catalog/products/cas/referenced.jpg');
    $media = successfulCatalogMigrationMedia();
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    $client->shouldNotReceive('destroy');
    app()->instance(CloudinaryClientContract::class, $client);
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class)->makePartial();
    $repository->shouldReceive('replaceReference')->once()->andReturnUsing(
        function (ProductImage $image, string $expected, string $replacement): bool {
            ProductImage::query()->whereKey($image->id)->update(['image_url' => 'https://example.test/new.jpg']);
            ProductImage::query()->create([
                'product_id' => $image->product_id,
                'product_variant_id' => null,
                'image_url' => $replacement,
                'alt_text' => 'Other reference',
                'sort_order' => 8,
                'is_primary' => false,
            ]);

            return false;
        },
    );
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['db_failures'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(1)
        ->and($result['compensation_failures'])->toBe(0)
        ->and($result['items'][0])->not->toHaveKey('reference')
        ->and(ProductImage::query()->where('alt_text', 'Other reference')->exists())->toBeTrue();
});

test('CAS failure requires manual reconciliation without ownership lookup or deletion', function (): void {
    Storage::disk('public')->put('catalog/products/cas/unowned.jpg', 'unowned-image');
    $context = catalogMigrationImage('catalog/products/cas/unowned.jpg');
    $media = successfulCatalogMigrationMedia();
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    $client->shouldNotReceive('destroy');
    app()->instance(CloudinaryClientContract::class, $client);
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class)->makePartial();
    $repository->shouldReceive('replaceReference')->once()->andReturn(false);
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['db_failures'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(1)
        ->and($result['compensation_failures'])->toBe(0)
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/cas/unowned.jpg');
});

test('CAS failure never attempts cleanup and preserves the current database reference', function (): void {
    Storage::disk('public')->put('catalog/products/cas/delete.jpg', 'delete-image');
    $context = catalogMigrationImage('catalog/products/cas/delete.jpg');
    $media = successfulCatalogMigrationMedia();
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    $client->shouldNotReceive('destroy');
    app()->instance(CloudinaryClientContract::class, $client);
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class)->makePartial();
    $repository->shouldReceive('replaceReference')->once()->andReturn(false);
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $result = app(CatalogMediaMigrationService::class)->execute(productIds: [$context['product']->id]);

    expect($result['db_failures'])->toBe(1)
        ->and($result['manual_reconciliation_required'])->toBe(1)
        ->and($result['compensation_failures'])->toBe(0)
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/cas/delete.jpg');
});

test('rerun after unresolved timeout reuses its deterministic key and reconciles without a new successful upload', function (): void {
    Storage::disk('public')->put('catalog/products/recovery/rerun.jpg', 'rerun-image');
    $context = catalogMigrationImage('catalog/products/recovery/rerun.jpg');
    $keys = [];
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldReceive('put')->twice()->andReturnUsing(
        function (string $key) use (&$keys): MediaObject {
            $keys[] = $key;

            throw count($keys) === 1
                ? new ConnectException('timeout', new Request('POST', 'https://api.cloudinary.com'))
                : new AlreadyExists('already exists');
        },
    );
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $lookups = 0;
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('lookupAsset')->twice()->andReturnUsing(
        function (string $publicId) use (&$lookups, $context): ?array {
            return ++$lookups === 1 ? null : ownedCatalogMigrationAsset($publicId, $context['image'], 'rerun-image');
        },
    );
    app()->instance(CloudinaryClientContract::class, $client);
    $migration = app(CatalogMediaMigrationService::class);

    $first = $migration->execute(productIds: [$context['product']->id]);
    $second = $migration->execute(productIds: [$context['product']->id]);

    expect($first['unresolved_uploads'])->toBe(1)
        ->and($first['manual_reconciliation_required'])->toBe(1)
        ->and($second['reconciled_uploads'])->toBe(1)
        ->and($second['manual_reconciliation_required'])->toBe(0)
        ->and($second['successful_uploads'])->toBe(0)
        ->and($second['db_updates'])->toBe(1)
        ->and($keys)->toHaveCount(2)
        ->and($keys[1])->toBe($keys[0]);
});

test('rerunning migration skips the canonical reference without a duplicate upload', function (): void {
    Storage::disk('public')->put('catalog/products/505/1.webp', 'idempotent-image');
    $context = catalogMigrationImage('storage/catalog/products/505/1.webp');
    $media = successfulCatalogMigrationMedia();
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);

    $first = app(CatalogMediaMigrationService::class)->execute();
    $second = app(CatalogMediaMigrationService::class)->execute();

    expect($first['db_updates'])->toBe(1)
        ->and($second['already_cloudinary'])->toBe(1)
        ->and($second['successful_uploads'])->toBe(0)
        ->and($context['image']->fresh()->image_url)->toStartWith('cloudinary:mizuki/products/');
});

test('catalog migration CLI exits successfully for a completed batch', function (): void {
    Storage::disk('public')->put('catalog/products/cli/success.jpg', 'cli-success');
    $context = catalogMigrationImage('catalog/products/cli/success.jpg');
    $media = successfulCatalogMigrationMedia();
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    app()->instance(CloudinaryClientContract::class, $client);

    $exitCode = Artisan::call('media:migrate-catalog', ['--apply' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($context['image']->fresh()->image_url)->toStartWith('cloudinary:mizuki/products/');
    expectCatalogCliCounter($output, 'db_updates', 1);
    expectCatalogCliCounter($output, 'failures', 0);
});

test('catalog migration CLI fails for a definite upload failure', function (): void {
    Storage::disk('public')->put('catalog/products/cli/upload-failure.jpg', 'cli-upload-failure');
    $context = catalogMigrationImage('catalog/products/cli/upload-failure.jpg');
    interruptedCatalogMigrationMedia(new RuntimeException('Provider rejected upload'));
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    app()->instance(CloudinaryClientContract::class, $client);

    $exitCode = Artisan::call('media:migrate-catalog', ['--apply' => true]);
    $output = Artisan::output();

    expect($exitCode)->not->toBe(0)
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/cli/upload-failure.jpg');
    expectCatalogCliCounter($output, 'failed_uploads', 1);
    expectCatalogCliCounter($output, 'failures', 1);
});

test('catalog migration CLI fails and displays unresolved counters after timeout', function (): void {
    Storage::disk('public')->put('catalog/products/cli/timeout.jpg', 'cli-timeout');
    $context = catalogMigrationImage('catalog/products/cli/timeout.jpg');
    interruptedCatalogMigrationMedia(new ConnectException('timeout', new Request('POST', 'https://api.cloudinary.com')));
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('lookupAsset')->once()->andReturnNull();
    app()->instance(CloudinaryClientContract::class, $client);

    $exitCode = Artisan::call('media:migrate-catalog', ['--apply' => true]);
    $output = Artisan::output();

    expect($exitCode)->not->toBe(0)
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/cli/timeout.jpg');
    expectCatalogCliCounter($output, 'unresolved_uploads', 1);
    expectCatalogCliCounter($output, 'manual_reconciliation_required', 1);
    expectCatalogCliCounter($output, 'failures', 1);
});

test('catalog migration CLI fails and displays ownership conflicts', function (): void {
    Storage::disk('public')->put('catalog/products/cli/conflict.jpg', 'cli-conflict');
    $context = catalogMigrationImage('catalog/products/cli/conflict.jpg');
    interruptedCatalogMigrationMedia(new AlreadyExists('already exists'));
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('lookupAsset')->once()->andReturnUsing(
        function (string $publicId) use ($context): array {
            $asset = ownedCatalogMigrationAsset($publicId, $context['image'], 'cli-conflict');
            unset($asset['context']['custom']['mizuki_source_sha256']);

            return $asset;
        },
    );
    app()->instance(CloudinaryClientContract::class, $client);

    $exitCode = Artisan::call('media:migrate-catalog', ['--apply' => true]);
    $output = Artisan::output();

    expect($exitCode)->not->toBe(0)
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/cli/conflict.jpg');
    expectCatalogCliCounter($output, 'ownership_conflicts', 1);
    expectCatalogCliCounter($output, 'manual_reconciliation_required', 1);
    expectCatalogCliCounter($output, 'failures', 1);
});

test('catalog migration CLI fails when CAS requires manual reconciliation', function (): void {
    Storage::disk('public')->put('catalog/products/cli/cas.jpg', 'cli-cas');
    $context = catalogMigrationImage('catalog/products/cli/cas.jpg');
    $media = successfulCatalogMigrationMedia();
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    app()->instance(CloudinaryClientContract::class, $client);
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class)->makePartial();
    $repository->shouldReceive('replaceReference')->once()->andReturn(false);
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $exitCode = Artisan::call('media:migrate-catalog', ['--apply' => true]);
    $output = Artisan::output();

    expect($exitCode)->not->toBe(0)
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/cli/cas.jpg');
    expectCatalogCliCounter($output, 'db_failures', 1);
    expectCatalogCliCounter($output, 'manual_reconciliation_required', 1);
    expectCatalogCliCounter($output, 'failures', 1);
});

test('catalog migration CLI defaults to dry-run and explicit dry-run never writes', function (array $options): void {
    Storage::disk('public')->put('catalog/products/cli/dry-run.jpg', 'cli-dry-run');
    $context = catalogMigrationImage('catalog/products/cli/dry-run.jpg');
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldNotReceive('put');
    $media->shouldNotReceive('delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('lookupAsset');
    $client->shouldNotReceive('upload');
    $client->shouldNotReceive('destroy');
    app()->instance(CloudinaryClientContract::class, $client);
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class)->makePartial();
    $repository->shouldNotReceive('replaceReference');
    $repository->shouldNotReceive('currentReference');
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $exitCode = Artisan::call('media:migrate-catalog', $options);
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($context['image']->fresh()->image_url)->toBe('catalog/products/cli/dry-run.jpg');
    expectCatalogCliCounter($output, 'planned_uploads', 1);
    expectCatalogCliCounter($output, 'db_updates', 0);
    expectCatalogCliCounter($output, 'failures', 0);
})->with([
    'default' => [[]],
    'explicit dry-run' => [['--dry-run' => true]],
]);

test('catalog migration CLI rejects conflicting flags before entering the migration service', function (): void {
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class);
    $repository->shouldNotReceive('productIds', 'images', 'replaceReference');
    app()->instance(CatalogMediaMigrationRepository::class, $repository);
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldNotReceive('put', 'delete');
    app()->instance(PublicMediaServiceContract::class, $media);

    $exitCode = Artisan::call('media:migrate-catalog', ['--apply' => true, '--dry-run' => true]);

    expect($exitCode)->not->toBe(0)
        ->and(Artisan::output())->toContain('Choose either --apply or --dry-run.');
});

test('catalog migration CLI suppresses sensitive exception details', function (): void {
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class);
    $repository->shouldReceive('productIds')->once()->andThrow(new RuntimeException(
        'CLOUDINARY_URL=cloudinary://key:private-secret@demo-cloud https://example.test/image?token=private-token',
    ));
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $exitCode = Artisan::call('media:migrate-catalog', ['--apply' => true]);
    $output = Artisan::output();

    expect($exitCode)->not->toBe(0)
        ->and($output)->toContain('Catalog migration failed.');
    foreach (['private-secret', 'private-token', 'CLOUDINARY_URL', 'https://example.test'] as $sensitive) {
        expect($output)->not->toContain($sensitive);
    }
});

test('catalog migration CLI preserves bounded Product filters in dry-run mode', function (): void {
    Storage::disk('public')->put('catalog/products/cli/first.jpg', 'first');
    Storage::disk('public')->put('catalog/products/cli/selected.jpg', 'selected');
    $first = catalogMigrationImage('catalog/products/cli/first.jpg');
    $selected = catalogMigrationImage('catalog/products/cli/selected.jpg');
    $media = Mockery::mock(PublicMediaServiceContract::class);
    $media->shouldNotReceive('put', 'delete');
    app()->instance(PublicMediaServiceContract::class, $media);
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class)->makePartial();
    $repository->shouldNotReceive('replaceReference');
    app()->instance(CatalogMediaMigrationRepository::class, $repository);

    $exitCode = Artisan::call('media:migrate-catalog', [
        '--limit' => 1,
        '--from-id' => $selected['product']->id,
        '--to-id' => $selected['product']->id,
        '--product' => [$selected['product']->id],
    ]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($first['image']->fresh()->image_url)->toBe('catalog/products/cli/first.jpg')
        ->and($selected['image']->fresh()->image_url)->toBe('catalog/products/cli/selected.jpg');
    expectCatalogCliCounter($output, 'products_inspected', 1);
    expectCatalogCliCounter($output, 'planned_uploads', 1);
    expectCatalogCliCounter($output, 'db_updates', 0);
});

test('catalog migration command validates bounded selection options', function (): void {
    $this->artisan('media:migrate-catalog', ['--limit' => 101, '--dry-run' => true])
        ->expectsOutput('Catalog migration options or configuration are invalid.')
        ->assertFailed();
});
