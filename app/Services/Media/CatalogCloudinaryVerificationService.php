<?php

namespace App\Services\Media;

use App\Repositories\CatalogMediaMigrationRepository;
use Cloudinary\Api\Exception\GeneralError;
use Cloudinary\Api\Exception\RateLimited;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use InvalidArgumentException;
use Throwable;
use UnexpectedValueException;

final class CatalogCloudinaryVerificationService
{
    private const LOOKUP_BATCH_SIZE = 100;

    private const MAX_LOOKUP_ATTEMPTS = 3;

    private const MAX_RETRY_DELAY_MS = 5000;

    public function __construct(
        private readonly CatalogMediaMigrationRepository $repository,
        private readonly CloudinaryClientContract $cloudinary,
        private readonly PublicMediaReference $references,
        private readonly ?Closure $sleep = null,
        private readonly ?Closure $jitter = null,
    ) {}

    /** @return array<string, mixed> */
    public function execute(int $limit = 50, ?int $fromId = null, ?int $toId = null): array
    {
        if ($limit < 1 || $limit > 100 || ($fromId !== null && $fromId < 1)
            || ($toId !== null && $toId < 1) || ($fromId !== null && $toId !== null && $fromId > $toId)) {
            throw new InvalidArgumentException('Use a limit of 1-100 and a valid positive Product ID range.');
        }
        if (! is_string(config('media.cloudinary_url')) || trim((string) config('media.cloudinary_url')) === '') {
            throw new InvalidArgumentException('CLOUDINARY_URL must be configured for asset lookup.');
        }

        $productIds = $this->repository->productIds($limit, $fromId, $toId, []);
        $images = $this->repository->images($productIds);
        $result = array_fill_keys([
            'images_inspected', 'cloudinary_references', 'verified_assets', 'missing_assets',
            'ownership_conflicts', 'lookup_errors', 'rate_limit_errors', 'network_timeout_errors',
            'server_errors', 'general_api_errors', 'local_references', 'external_references',
            'invalid_references',
        ], 0);
        $result['products_inspected'] = $productIds->count();
        $result['stopped_early'] = false;
        $result['items'] = [];
        $pending = [];

        foreach ($images as $image) {
            $result['images_inspected']++;
            $reference = (string) $image->image_url;
            if (! str_starts_with($reference, 'cloudinary:')) {
                $status = $this->nonCloudinaryStatus($reference);
                $result[$status]++;

                continue;
            }

            $result['cloudinary_references']++;
            try {
                $publicId = $this->references->cloudinaryPublicId($reference);
                if (preg_match('~^mizuki/products/[1-9][0-9]*/(?:gallery|variants/[1-9][0-9]*)/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$~i', $publicId) !== 1) {
                    throw new InvalidArgumentException('Not a catalog public ID.');
                }
            } catch (InvalidArgumentException) {
                $this->record($result, $image->id, $image->product_id, 'invalid_references');

                continue;
            }

            $pending[$publicId][] = $image;
        }

        foreach (array_chunk(array_keys($pending), self::LOOKUP_BATCH_SIZE) as $publicIds) {
            try {
                $assets = $this->lookupWithRetry($publicIds);
            } catch (Throwable $exception) {
                $kind = $this->lookupFailureKind($exception);
                foreach ($publicIds as $publicId) {
                    foreach ($pending[$publicId] as $image) {
                        $this->record($result, $image->id, $image->product_id, 'lookup_errors');
                        if ($kind !== null) {
                            $result[$kind]++;
                        }
                    }
                }
                $result['stopped_early'] = true;

                break;
            }

            foreach ($publicIds as $publicId) {
                foreach ($pending[$publicId] as $image) {
                    $asset = $assets[$publicId];
                    if ($asset === null) {
                        $this->record($result, $image->id, $image->product_id, 'missing_assets');
                    } elseif (! $this->matchesOwnership($asset, $publicId, (int) $image->id)) {
                        $this->record($result, $image->id, $image->product_id, 'ownership_conflicts');
                    } else {
                        $result['verified_assets']++;
                    }
                }
            }
        }

        return $result;
    }

    /** @param list<string> $publicIds @return array<string, array<string, mixed>|null> */
    private function lookupWithRetry(array $publicIds): array
    {
        for ($attempt = 1; $attempt <= self::MAX_LOOKUP_ATTEMPTS; $attempt++) {
            try {
                $assets = $this->cloudinary->lookupAssets($publicIds);
                if (count($assets) !== count($publicIds)) {
                    throw new UnexpectedValueException('Bulk Cloudinary lookup returned an incomplete map.');
                }
                foreach ($publicIds as $publicId) {
                    if (! array_key_exists($publicId, $assets)
                        || ($assets[$publicId] !== null && ! is_array($assets[$publicId]))) {
                        throw new UnexpectedValueException('Bulk Cloudinary lookup returned an invalid asset map.');
                    }
                }

                return $assets;
            } catch (Throwable $exception) {
                if ($attempt === self::MAX_LOOKUP_ATTEMPTS || ! $this->isTransient($exception)
                    || ! $this->waitBeforeRetry($exception, $attempt)) {
                    throw $exception;
                }
            }
        }

        throw new UnexpectedValueException('Bulk Cloudinary lookup exhausted its attempts.');
    }

    private function isTransient(Throwable $exception): bool
    {
        if ($exception instanceof RateLimited || $exception instanceof GeneralError || $exception instanceof ConnectException) {
            return true;
        }
        if (! $exception instanceof RequestException) {
            return false;
        }

        $status = $exception->getResponse()?->getStatusCode();

        return $status === null || $status === 429 || $status >= 500;
    }

    private function waitBeforeRetry(Throwable $exception, int $attempt): bool
    {
        $retryAfter = $this->retryAfterMilliseconds($exception);
        if ($retryAfter !== null && $retryAfter > self::MAX_RETRY_DELAY_MS) {
            return false;
        }
        $jitter = ($this->jitter ?? static fn (): int => random_int(0, 250))();
        $delay = min(self::MAX_RETRY_DELAY_MS, 1000 * (2 ** ($attempt - 1)) + max(0, min(250, (int) $jitter)));
        $delay = max($delay, $retryAfter ?? 0);
        ($this->sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        })($delay);

        return true;
    }

    private function retryAfterMilliseconds(Throwable $exception): ?int
    {
        if (! $exception instanceof RequestException || $exception->getResponse() === null) {
            return null;
        }
        $header = trim($exception->getResponse()->getHeaderLine('Retry-After'));
        if ($header === '') {
            return null;
        }
        if (ctype_digit($header)) {
            $seconds = ltrim($header, '0');

            return strlen($seconds) > 1 || (int) $seconds > 5
                ? self::MAX_RETRY_DELAY_MS + 1 : (int) $seconds * 1000;
        }
        $time = strtotime($header);

        if ($time === false) {
            return self::MAX_RETRY_DELAY_MS + 1;
        }
        $seconds = max(0, $time - time());

        return $seconds > 5 ? self::MAX_RETRY_DELAY_MS + 1 : $seconds * 1000;
    }

    private function lookupFailureKind(Throwable $exception): ?string
    {
        if ($exception instanceof RateLimited
            || ($exception instanceof RequestException && $exception->getResponse()?->getStatusCode() === 429)) {
            return 'rate_limit_errors';
        }
        if ($exception instanceof ConnectException
            || ($exception instanceof RequestException && $exception->getResponse() === null)) {
            return 'network_timeout_errors';
        }
        if ($exception instanceof GeneralError) {
            return 'general_api_errors';
        }
        if ($exception instanceof RequestException && ($exception->getResponse()?->getStatusCode() ?? 0) >= 500) {
            return 'server_errors';
        }

        return null;
    }

    private function nonCloudinaryStatus(string $reference): string
    {
        if (trim($reference) === '') {
            return 'local_references';
        }

        if (preg_match('~^https?://~i', $reference) === 1) {
            $host = strtolower((string) parse_url($reference, PHP_URL_HOST));
            $localHosts = array_filter([
                strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
                strtolower((string) parse_url((string) config('filesystems.disks.public.url'), PHP_URL_HOST)),
                'localhost',
                '127.0.0.1',
            ]);

            return in_array($host, $localHosts, true) && str_starts_with((string) parse_url($reference, PHP_URL_PATH), '/storage/')
                ? 'local_references'
                : 'external_references';
        }

        return 'local_references';
    }

    /** @param array<string, mixed> $asset */
    private function matchesOwnership(array $asset, string $publicId, int $imageId): bool
    {
        if (($asset['public_id'] ?? null) !== $publicId
            || ($asset['resource_type'] ?? null) !== 'image'
            || ($asset['type'] ?? null) !== 'upload') {
            return false;
        }

        $context = $asset['context']['custom'] ?? null;

        return is_array($context)
            && ($context['mizuki_migration'] ?? null) === 'catalog_media_migration_v1'
            && ($context['mizuki_product_image_id'] ?? null) === (string) $imageId
            && is_string($context['mizuki_source_sha256'] ?? null)
            && preg_match('/^[a-f0-9]{64}$/', $context['mizuki_source_sha256']) === 1;
    }

    /** @param array<string, mixed> $result */
    private function record(array &$result, mixed $imageId, mixed $productId, string $status): void
    {
        $result[$status]++;
        $result['items'][] = ['image_id' => (int) $imageId, 'product_id' => (int) $productId, 'status' => $status];
    }
}
