<?php

namespace App\Services\Media;

use Cloudinary\Api\ApiResponse;
use Cloudinary\Cloudinary;
use Closure;
use InvalidArgumentException;
use RuntimeException;

final class CloudinarySdkClient implements CloudinaryClientContract
{
    /** @param (Closure(): Cloudinary)|null $sdkFactory */
    public function __construct(private readonly ?Closure $sdkFactory = null) {}

    public function upload(mixed $contents, array $options): array
    {
        return $this->response($this->sdk()->uploadApi()->upload($contents, $options));
    }

    public function destroy(string $publicId, array $options): array
    {
        return $this->response($this->sdk()->uploadApi()->destroy($publicId, $options));
    }

    public function lookupAsset(string $publicId): ?array
    {
        return $this->lookupAssets([$publicId])[$publicId];
    }

    public function lookupAssets(array $publicIds): array
    {
        if (! array_is_list($publicIds) || $publicIds === [] || count($publicIds) > 100) {
            throw new InvalidArgumentException('Cloudinary lookup requires one to 100 unique public IDs.');
        }
        foreach ($publicIds as $publicId) {
            if (! is_string($publicId) || $publicId === '' || trim($publicId) !== $publicId) {
                throw new InvalidArgumentException('Cloudinary lookup requires normalized public IDs.');
            }
        }
        if (count(array_unique($publicIds)) !== count($publicIds)) {
            throw new InvalidArgumentException('Cloudinary lookup requires unique public IDs.');
        }

        $response = $this->response($this->sdk()->adminApi()->assetsByIds($publicIds, [
            'resource_type' => 'image',
            'type' => 'upload',
            'context' => true,
            'tags' => true,
            'metadata' => true,
        ]));

        if (! isset($response['resources']) || ! is_array($response['resources']) || ! array_is_list($response['resources'])) {
            throw new RuntimeException('Cloudinary asset lookup returned an invalid resources list.');
        }

        $assets = array_fill_keys($publicIds, null);
        foreach ($response['resources'] as $asset) {
            $publicId = is_array($asset) ? ($asset['public_id'] ?? null) : null;
            if (! is_string($publicId) || ! array_key_exists($publicId, $assets)
                || $assets[$publicId] !== null
                || ($asset['resource_type'] ?? null) !== 'image'
                || ($asset['type'] ?? null) !== 'upload') {
                throw new RuntimeException('Cloudinary asset lookup returned an unexpected resource.');
            }
            $assets[$publicId] = $asset;
        }

        return $assets;
    }

    private function sdk(): Cloudinary
    {
        if ($this->sdkFactory !== null) {
            return ($this->sdkFactory)();
        }

        $url = config('media.cloudinary_url');

        if (! is_string($url) || trim($url) === '') {
            throw new RuntimeException('CLOUDINARY_URL must be configured before Cloudinary media can be used.');
        }

        return new Cloudinary($url);
    }

    /** @return array<string, mixed> */
    private function response(ApiResponse $response): array
    {
        return $response->getArrayCopy();
    }
}
