<?php

namespace App\Services\Media;

use App\Models\ProductImage;
use App\Repositories\CatalogMediaMigrationRepository;
use Cloudinary\Api\Exception\AlreadyExists;
use Cloudinary\Api\Exception\GeneralError;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

final class CatalogMediaMigrationService
{
    private const ALLOWED_EXTENSIONS = ['jpg', 'png', 'webp'];

    private const OWNERSHIP_MARKER_TYPE = 'catalog_media_migration_v1';

    public function __construct(
        private readonly CatalogMediaMigrationRepository $repository,
        private readonly PublicMediaServiceContract $publicMedia,
        private readonly CloudinaryClientContract $cloudinary,
        private readonly PublicMediaReference $references,
        private readonly MediaKeyGenerator $keys,
        private readonly FilesystemManager $filesystems,
    ) {}

    /**
     * @param  list<int>  $productIds
     * @return array<string, mixed>
     */
    public function execute(
        int $limit = 50,
        ?int $fromId = null,
        ?int $toId = null,
        array $productIds = [],
        bool $dryRun = false,
    ): array {
        $this->assertConfiguration($limit, $fromId, $toId, $productIds);

        $selectedProductIds = $this->repository->productIds($limit, $fromId, $toId, $productIds);
        $images = $this->repository->images($selectedProductIds);
        $result = $this->emptyResult($dryRun, $selectedProductIds->count(), $images->count());
        $seenSources = [];

        foreach ($images as $image) {
            $source = $this->localSource((string) $image->image_url);
            $status = $source['status'];

            if ($status !== 'eligible') {
                $this->recordSkip($result, $image, $status);

                continue;
            }

            $path = $source['path'];
            $extension = $source['extension'];
            $sourceIdentity = strtolower(str_replace('\\', '/', $path));
            if (isset($seenSources[$sourceIdentity])) {
                $result['duplicate_sources']++;
            }
            $seenSources[$sourceIdentity] = true;

            $result['eligible']++;
            $result['planned_uploads']++;
            $result['planned_db_updates']++;
            $result['planned_source_bytes'] += filesize($path) ?: 0;

            if ($dryRun) {
                $this->record($result, $image, 'planned');

                continue;
            }

            $this->migrateImage($image, $path, $source['source_reference'], $extension, $result);
        }

        return $result;
    }

    /** @param array<string, mixed> $result */
    private function migrateImage(ProductImage $image, string $path, string $sourceReference, string $extension, array &$result): void
    {
        $expectedReference = (string) $image->image_url;
        $snapshot = null;

        try {
            try {
                $source = $this->snapshotSource($path);
                $snapshot = $source['handle'];
                $sourceSha256 = $source['sha256'];
                $bytes = $source['bytes'];
                $key = $this->keys->catalogMigration(
                    (int) $image->id,
                    (int) $image->product_id,
                    $image->product_variant_id === null ? null : (int) $image->product_variant_id,
                    $sourceReference,
                    $sourceSha256,
                    $extension,
                );
                $canonicalReference = $this->references->cloudinaryFromLocal($key);
                $publicId = $this->references->cloudinaryPublicId($canonicalReference);
                $marker = [
                    'mizuki_migration' => self::OWNERSHIP_MARKER_TYPE,
                    'mizuki_product_image_id' => (string) $image->id,
                    'mizuki_source_sha256' => $sourceSha256,
                ];
                $filename = $this->multipartFilename($sourceReference, $extension);
            } catch (Throwable) {
                $result['failed_uploads']++;
                $result['failures']++;
                $this->record($result, $image, 'upload_failed', 'Catalog source could not be prepared before upload.');

                return;
            }

            try {
                $object = $this->publicMedia->put(
                    key: $key,
                    contents: $source['path'],
                    mimeType: $source['mime_type'],
                    originalName: basename($path),
                    options: ['context' => $marker, 'filename' => $filename],
                );
                if ($object->key !== $canonicalReference) {
                    throw new UnexpectedValueException('Public media upload returned an unexpected canonical reference.');
                }
                $result['successful_uploads']++;
                $result['total_source_bytes_uploaded'] += $bytes;
            } catch (Throwable $exception) {
                if (! $this->mayHaveUploaded($exception)) {
                    $result['failed_uploads']++;
                    $result['failures']++;
                    $this->record($result, $image, 'upload_failed', 'Catalog upload failed.');

                    return;
                }

                $ownership = $this->ownershipStatus($publicId, $marker);
                if ($ownership !== 'owned') {
                    $result[$ownership === 'conflict' ? 'ownership_conflicts' : 'unresolved_uploads']++;
                    $result['manual_reconciliation_required']++;
                    $result['failures']++;
                    $this->record($result, $image, $ownership === 'conflict' ? 'ownership_conflict' : 'upload_unresolved');

                    return;
                }

                $result['reconciled_uploads']++;
            }

            try {
                if ($this->repository->replaceReference($image, $expectedReference, $canonicalReference)) {
                    $result['db_updates']++;
                    $this->record($result, $image, 'migrated', reference: $canonicalReference);

                    return;
                }

                if ($this->repository->currentReference($image) === $canonicalReference) {
                    $this->record($result, $image, 'already_migrated', reference: $canonicalReference);

                    return;
                }
            } catch (Throwable) {
                $result['db_failures']++;
                $result['manual_reconciliation_required']++;
                $result['failures']++;
                $this->record($result, $image, 'manual_reconciliation_required', 'Database state could not be verified after upload.');

                return;
            }

            $result['db_failures']++;
            $result['manual_reconciliation_required']++;
            $result['failures']++;
            $this->record($result, $image, 'manual_reconciliation_required', 'Product image changed before its migrated reference could be saved.');
        } finally {
            if (is_resource($snapshot)) {
                fclose($snapshot);
            }
        }
    }

    /** @return array{handle: resource, path: string, sha256: string, bytes: int, mime_type: ?string} */
    private function snapshotSource(string $path): array
    {
        $source = @fopen($path, 'rb');
        if ($source === false) {
            throw new RuntimeException('Catalog source could not be opened.');
        }

        $snapshot = tmpfile();
        if ($snapshot === false) {
            fclose($source);
            throw new RuntimeException('Catalog source snapshot could not be created.');
        }

        try {
            $sourceStats = fstat($source);
            $expectedBytes = $sourceStats['size'] ?? null;
            if (! is_int($expectedBytes) || $expectedBytes < 0 || $expectedBytes === PHP_INT_MAX) {
                throw new RuntimeException('Catalog source size could not be determined.');
            }

            $bytes = stream_copy_to_stream($source, $snapshot, $expectedBytes + 1);
            if ($bytes === false || $bytes !== $expectedBytes || fgetc($source) !== false || ! fflush($snapshot)) {
                throw new RuntimeException('Catalog source snapshot is incomplete.');
            }

            $snapshotPath = stream_get_meta_data($snapshot)['uri'] ?? null;
            if (! is_string($snapshotPath) || ! is_file($snapshotPath)) {
                throw new RuntimeException('Catalog source snapshot path is unavailable.');
            }

            $sha256 = hash_file('sha256', $snapshotPath);
            if ($sha256 === false) {
                throw new RuntimeException('Catalog source snapshot could not be hashed.');
            }

            return [
                'handle' => $snapshot,
                'path' => $snapshotPath,
                'sha256' => $sha256,
                'bytes' => $bytes,
                'mime_type' => mime_content_type($snapshotPath) ?: null,
            ];
        } catch (Throwable $exception) {
            fclose($snapshot);
            throw $exception;
        } finally {
            fclose($source);
        }
    }

    private function multipartFilename(string $sourceReference, string $extension): string
    {
        $basename = basename(str_replace('\\', '/', $sourceReference));
        $sourceExtension = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
        $sourceExtension = in_array($sourceExtension, ['jpeg', 'jpe'], true) ? 'jpg' : $sourceExtension;
        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true) || $sourceExtension !== $extension) {
            throw new InvalidArgumentException('Catalog source filename has an unsupported extension.');
        }

        $stem = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo($basename, PATHINFO_FILENAME));
        $stem = trim((string) $stem, '-');
        if ($stem === '') {
            $stem = 'catalog-image';
        }

        return substr($stem, 0, 120).'.'.$extension;
    }

    private function mayHaveUploaded(Throwable $exception): bool
    {
        if ($exception instanceof AlreadyExists || $exception instanceof GeneralError || $exception instanceof ConnectException
            || $exception instanceof UnexpectedValueException) {
            return true;
        }

        return $exception instanceof RequestException
            && ($exception->getResponse() === null || $exception->getResponse()->getStatusCode() >= 500);
    }

    /** @param array<string, string> $marker */
    private function ownershipStatus(string $publicId, array $marker): string
    {
        try {
            $asset = $this->cloudinary->lookupAsset($publicId);
        } catch (Throwable) {
            return 'unresolved';
        }

        if ($asset === null) {
            return 'missing';
        }
        if (($asset['public_id'] ?? null) !== $publicId
            || ($asset['resource_type'] ?? null) !== 'image'
            || ($asset['type'] ?? null) !== 'upload') {
            return 'unresolved';
        }

        $context = $asset['context']['custom'] ?? null;
        if (! is_array($context)) {
            return 'conflict';
        }
        foreach ($marker as $key => $expected) {
            if (($context[$key] ?? null) !== $expected) {
                return 'conflict';
            }
        }

        return 'owned';
    }

    /**
     * @return array{status: string, path?: string, source_reference?: string, extension?: string}
     */
    private function localSource(string $reference): array
    {
        $reference = trim(str_replace('\\', '/', $reference));
        if ($reference === '') {
            return ['status' => 'missing_source'];
        }
        if (str_starts_with($reference, 'cloudinary:')) {
            return ['status' => 'already_cloudinary'];
        }
        if (str_starts_with($reference, 'private/') || str_starts_with($reference, 'staging/')) {
            return ['status' => 'non_public'];
        }

        $relative = $this->relativePublicPath($reference);
        if ($relative === null) {
            return ['status' => 'external'];
        }
        if ($relative === '' || str_contains($relative, '../') || str_starts_with($relative, '..')) {
            return ['status' => 'unsupported'];
        }

        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        $extension = in_array($extension, ['jpeg', 'jpe'], true) ? 'jpg' : $extension;
        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            return ['status' => 'unsupported'];
        }

        $disk = $this->publicDisk();
        if (! $disk->exists($relative)) {
            return ['status' => 'missing_source'];
        }

        $root = realpath($disk->path(''));
        $path = realpath($disk->path($relative));
        if ($root === false || $path === false || ! str_starts_with(strtolower($path), strtolower(rtrim($root, '\\/')).DIRECTORY_SEPARATOR)) {
            return ['status' => 'unsupported'];
        }
        if (! is_file($path) || ! is_readable($path)) {
            return ['status' => 'missing_source'];
        }

        return ['status' => 'eligible', 'path' => $path, 'source_reference' => $relative, 'extension' => $extension];
    }

    private function relativePublicPath(string $reference): ?string
    {
        if (preg_match('~^https?://~i', $reference) === 1) {
            $host = strtolower((string) parse_url($reference, PHP_URL_HOST));
            $localHosts = array_filter([
                strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
                strtolower((string) parse_url((string) config('filesystems.disks.public.url'), PHP_URL_HOST)),
                'localhost',
                '127.0.0.1',
            ]);
            $path = (string) parse_url($reference, PHP_URL_PATH);
            if (! in_array($host, $localHosts, true) || ! str_starts_with($path, '/storage/')) {
                return null;
            }

            return ltrim(substr($path, strlen('/storage/')), '/');
        }

        $publicRoot = str_replace('\\', '/', storage_path('app/public'));
        if (preg_match('~^[A-Za-z]:/~', $reference) === 1) {
            if (! str_starts_with(strtolower($reference), strtolower($publicRoot).'/')) {
                return null;
            }

            return ltrim(substr($reference, strlen($publicRoot)), '/');
        }

        $reference = preg_replace('~^/?storage/~i', '', $reference) ?? $reference;

        return ltrim($reference, '/');
    }

    /** @param list<int> $productIds */
    private function assertConfiguration(int $limit, ?int $fromId, ?int $toId, array $productIds): void
    {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Batch limit must be between 1 and 100 products.');
        }
        if ($fromId !== null && $fromId < 1 || $toId !== null && $toId < 1) {
            throw new InvalidArgumentException('Product ID range values must be positive integers.');
        }
        if ($fromId !== null && $toId !== null && $fromId > $toId) {
            throw new InvalidArgumentException('Product ID range start cannot exceed its end.');
        }
        if (count($productIds) > 100 || collect($productIds)->contains(fn (int $id): bool => $id < 1)) {
            throw new InvalidArgumentException('Product ID list must contain at most 100 positive integers.');
        }
        if (config('media.public_driver') !== 'cloudinary') {
            throw new InvalidArgumentException('MEDIA_PUBLIC_DRIVER must be cloudinary for catalog migration.');
        }
        if (! is_string(config('media.cloudinary_url')) || trim((string) config('media.cloudinary_url')) === '') {
            throw new InvalidArgumentException('CLOUDINARY_URL must be configured for catalog migration.');
        }
    }

    private function publicDisk(): FilesystemAdapter
    {
        return $this->filesystems->disk((string) config('media.public_disk', 'public'));
    }

    /** @return array<string, mixed> */
    private function emptyResult(bool $dryRun, int $products, int $images): array
    {
        return [
            'dry_run' => $dryRun,
            'products_inspected' => $products,
            'image_records_inspected' => $images,
            'eligible' => 0,
            'already_cloudinary' => 0,
            'missing_source' => 0,
            'non_public' => 0,
            'external' => 0,
            'unsupported' => 0,
            'skipped' => 0,
            'duplicate_sources' => 0,
            'planned_uploads' => 0,
            'planned_db_updates' => 0,
            'planned_source_bytes' => 0,
            'successful_uploads' => 0,
            'failed_uploads' => 0,
            'reconciled_uploads' => 0,
            'unresolved_uploads' => 0,
            'ownership_conflicts' => 0,
            'manual_reconciliation_required' => 0,
            'db_updates' => 0,
            'db_failures' => 0,
            'compensated_failures' => 0,
            'compensation_failures' => 0,
            'failures' => 0,
            'total_source_bytes_uploaded' => 0,
            'items' => [],
        ];
    }

    /** @param array<string, mixed> $result */
    private function recordSkip(array &$result, ProductImage $image, string $status): void
    {
        $result[$status]++;
        $result['skipped']++;
        $this->record($result, $image, $status);
    }

    /** @param array<string, mixed> $result */
    private function record(
        array &$result,
        ProductImage $image,
        string $status,
        ?string $message = null,
        ?string $reference = null,
    ): void {
        $result['items'][] = array_filter([
            'image_id' => (int) $image->id,
            'product_id' => (int) $image->product_id,
            'variant_id' => $image->product_variant_id === null ? null : (int) $image->product_variant_id,
            'status' => $status,
            'message' => $message,
            'reference' => $reference,
        ], fn (mixed $value): bool => $value !== null);
    }
}
