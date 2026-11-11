<?php

namespace App\Console\Commands;

use App\Services\Media\CloudinaryClientContract;
use App\Services\Media\CloudinaryPublicMediaService;
use App\Services\Media\MediaKeyGenerator;
use App\Services\Media\PublicMediaReference;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class CloudinaryIntegrationProbe extends Command
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    protected $signature = 'media:cloudinary-integration-probe {--upload : Explicitly allow one live Cloudinary upload} {--cleanup : Delete only the verified asset created by this run}';

    protected $description = 'Manually verify Cloudinary upload, exact asset lookup, ownership metadata and delivery URL';

    public function handle(
        CloudinaryPublicMediaService $media,
        CloudinaryClientContract $client,
        MediaKeyGenerator $keys,
        PublicMediaReference $references,
    ): int {
        if (! $this->configurationIsValid()) {
            $this->error('Cloudinary public driver and CLOUDINARY_URL credentials are required.');

            return self::FAILURE;
        }

        if ($this->option('cleanup') && ! $this->option('upload')) {
            $this->error('--cleanup requires --upload.');

            return self::FAILURE;
        }

        if (! $this->option('upload')) {
            $this->info('Configuration is valid. No Cloudinary request was made. Pass --upload to run the live probe.');

            return self::SUCCESS;
        }

        $stream = tmpfile();
        if ($stream === false) {
            $this->error('Unable to create the temporary probe image.');

            return self::FAILURE;
        }

        try {
            $bytes = base64_decode(self::PNG, true);
            if ($bytes === false || fwrite($stream, $bytes) !== strlen($bytes) || ! fflush($stream)) {
                throw new RuntimeException('Unable to prepare the probe image.');
            }

            $path = stream_get_meta_data($stream)['uri'] ?? null;
            if (! is_string($path) || ! is_file($path)) {
                throw new RuntimeException('Probe image path is unavailable.');
            }

            $key = $keys->cloudinarySmoke('png');
            $reference = $media->canonicalReference($key);
            $publicId = $references->cloudinaryPublicId($reference);
            if (! preg_match('~^mizuki/system/smoke/[0-9a-f-]{36}$~', $publicId)) {
                throw new RuntimeException('Probe identifier is outside its isolated namespace.');
            }

            // Same three context keys as catalog migration, with an unmistakably probe-only identity.
            $marker = [
                'mizuki_migration' => 'catalog_media_integration_probe_v1',
                'mizuki_product_image_id' => 'probe-'.basename($publicId),
                'mizuki_source_sha256' => hash('sha256', $bytes),
            ];
            $this->line('Probe reference: '.$reference);
            $this->line('Probe public_id: '.$publicId);

            // The adapter forces overwrite=false; a timeout here may still have created an asset.
            $object = $media->put($key, $path, 'image/png', 'cloudinary-integration-probe.png', [
                'filename' => 'cloudinary-integration-probe.png',
                'context' => $marker,
            ]);
            if ($object->key !== $reference) {
                throw new RuntimeException('Upload returned a different canonical reference.');
            }

            $asset = $client->lookupAsset($publicId);
            $this->assertAsset($asset, $publicId, $marker, strlen($bytes));

            $url = $media->url($reference);
            if (filter_var($url, FILTER_VALIDATE_URL) === false
                || ! str_starts_with($url, 'https://')
                || ! str_contains($url, '/image/upload/')
                || ! str_ends_with($url, $publicId)) {
                throw new RuntimeException('Generated delivery URL is invalid.');
            }

            $this->table(['Field', 'Value'], [
                ['canonical reference', $reference],
                ['public_id', $publicId],
                ['delivery URL', $url],
                ['bytes', $asset['bytes']],
                ['width', $asset['width']],
                ['height', $asset['height']],
                ['format', $asset['format']],
            ]);

            if ($this->option('cleanup')) {
                // No caller-supplied ID is accepted, and only an exact verified lookup may reach deletion.
                try {
                    if (! $media->delete($reference)) {
                        throw new RuntimeException('Cloudinary did not confirm probe cleanup.');
                    }
                } catch (Throwable) {
                    $this->error('Verified probe asset cleanup was requested but not confirmed; inspect it manually.');

                    return self::FAILURE;
                }
                $this->info('Verified probe asset cleanup succeeded.');
            } else {
                $this->warn('Probe asset retained. No cleanup was requested.');
            }

            return self::SUCCESS;
        } catch (Throwable) {
            // Do not expose SDK exception text: it may contain credentials or request URLs.
            $this->error('Probe failed or could not verify ownership. No automatic cleanup was attempted; the probe asset may exist.');

            return self::FAILURE;
        } finally {
            fclose($stream);
        }
    }

    private function configurationIsValid(): bool
    {
        if (config('media.public_driver', 'local') !== 'cloudinary') {
            return false;
        }

        $url = config('media.cloudinary_url');
        $parts = is_string($url) && $url !== '' ? parse_url($url) : false;

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'cloudinary'
            && ! empty($parts['user'])
            && ! empty($parts['pass'])
            && ! empty($parts['host']);
    }

    /** @param array<string, string> $marker */
    private function assertAsset(?array $asset, string $publicId, array $marker, int $expectedBytes): void
    {
        if ($asset === null
            || ($asset['public_id'] ?? null) !== $publicId
            || ($asset['resource_type'] ?? null) !== 'image'
            || ($asset['type'] ?? null) !== 'upload'
            || ($asset['context']['custom'] ?? null) !== $marker
            || ($asset['format'] ?? null) !== 'png'
            || ($asset['bytes'] ?? null) !== $expectedBytes
            || ($asset['width'] ?? null) !== 1
            || ($asset['height'] ?? null) !== 1) {
            throw new RuntimeException('Probe asset metadata or ownership does not match.');
        }
    }
}
