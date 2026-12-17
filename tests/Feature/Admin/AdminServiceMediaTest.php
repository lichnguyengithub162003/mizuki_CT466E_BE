<?php

use App\Enums\MediaUploadStatus;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Category;
use App\Models\EquipmentType;
use App\Models\MediaUpload;
use App\Models\Service;
use App\Models\User;
use App\Services\Admin\AdminMediaService;
use App\Services\Media\CloudinaryClientContract;
use App\Services\Media\MediaUrlResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/PortalStaffSession.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');
    config()->set(['media.public_driver' => 'local', 'media.public_disk' => 'public', 'media.private_disk' => 'local']);
    $this->owner = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $this->servicePayload = ['name' => 'Media service', 'slug' => 'media-service', 'category' => 'clinic', 'price' => 200000, 'duration_minutes' => 60];
    actingAsPortalUser($this, $this->owner);
});

function stageServiceImage(object $test): string
{
    $file = UploadedFile::fake()->createWithContent('service.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true))->mimeType('image/png');

    return $test->post('/api/v1/admin/media/images', ['image' => $file], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.upload_token');
}

function createServiceImage(object $test): Service
{
    $token = stageServiceImage($test);
    $id = $test->postJson('/api/v1/admin/services', [...$test->servicePayload, 'image_upload_token' => $token])
        ->assertCreated()->json('data.id');

    return Service::findOrFail($id);
}

test('service upload claim replacement removal and omitted image fields follow existing lifecycle', function (): void {
    $service = createServiceImage($this);
    $old = $service->image_url;
    $upload = MediaUpload::where('final_key', $old)->firstOrFail();
    expect($old)->toStartWith("public/services/{$service->id}/")
        ->and($upload->status)->toBe(MediaUploadStatus::Promoted)
        ->and($service->admin_managed_at)->not->toBeNull();
    Storage::disk('public')->assertExists($old);
    Storage::disk('local')->assertMissing($upload->staging_key);
    $url = $this->getJson("/api/v1/admin/services/{$service->id}")->assertOk()->json('data.image_url');
    expect($url)->toContain('/storage/services/');
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['description' => 'Preserve'])->assertOk();
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['image_url' => $url])->assertOk();
    expect($service->refresh()->image_url)->toBe($old);
    $replacement = stageServiceImage($this);
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['image_upload_token' => $replacement])->assertOk();
    expect($service->refresh()->image_url)->not->toBe($old);
    Storage::disk('public')->assertMissing($old);
    Storage::disk('public')->assertExists($service->image_url);
    $last = $service->image_url;
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['remove_image' => true])->assertOk()->assertJsonPath('data.image_url', null);
    Storage::disk('public')->assertMissing($last);
    expect($service->refresh()->image_url)->toBeNull()->and($service->admin_managed_at)->not->toBeNull();
});

test('invalid expired foreign missing and consumed tokens cannot mutate a service', function (string $kind): void {
    $service = Service::create($this->servicePayload);
    $token = $kind === 'fabricated' ? Str::uuid()->toString() : stageServiceImage($this);
    $upload = MediaUpload::where('upload_token', $token)->first();
    if ($kind === 'expired') {
        $upload->update(['expires_at' => now()->subMinute()]);
    } elseif ($kind === 'foreign') {
        $upload->update(['uploaded_by_user_id' => User::factory()->create(['role' => UserRole::SuperAdmin])->id]);
    } elseif ($kind === 'missing') {
        Storage::disk('local')->delete($upload->staging_key);
    } elseif ($kind === 'consumed') {
        $upload->update(['status' => MediaUploadStatus::Promoted]);
    }
    $before = $service->fresh()->getAttributes();
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['name' => 'Must rollback', 'image_upload_token' => $token])
        ->assertUnprocessable()->assertJsonStructure(['data' => ['errors' => ['upload_token']]]);
    expect($service->fresh()->getAttributes())->toBe($before);
})->with(['fabricated', 'expired', 'foreign', 'missing', 'consumed']);

test('conflicting image operations and raw keys are rejected before claiming an upload', function (): void {
    $token = stageServiceImage($this);
    foreach ([
        ['image_upload_token' => $token, 'image_url' => null],
        ['image_upload_token' => $token, 'remove_image' => true],
        ['image_url' => 'https://example.test/image.jpg', 'remove_image' => true],
        ['image_url' => 'cloudinary:mizuki/services/1/'.Str::uuid()],
        ['image_url' => 'public/services/1/'.Str::uuid().'.png'],
    ] as $imageData) {
        $this->postJson('/api/v1/admin/services', [...$this->servicePayload, ...$imageData])->assertUnprocessable();
    }
    expect(Service::count())->toBe(0)
        ->and(MediaUpload::where('upload_token', $token)->first()->status)->toBe(MediaUploadStatus::Staged);
});

test('service references including soft-deleted and other module references protect shared images and cleanup retry', function (): void {
    $service = createServiceImage($this);
    $key = $service->image_url;
    $upload = MediaUpload::where('final_key', $key)->firstOrFail();
    $shared = Service::create([...$this->servicePayload, 'slug' => 'shared', 'image_url' => $key]);
    $shared->delete();
    app(AdminMediaService::class)->cleanupReplaced([$key]);
    Storage::disk('public')->assertExists($key);
    $upload->update(['status' => MediaUploadStatus::CleanupFailed]);
    app(AdminMediaService::class)->cleanup(1);
    Storage::disk('public')->assertExists($key);
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['image_url' => null])->assertOk();
    Storage::disk('public')->assertExists($key);
    $category = Category::create(['name' => 'Shared', 'slug' => 'shared-service-media', 'image_url' => $key]);
    $shared->forceFill(['image_url' => null])->save();
    app(AdminMediaService::class)->cleanupReplaced([$key]);
    Storage::disk('public')->assertExists($key);
    $category->update(['image_url' => null]);
    app(AdminMediaService::class)->cleanupReplaced([$key]);
    Storage::disk('public')->assertMissing($key);
});

test('legacy URLs are preserved and never deleted while local legacy records still serialize', function (): void {
    $legacy = 'https://example.test/legacy.jpg';
    $service = Service::create([...$this->servicePayload, 'image_url' => $legacy]);
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['name' => 'Legacy preserved'])
        ->assertOk()->assertJsonPath('data.image_url', $legacy);
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['image_url' => $legacy])->assertOk();
    Storage::disk('public')->put('legacy/service.jpg', 'legacy');
    $service->update(['image_url' => 'legacy/service.jpg']);
    $this->getJson("/api/v1/admin/services/{$service->id}")->assertOk();
    $token = stageServiceImage($this);
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['image_upload_token' => $token])->assertOk();
    Storage::disk('public')->assertExists('legacy/service.jpg');
});

test('database failure after promotion restores old reference and compensates new object', function (): void {
    $service = createServiceImage($this);
    $old = $service->image_url;
    $before = $service->fresh()->getAttributes();
    $token = stageServiceImage($this);
    $branch = Branch::create(['code' => 'SVC-MEDIA', 'name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000', 'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012']);
    DB::unprepared("CREATE TRIGGER fail_service_media_pivot BEFORE INSERT ON branch_services BEGIN SELECT RAISE(ABORT, 'Forced media pivot failure'); END");
    try {
        $this->patchJson("/api/v1/admin/services/{$service->id}", [
            'image_upload_token' => $token,
            'branches' => [['id' => $branch->id, 'is_available' => true, 'capacity' => 1]],
        ])->assertInternalServerError();
    } finally {
        DB::unprepared('DROP TRIGGER fail_service_media_pivot');
    }
    expect($service->fresh()->getAttributes())->toBe($before);
    Storage::disk('public')->assertExists($old);
    $upload = MediaUpload::where('upload_token', $token)->firstOrFail();
    expect($upload->status)->toBe(MediaUploadStatus::Deleted);
    Storage::disk('public')->assertMissing($upload->final_key);
});

test('Cloudinary Service promotion and public Clinic serialize a usable URL without live calls', function (): void {
    config()->set(['media.public_driver' => 'cloudinary', 'media.cloudinary_url' => 'cloudinary://key:secret@demo-cloud']);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('upload')->once()->andReturnUsing(function ($stream, array $options): array {
        expect($options['public_id'])->toMatch('~^mizuki/services/\d+/[0-9a-f-]{36}$~');

        return ['public_id' => $options['public_id'], 'resource_type' => 'image', 'format' => 'png'];
    });
    app()->instance(CloudinaryClientContract::class, $client);
    $service = createServiceImage($this);
    expect($service->image_url)->toStartWith('cloudinary:mizuki/services/');
    $branch = Branch::create(['code' => 'SVC-CLOUD', 'name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000', 'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    $service->branches()->attach($branch->id, ['is_available' => true, 'capacity' => 1]);
    $this->getJson('/api/v1/clinics/'.$branch->id.'/services')->assertOk()
        ->assertJsonPath('data.0.image_url', app(MediaUrlResolver::class)->resolvePublic($service->image_url));
    $client->shouldReceive('destroy')->once()->andReturn(['result' => 'ok']);
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['remove_image' => true])->assertOk();
});

test('provider failure during Service creation rolls back the row and compensates the attempted upload', function (): void {
    config()->set(['media.public_driver' => 'cloudinary', 'media.cloudinary_url' => 'cloudinary://key:secret@demo-cloud']);
    $token = stageServiceImage($this);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('upload')->once()->andThrow(new RuntimeException('Provider unavailable'));
    $client->shouldReceive('destroy')->once()->andReturn(['result' => 'not found']);
    app()->instance(CloudinaryClientContract::class, $client);
    $this->postJson('/api/v1/admin/services', [...$this->servicePayload, 'image_upload_token' => $token])
        ->assertInternalServerError();
    expect(Service::count())->toBe(0)
        ->and(MediaUpload::where('upload_token', $token)->first()->status)->toBe(MediaUploadStatus::Deleted);
});

test('failed cleanup can retry after removal without deleting any referenced Service image', function (): void {
    config()->set(['media.public_driver' => 'cloudinary', 'media.cloudinary_url' => 'cloudinary://key:secret@demo-cloud']);
    $client = Mockery::mock(CloudinaryClientContract::class);
    $client->shouldReceive('upload')->once()->andReturnUsing(fn ($stream, array $options): array => [
        'public_id' => $options['public_id'], 'resource_type' => 'image', 'format' => 'png',
    ]);
    $client->shouldReceive('destroy')->once()->andThrow(new RuntimeException('Retry later'))->ordered();
    $client->shouldReceive('destroy')->once()->andReturn(['result' => 'ok'])->ordered();
    app()->instance(CloudinaryClientContract::class, $client);
    $service = createServiceImage($this);
    $upload = MediaUpload::where('final_key', $service->image_url)->firstOrFail();
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['remove_image' => true])->assertOk();
    expect($service->refresh()->image_url)->toBeNull()
        ->and($upload->refresh()->status)->toBe(MediaUploadStatus::CleanupFailed);
    app(AdminMediaService::class)->cleanup(1);
    expect($upload->refresh()->status)->toBe(MediaUploadStatus::Deleted);
});

test('equipment type image claims a staged token and protects the owned asset until removal', function (): void {
    $token = stageServiceImage($this);
    $id = $this->postJson('/api/v1/admin/equipment-types', ['name' => 'Máy LED', 'image_upload_token' => $token])
        ->assertCreated()->json('data.id');
    $key = EquipmentType::query()->findOrFail($id)->image_url;
    expect($key)->toStartWith("public/equipment-types/{$id}/");
    Storage::disk('public')->assertExists($key);
    app(AdminMediaService::class)->cleanupReplaced([$key]);
    Storage::disk('public')->assertExists($key);
    $this->getJson('/api/v1/admin/equipment-types/'.$id)->assertOk()->assertJsonPath('data.services', []);
    $this->patchJson('/api/v1/admin/equipment-types/'.$id, ['remove_image' => true])->assertOk()->assertJsonPath('data.image_url', null);
    Storage::disk('public')->assertMissing($key);
});

test('generated illustration metadata survives unrelated edits but clears on image replacement and removal', function (): void {
    $service = createServiceImage($this);
    $service->forceFill(['image_provenance' => ['kind' => 'generated', 'note' => 'Minh họa', 'prompt' => 'Internal provenance']])->save();
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['name' => 'Changed identity'])->assertOk()
        ->assertJsonPath('data.image_provenance.kind', 'generated');
    $token = stageServiceImage($this);
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['image_upload_token' => $token])->assertOk()
        ->assertJsonPath('data.image_provenance', null);
    $service->refresh()->forceFill(['image_provenance' => ['kind' => 'generated']])->save();
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['remove_image' => true])->assertOk()
        ->assertJsonPath('data.image_provenance', null)->assertJsonPath('data.image_url', null);
});

test('archived equipment retains its promoted media through cleanup and restore', function (): void {
    $token = stageServiceImage($this);
    $id = $this->postJson('/api/v1/admin/equipment-types', ['name' => 'Archived illustrated device', 'image_upload_token' => $token])
        ->assertCreated()->json('data.id');
    $key = EquipmentType::findOrFail($id)->image_url;
    $url = $this->getJson('/api/v1/admin/equipment-types/'.$id)->assertOk()->json('data.image_url');
    $this->deleteJson('/api/v1/admin/equipment-types/'.$id)->assertOk();
    app(AdminMediaService::class)->cleanupReplaced([$key]);
    Storage::disk('public')->assertExists($key);
    $this->postJson('/api/v1/admin/equipment-types/'.$id.'/restore')->assertOk()->assertJsonPath('data.image_url', $url);
    expect(EquipmentType::findOrFail($id)->image_url)->toBe($key);
    Storage::disk('public')->assertExists($key);
});
