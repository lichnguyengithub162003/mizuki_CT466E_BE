<?php

use App\Services\Media\CloudinaryClientContract;
use Illuminate\Console\Command;

beforeEach(function (): void {
    config()->set([
        'media.public_driver' => 'cloudinary',
        'media.cloudinary_url' => 'cloudinary://key:secret@demo-cloud',
    ]);
});

function probeClient(array $changes = [], bool $allowDelete = false, bool $lookupFails = false): CloudinaryClientContract
{
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('upload')->once()->andReturnUsing(function (string $path, array $options): array {
        expect($path)->toBeString()->and(is_file($path))->toBeTrue();
        $bytes = file_get_contents($path);
        expect($bytes)->toBeString();
        expect($options['public_id'])->toMatch('~^mizuki/system/smoke/[0-9a-f-]{36}$~')
            ->and($options['filename'])->toBe('cloudinary-integration-probe.png')
            ->and($options['overwrite'])->toBeFalse()
            ->and($options['resource_type'])->toBe('image')
            ->and($options['type'])->toBe('upload')
            ->and($options['context']['mizuki_migration'])->toBe('catalog_media_integration_probe_v1')
            ->and($options['context']['mizuki_product_image_id'])->toStartWith('probe-')
            ->and($options['context']['mizuki_source_sha256'])->toBe(hash('sha256', $bytes));

        return [
            'public_id' => $options['public_id'],
            'resource_type' => 'image',
            'format' => 'png',
            'bytes' => strlen($bytes),
            'width' => 1,
            'height' => 1,
        ];
    });
    $lookup = $client->shouldReceive('lookupAsset')->once();
    if ($lookupFails) {
        $lookup->andThrow(new RuntimeException('temporary lookup failure'));
    } else {
        $lookup->andReturnUsing(function (string $publicId) use ($changes): ?array {
            $imageBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
            $marker = [
                'mizuki_migration' => 'catalog_media_integration_probe_v1',
                'mizuki_product_image_id' => 'probe-'.basename($publicId),
                'mizuki_source_sha256' => hash('sha256', $imageBytes),
            ];

            return array_replace_recursive([
                'public_id' => $publicId,
                'resource_type' => 'image',
                'type' => 'upload',
                'context' => ['custom' => $marker],
                'format' => 'png',
                'bytes' => strlen($imageBytes),
                'width' => 1,
                'height' => 1,
            ], $changes);
        });
    }
    if ($allowDelete) {
        $client->shouldReceive('destroy')->once()->andReturnUsing(function (string $publicId): array {
            expect($publicId)->toMatch('~^mizuki/system/smoke/[0-9a-f-]{36}$~');

            return ['result' => 'ok'];
        });
    } else {
        $client->shouldNotReceive('destroy');
    }

    return $client;
}

test('probe is read-only by default', function (): void {
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('upload', 'lookupAsset', 'destroy');
    app()->instance(CloudinaryClientContract::class, $client);

    $this->artisan('media:cloudinary-integration-probe')
        ->expectsOutputToContain('No Cloudinary request was made')
        ->assertExitCode(Command::SUCCESS);
});

test('probe rejects cleanup without upload', function (): void {
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('upload', 'lookupAsset', 'destroy');
    app()->instance(CloudinaryClientContract::class, $client);

    $this->artisan('media:cloudinary-integration-probe --cleanup')->assertExitCode(Command::FAILURE);
});

test('probe refuses invalid credentials without a Cloudinary request', function (): void {
    config()->set('media.cloudinary_url', '');
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldNotReceive('upload', 'lookupAsset', 'destroy');
    app()->instance(CloudinaryClientContract::class, $client);

    $this->artisan('media:cloudinary-integration-probe --upload')->assertExitCode(Command::FAILURE);
});

test('probe verifies uploaded bytes and metadata without automatic cleanup', function (): void {
    app()->instance(CloudinaryClientContract::class, probeClient());

    $this->artisan('media:cloudinary-integration-probe --upload')
        ->expectsOutputToContain('Probe asset retained')
        ->assertExitCode(Command::SUCCESS);
});

test('explicit cleanup deletes only the verified probe asset', function (): void {
    app()->instance(CloudinaryClientContract::class, probeClient(allowDelete: true));

    $this->artisan('media:cloudinary-integration-probe --upload --cleanup')
        ->expectsOutputToContain('Verified probe asset cleanup succeeded')
        ->assertExitCode(Command::SUCCESS);
});

test('metadata mismatch blocks cleanup', function (): void {
    app()->instance(CloudinaryClientContract::class, probeClient(['context' => ['custom' => ['mizuki_migration' => 'other']]]));

    $this->artisan('media:cloudinary-integration-probe --upload --cleanup')
        ->expectsOutputToContain('No automatic cleanup was attempted')
        ->assertExitCode(Command::FAILURE);
});

test('another public ID can never be accepted or deleted', function (): void {
    app()->instance(CloudinaryClientContract::class, probeClient(['public_id' => 'mizuki/products/1/gallery/other']));

    $this->artisan('media:cloudinary-integration-probe --upload --cleanup')
        ->assertExitCode(Command::FAILURE);
});

test('lookup error blocks cleanup', function (): void {
    app()->instance(CloudinaryClientContract::class, probeClient(lookupFails: true));

    $this->artisan('media:cloudinary-integration-probe --upload --cleanup')
        ->assertExitCode(Command::FAILURE);
});

test('upload timeout cannot trigger cleanup or a blind retry', function (): void {
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('upload')->once()->andThrow(new RuntimeException('timeout'));
    $client->shouldNotReceive('lookupAsset', 'destroy');
    app()->instance(CloudinaryClientContract::class, $client);

    $this->artisan('media:cloudinary-integration-probe --upload --cleanup')
        ->expectsOutputToContain('asset may exist')
        ->assertExitCode(Command::FAILURE);
});
