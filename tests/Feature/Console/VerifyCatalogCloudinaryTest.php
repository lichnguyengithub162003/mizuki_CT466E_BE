<?php

use App\Models\ProductImage;
use App\Repositories\CatalogMediaMigrationRepository;
use App\Services\Media\CloudinaryClientContract;
use App\Services\Media\CatalogCloudinaryVerificationService;
use App\Services\Media\PublicMediaReference;
use Cloudinary\Api\Exception\AuthorizationRequired;
use Cloudinary\Api\Exception\GeneralError;
use Cloudinary\Api\Exception\RateLimited;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    config()->set('media.cloudinary_url', 'cloudinary://key:secret@test-cloud');
});

function verificationImage(int $id, int $productId, string $reference): ProductImage
{
    $image = new ProductImage;
    $image->setRawAttributes(['id' => $id, 'product_id' => $productId, 'image_url' => $reference], true);

    return $image;
}

/** @param list<ProductImage> $images */
function verificationRepository(array $images, int $limit = 50, ?int $fromId = null, ?int $toId = null): void
{
    $productIds = collect($images)->pluck('product_id')->unique()->sort()->values();
    $repository = Mockery::mock(CatalogMediaMigrationRepository::class);
    $repository->shouldReceive('productIds')->once()->with($limit, $fromId, $toId, [])->andReturn($productIds);
    $repository->shouldReceive('images')->once()->andReturn(collect($images));
    $repository->shouldNotReceive('replaceReference', 'currentReference', 'referenceInUse');
    app()->instance(CatalogMediaMigrationRepository::class, $repository);
}

function verificationAsset(string $publicId, int $imageId): array
{
    return [
        'public_id' => $publicId,
        'resource_type' => 'image',
        'type' => 'upload',
        'context' => ['custom' => [
            'mizuki_migration' => 'catalog_media_migration_v1',
            'mizuki_product_image_id' => (string) $imageId,
            'mizuki_source_sha256' => str_repeat('a', 64),
        ]],
    ];
}

function verificationClient(): CloudinaryClientContract
{
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('upload', 'destroy', 'lookupAsset');
    app()->instance(CloudinaryClientContract::class, $client);

    return $client;
}

function verificationService(CloudinaryClientContract $client, ?Closure $sleep = null): CatalogCloudinaryVerificationService
{
    return new CatalogCloudinaryVerificationService(
        app(CatalogMediaMigrationRepository::class),
        $client,
        app(PublicMediaReference::class),
        $sleep,
        static fn (): int => 0,
    );
}

test('verified catalog asset passes and reports counters', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$publicId)], 1, 10, 10);
    verificationClient()->shouldReceive('lookupAssets')->once()->with([$publicId])->andReturn([$publicId => verificationAsset($publicId, 42)]);

    expect(Artisan::call('media:verify-catalog-cloudinary', ['--limit' => 1, '--from-id' => 10, '--to-id' => 10]))->toBe(0);
    expect(Artisan::output())->toContain('verified_assets', 'cloudinary_references', 'products_inspected');
});

test('missing Cloudinary asset fails without deletion', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$publicId)]);
    verificationClient()->shouldReceive('lookupAssets')->once()->with([$publicId])->andReturn([$publicId => null]);

    expect(Artisan::call('media:verify-catalog-cloudinary'))->toBe(1);
    expect(Artisan::output())->toContain('missing_assets');
});

test('ownership mismatch fails', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$publicId)]);
    $asset = verificationAsset($publicId, 99);
    verificationClient()->shouldReceive('lookupAssets')->once()->with([$publicId])->andReturn([$publicId => $asset]);

    expect(Artisan::call('media:verify-catalog-cloudinary'))->toBe(1);
    expect(Artisan::output())->toContain('ownership_conflicts');
});

test('missing or malformed ownership hash cannot pass', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$publicId)]);
    $asset = verificationAsset($publicId, 42);
    $asset['context']['custom']['mizuki_source_sha256'] = 'not-a-sha256';
    verificationClient()->shouldReceive('lookupAssets')->once()->with([$publicId])->andReturn([$publicId => $asset]);

    expect(Artisan::call('media:verify-catalog-cloudinary'))->toBe(1);
    expect(Artisan::output())->toContain('ownership_conflicts');
});

test('invalid catalog reference fails before lookup', function (): void {
    verificationRepository([verificationImage(42, 10, 'cloudinary:mizuki/system/smoke/11111111-1111-4111-8111-111111111111')]);
    verificationClient()->shouldNotReceive('lookupAssets');

    expect(Artisan::call('media:verify-catalog-cloudinary'))->toBe(1);
    expect(Artisan::output())->toContain('invalid_references');
});

test('lookup failure stops the batch and returns nonzero', function (): void {
    $first = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    $second = 'mizuki/products/10/gallery/22222222-2222-4222-8222-222222222222';
    verificationRepository([
        verificationImage(42, 10, 'cloudinary:'.$first),
        verificationImage(43, 10, 'cloudinary:'.$second),
    ]);
    verificationClient()->shouldReceive('lookupAssets')->once()->with([$first, $second])->andThrow(new RuntimeException('lookup failed'));

    expect(Artisan::call('media:verify-catalog-cloudinary'))->toBe(1);
    expect(Artisan::output())->toContain('lookup_errors', 'Stopped after a lookup error');
});

test('mixed batch counts local and external separately without marking them missing', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([
        verificationImage(42, 10, 'cloudinary:'.$publicId),
        verificationImage(43, 10, '/storage/products/example.jpg'),
        verificationImage(44, 10, 'https://example.org/image.jpg'),
    ]);
    verificationClient()->shouldReceive('lookupAssets')->once()->with([$publicId])->andReturn([$publicId => verificationAsset($publicId, 42)]);

    expect(Artisan::call('media:verify-catalog-cloudinary'))->toBe(0);
    expect(Artisan::output())
        ->toMatch('/\|\s*local_references\s*\|\s*1\s*\|/')
        ->toMatch('/\|\s*external_references\s*\|\s*1\s*\|/')
        ->toMatch('/\|\s*missing_assets\s*\|\s*0\s*\|/');
});

test('bulk verification uses at most 100 exact IDs per Admin request', function (): void {
    $images = [];
    $assets = [];
    for ($index = 1; $index <= 201; $index++) {
        $publicId = sprintf('mizuki/products/10/gallery/%08x-1111-4111-8111-446655440000', $index);
        $imageId = 1000 + $index;
        $images[] = verificationImage($imageId, 10, 'cloudinary:'.$publicId);
        $assets[$publicId] = verificationAsset($publicId, $imageId);
    }
    verificationRepository($images, 1, 10, 10);
    $chunks = [];
    $client = verificationClient();
    $client->shouldReceive('lookupAssets')->times(3)->andReturnUsing(
        function (array $requested) use ($assets, &$chunks): array {
            $chunks[] = $requested;

            return array_intersect_key($assets, array_flip($requested));
        },
    );

    $result = verificationService($client)->execute(1, 10, 10);
    expect(array_map('count', $chunks))->toBe([100, 100, 1])
        ->and($result['images_inspected'])->toBe(201)
        ->and($result['verified_assets'])->toBe(201)
        ->and($result['missing_assets'])->toBe(0);
});

test('bulk partial response marks the absent requested asset missing without retry', function (): void {
    $first = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    $second = 'mizuki/products/10/gallery/22222222-2222-4222-8222-222222222222';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$first), verificationImage(43, 10, 'cloudinary:'.$second)]);
    $client = verificationClient();
    $client->shouldReceive('lookupAssets')->once()->with([$first, $second])
        ->andReturn([$first => verificationAsset($first, 42), $second => null]);

    $result = verificationService($client)->execute();
    expect($result['verified_assets'])->toBe(1)
        ->and($result['missing_assets'])->toBe(1)
        ->and($result['lookup_errors'])->toBe(0)
        ->and($result['stopped_early'])->toBeFalse();
});

test('rate limit is retried only twice with bounded exponential backoff', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$publicId)]);
    $client = verificationClient();
    $attempts = 0;
    $delays = [];
    $client->shouldReceive('lookupAssets')->times(3)->with([$publicId])->andReturnUsing(
        function () use (&$attempts, $publicId): array {
            $attempts++;
            if ($attempts < 3) {
                throw new RateLimited('temporary rate limit');
            }

            return [$publicId => verificationAsset($publicId, 42)];
        },
    );
    $sleep = static function (int $milliseconds) use (&$delays): void {
        $delays[] = $milliseconds;
    };

    $result = verificationService($client, $sleep)->execute();
    expect($delays)->toBe([1000, 2000])
        ->and($result['verified_assets'])->toBe(1)
        ->and($result['lookup_errors'])->toBe(0);
});

test('network timeout exhaustion stops without classifying assets as missing', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$publicId)]);
    $client = verificationClient();
    $client->shouldReceive('lookupAssets')->times(3)->with([$publicId])
        ->andThrow(new ConnectException('timeout', new Request('GET', 'https://api.cloudinary.com')));
    $delays = [];
    $sleep = static function (int $milliseconds) use (&$delays): void {
        $delays[] = $milliseconds;
    };

    $result = verificationService($client, $sleep)->execute();
    expect($delays)->toBe([1000, 2000])
        ->and($result['lookup_errors'])->toBe(1)
        ->and($result['network_timeout_errors'])->toBe(1)
        ->and($result['missing_assets'])->toBe(0)
        ->and($result['ownership_conflicts'])->toBe(0)
        ->and($result['stopped_early'])->toBeTrue();
});

test('Retry-After is honored when a transport response exposes it', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$publicId)]);
    $client = verificationClient();
    $attempts = 0;
    $client->shouldReceive('lookupAssets')->twice()->with([$publicId])->andReturnUsing(
        function () use (&$attempts, $publicId): array {
            if (++$attempts === 1) {
                throw new RequestException('server unavailable', new Request('GET', 'https://api.cloudinary.com'),
                    new Response(503, ['Retry-After' => '2']));
            }

            return [$publicId => verificationAsset($publicId, 42)];
        },
    );
    $delays = [];
    $sleep = static function (int $milliseconds) use (&$delays): void {
        $delays[] = $milliseconds;
    };

    $result = verificationService($client, $sleep)->execute();
    expect($delays)->toBe([2000])
        ->and($result['verified_assets'])->toBe(1);
});

test('long Retry-After does not trigger unsafe retry', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$publicId)]);
    $client = verificationClient();
    $client->shouldReceive('lookupAssets')->once()->with([$publicId])
        ->andThrow(new RequestException('rate limited', new Request('GET', 'https://api.cloudinary.com'),
            new Response(429, ['Retry-After' => '60'])));
    $delays = [];
    $sleep = static function (int $milliseconds) use (&$delays): void {
        $delays[] = $milliseconds;
    };
    $result = verificationService($client, $sleep)->execute();
    expect($delays)->toBe([])
        ->and($result['rate_limit_errors'])->toBe(1)
        ->and($result['missing_assets'])->toBe(0);
});

test('server error retries are bounded and classified after exhaustion', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$publicId)]);
    $client = verificationClient();
    $client->shouldReceive('lookupAssets')->times(3)->with([$publicId])
        ->andThrow(new RequestException('server error', new Request('GET', 'https://api.cloudinary.com'), new Response(503)));
    $delays = [];
    $sleep = static function (int $milliseconds) use (&$delays): void {
        $delays[] = $milliseconds;
    };

    $result = verificationService($client, $sleep)->execute();
    expect($delays)->toBe([1000, 2000])
        ->and($result['lookup_errors'])->toBe(1)
        ->and($result['server_errors'])->toBe(1)
        ->and($result['missing_assets'])->toBe(0);
});

test('SDK general API error is not falsely labeled a proven HTTP server status', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$publicId)]);
    $client = verificationClient();
    $client->shouldReceive('lookupAssets')->times(3)->with([$publicId])->andThrow(new GeneralError('general API failure'));

    $result = verificationService($client, static function (int $milliseconds): void {})->execute();
    expect($result['general_api_errors'])->toBe(1)
        ->and($result['server_errors'])->toBe(0)
        ->and($result['lookup_errors'])->toBe(1);
});

test('authorization failure is not retried', function (): void {
    $publicId = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$publicId)]);
    $client = verificationClient();
    $client->shouldReceive('lookupAssets')->once()->with([$publicId])->andThrow(new AuthorizationRequired('auth failed'));

    $result = verificationService($client)->execute();
    expect($result['lookup_errors'])->toBe(1)
        ->and($result['rate_limit_errors'])->toBe(0)
        ->and($result['network_timeout_errors'])->toBe(0)
        ->and($result['server_errors'])->toBe(0);
});

test('malformed bulk map is a lookup error rather than confirmed missing', function (): void {
    $first = 'mizuki/products/10/gallery/11111111-1111-4111-8111-111111111111';
    $second = 'mizuki/products/10/gallery/22222222-2222-4222-8222-222222222222';
    verificationRepository([verificationImage(42, 10, 'cloudinary:'.$first), verificationImage(43, 10, 'cloudinary:'.$second)]);
    $client = verificationClient();
    $client->shouldReceive('lookupAssets')->once()->with([$first, $second])
        ->andReturn([$first => verificationAsset($first, 42)]);

    $result = verificationService($client)->execute();
    expect($result['lookup_errors'])->toBe(2)
        ->and($result['missing_assets'])->toBe(0)
        ->and($result['verified_assets'])->toBe(0)
        ->and($result['stopped_early'])->toBeTrue();
});
