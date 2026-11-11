<?php

namespace App\Services\Media;

interface CloudinaryClientContract
{
    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function upload(mixed $contents, array $options): array;

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function destroy(string $publicId, array $options): array;

    /**
     * @return array<string, mixed>|null
     */
    public function lookupAsset(string $publicId): ?array;

    /**
     * @param  list<string>  $publicIds  One to 100 exact public IDs.
     * @return array<string, array<string, mixed>|null>  Every requested ID is present; null confirms absence.
     */
    public function lookupAssets(array $publicIds): array;
}
