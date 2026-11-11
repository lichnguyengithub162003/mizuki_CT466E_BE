<?php

use App\Services\Media\CloudinarySdkClient;
use Cloudinary\Api\Admin\AdminApi;
use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Exception\AuthorizationRequired;
use Cloudinary\Api\Exception\GeneralError;
use Cloudinary\Api\Exception\NotAllowed;
use Cloudinary\Api\Exception\NotFound;
use Cloudinary\Api\Exception\RateLimited;
use Cloudinary\Cloudinary;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;

const LOOKUP_PUBLIC_ID = 'mizuki/products/42/gallery/550e8400-e29b-41d4-a716-446655440000';

function cloudinaryLookupClient(ApiResponse|Throwable $outcome, array $publicIds = [LOOKUP_PUBLIC_ID]): CloudinarySdkClient
{
    $admin = Mockery::mock(AdminApi::class);
    $expectation = $admin->shouldReceive('assetsByIds')->once()->with(
        $publicIds,
        [
            'resource_type' => 'image',
            'type' => 'upload',
            'context' => true,
            'tags' => true,
            'metadata' => true,
        ],
    );

    if ($outcome instanceof Throwable) {
        $expectation->andThrow($outcome);
    } else {
        $expectation->andReturn($outcome);
    }

    $sdk = Mockery::mock(Cloudinary::class);
    $sdk->shouldReceive('adminApi')->once()->andReturn($admin);

    return new CloudinarySdkClient(static fn (): Cloudinary => $sdk);
}

test('exact asset lookup returns the complete matching asset metadata', function (): void {
    $asset = [
        'public_id' => LOOKUP_PUBLIC_ID,
        'resource_type' => 'image',
        'type' => 'upload',
        'bytes' => 123,
        'context' => ['custom' => ['image_id' => '42']],
        'tags' => ['catalog-migration'],
        'metadata' => ['source_hash' => 'abc123'],
    ];

    $client = cloudinaryLookupClient(new ApiResponse(['resources' => [$asset]], []));

    expect($client->lookupAsset(LOOKUP_PUBLIC_ID))->toBe($asset);
});

test('exact asset lookup returns null for an empty confirmed response', function (): void {
    $client = cloudinaryLookupClient(new ApiResponse(['resources' => []], []));

    expect($client->lookupAsset(LOOKUP_PUBLIC_ID))->toBeNull();
});

test('exact asset lookup rejects a different public id', function (): void {
    $client = cloudinaryLookupClient(new ApiResponse(['resources' => [[
        'public_id' => 'mizuki/products/42/gallery/other',
        'resource_type' => 'image',
        'type' => 'upload',
    ]]], []));

    expect(fn (): ?array => $client->lookupAsset(LOOKUP_PUBLIC_ID))->toThrow(RuntimeException::class);
});

test('exact asset lookup rejects malformed or ambiguous responses', function (array $payload): void {
    $client = cloudinaryLookupClient(new ApiResponse($payload, []));

    expect(fn (): ?array => $client->lookupAsset(LOOKUP_PUBLIC_ID))->toThrow(RuntimeException::class);
})->with([
    'missing resources' => [[]],
    'resources not a list' => [['resources' => 'invalid']],
    'missing asset fields' => [['resources' => [['public_id' => LOOKUP_PUBLIC_ID]]]],
    'multiple assets' => [['resources' => [[], []]]],
]);

test('SDK NotFound is propagated because a list endpoint error does not confirm asset absence', function (): void {
    $failure = new NotFound('lookup endpoint not found');
    $client = cloudinaryLookupClient($failure);

    expect(fn (): ?array => $client->lookupAsset(LOOKUP_PUBLIC_ID))->toThrow(NotFound::class);
});

test('authentication rate limit server and transport errors propagate', function (Throwable $failure): void {
    $client = cloudinaryLookupClient($failure);

    expect(fn (): ?array => $client->lookupAsset(LOOKUP_PUBLIC_ID))->toThrow($failure::class);
})->with([
    'unauthorized' => [new AuthorizationRequired('unauthorized')],
    'forbidden' => [new NotAllowed('forbidden')],
    'rate limited' => [new RateLimited('rate limited')],
    'server error' => [new GeneralError('server error')],
    'transport timeout' => [new ConnectException('timeout', new Request('GET', 'https://api.cloudinary.com'))],
]);

test('bulk lookup maps a partial SDK response to exact requested IDs and confirmed absence', function (): void {
    $other = 'mizuki/products/42/gallery/660e8400-e29b-41d4-a716-446655440000';
    $asset = [
        'public_id' => LOOKUP_PUBLIC_ID,
        'resource_type' => 'image',
        'type' => 'upload',
        'context' => ['custom' => ['mizuki_product_image_id' => '42']],
    ];
    $client = cloudinaryLookupClient(new ApiResponse(['resources' => [$asset]], []), [LOOKUP_PUBLIC_ID, $other]);

    expect($client->lookupAssets([LOOKUP_PUBLIC_ID, $other]))->toBe([LOOKUP_PUBLIC_ID => $asset, $other => null]);
});

test('bulk lookup rejects unrequested duplicate and malformed returned assets', function (array $resources): void {
    $other = 'mizuki/products/42/gallery/660e8400-e29b-41d4-a716-446655440000';
    $client = cloudinaryLookupClient(new ApiResponse(['resources' => $resources], []), [LOOKUP_PUBLIC_ID, $other]);

    expect(fn (): array => $client->lookupAssets([LOOKUP_PUBLIC_ID, $other]))->toThrow(RuntimeException::class);
})->with([
    'unrequested' => [[['public_id' => 'unexpected', 'resource_type' => 'image', 'type' => 'upload']]],
    'duplicate' => [[
        ['public_id' => LOOKUP_PUBLIC_ID, 'resource_type' => 'image', 'type' => 'upload'],
        ['public_id' => LOOKUP_PUBLIC_ID, 'resource_type' => 'image', 'type' => 'upload'],
    ]],
    'wrong type' => [[['public_id' => LOOKUP_PUBLIC_ID, 'resource_type' => 'video', 'type' => 'upload']]],
]);

test('bulk lookup refuses more than 100 IDs before contacting the SDK', function (): void {
    $client = new CloudinarySdkClient;
    $ids = array_map(static fn (int $index): string => 'asset-'.$index, range(1, 101));

    expect(fn (): array => $client->lookupAssets($ids))->toThrow(InvalidArgumentException::class);
});
