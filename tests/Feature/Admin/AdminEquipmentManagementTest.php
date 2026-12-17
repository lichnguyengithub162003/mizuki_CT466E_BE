<?php

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentType;
use App\Models\Service;
use App\Models\User;
use App\Services\Admin\EquipmentManagementService;
use App\Services\Import\ClinicServiceJsonImportService;
use App\Support\Import\ClinicServiceJsonMapper;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/PortalStaffSession.php';
uses(RefreshDatabase::class);

beforeEach(function (): void {
    $fields = ['name' => 'Clinic', 'phone' => '0900000000', 'branch_type' => 'clinic', 'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true];
    $this->branch = Branch::create(['code' => 'EQ-A', ...$fields]);
    $this->other = Branch::create(['code' => 'EQ-B', ...$fields]);
    $this->admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $this->manager = User::factory()->create(['role' => UserRole::BranchManager, 'branch_id' => $this->branch->id]);
    $this->type = EquipmentType::create(['code' => 'LASER', 'name' => 'Laser', 'is_active' => true]);
    $this->second = EquipmentType::create(['code' => 'LED', 'name' => 'LED', 'is_active' => true]);
    $this->servicePayload = ['name' => 'Care', 'slug' => 'care', 'category' => 'clinic', 'price' => 300000, 'duration_minutes' => 60];
    actingAsPortalUser($this, $this->admin);
});

function equipmentCapacityPayload(int $type, int $quantity): array
{
    return ['capacities' => [['equipment_type_id' => $type, 'quantity' => $quantity]]];
}

test('equipment types create update search status pagination and code uniqueness', function (): void {
    $id = $this->postJson('/api/v1/admin/equipment-types', ['code' => ' steam ', 'name' => 'Steam'])
        ->assertCreated()->assertJsonPath('data.code', 'STEAM')->assertJsonPath('data.is_active', true)->json('data.id');
    $this->postJson('/api/v1/admin/equipment-types', ['code' => 'steam', 'name' => 'Duplicate'])->assertUnprocessable();
    $this->patchJson("/api/v1/admin/equipment-types/{$id}", ['code' => 'LASER'])->assertUnprocessable();
    $this->patchJson("/api/v1/admin/equipment-types/{$id}", ['name' => 'Hidden steam', 'is_active' => false])->assertOk();
    $this->getJson('/api/v1/admin/equipment-types?search=STEAM&status=inactive&per_page=1')->assertOk()
        ->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $id);
    $this->getJson('/api/v1/admin/equipment-types?is_active=1&per_page=1&page=2')->assertOk()
        ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('meta.pagination.last_page', 2);
    $this->getJson('/api/v1/admin/equipment-types?per_page=101')->assertUnprocessable();
    $this->postJson('/api/v1/admin/equipment-types', ['code' => 'bad code!', 'name' => 'Bad'])->assertUnprocessable();
    $this->deleteJson('/api/v1/admin/equipment-types/'.$this->type->id)->assertOk();
    expect(EquipmentType::withTrashed()->findOrFail($this->type->id)->trashed())->toBeTrue();
});

test('capacity updates upsert supplied rows and preserve omitted rows', function (): void {
    $url = '/api/v1/admin/branches/'.$this->branch->id.'/equipment-capacities';
    $this->putJson($url, equipmentCapacityPayload($this->type->id, 2))->assertOk()->assertJsonPath('data.0.quantity', 2);
    $this->putJson($url, equipmentCapacityPayload($this->second->id, 0))->assertOk();
    $this->putJson($url, equipmentCapacityPayload($this->type->id, 1))->assertOk();
    $this->getJson($url.'?per_page=1')->assertOk()->assertJsonPath('meta.pagination.total', 2)
        ->assertJsonPath('data.0.quantity', 1)->assertJsonPath('data.0.equipment_type.code', 'LASER');
    expect(BranchEquipmentCapacity::count())->toBe(2);
    $this->putJson($url, equipmentCapacityPayload($this->type->id, -1))->assertUnprocessable();
    $this->putJson($url, ['capacities' => [['equipment_type_id' => 99999, 'quantity' => 1]]])->assertUnprocessable();
    $this->putJson($url, ['capacities' => [['equipment_type_id' => $this->type->id, 'quantity' => 0.5]]])->assertUnprocessable();
    $this->putJson($url, ['capacities' => [
        ['equipment_type_id' => $this->type->id, 'quantity' => 1], ['equipment_type_id' => $this->type->id, 'quantity' => 2],
    ]])->assertUnprocessable();
    $this->branch->update(['branch_type' => 'store']);
    $this->getJson($url)->assertNotFound();
});

test('manager branch scope and other roles are enforced by backend', function (): void {
    actingAsPortalUser($this, $this->manager);
    $this->getJson('/api/v1/admin/equipment-types')->assertOk();
    $this->postJson('/api/v1/admin/equipment-types', ['code' => 'X', 'name' => 'X'])->assertForbidden();
    $this->patchJson('/api/v1/admin/equipment-types/'.$this->type->id, ['name' => 'No'])->assertForbidden();
    $own = '/api/v1/admin/branches/'.$this->branch->id.'/equipment-capacities';
    $foreign = '/api/v1/admin/branches/'.$this->other->id.'/equipment-capacities';
    $this->putJson($own, equipmentCapacityPayload($this->type->id, 1))->assertOk();
    $this->getJson($own)->assertOk();
    $this->getJson($foreign)->assertForbidden();
    $this->putJson($foreign, equipmentCapacityPayload($this->type->id, 2))->assertForbidden();
    foreach ([UserRole::Customer, UserRole::Cashier, UserRole::SalesStaff, UserRole::Technician] as $role) {
        actingAsPortalUser($this, User::factory()->create(['role' => $role]));
        $this->getJson('/api/v1/admin/equipment-types')->assertForbidden();
        $this->getJson($own)->assertForbidden();
        $this->putJson($own, equipmentCapacityPayload($this->type->id, 2))->assertForbidden();
    }
});

test('guest and revoked staff cannot access equipment endpoints', function (): void {
    Auth::forgetGuards();
    Auth::guard('web')->logout();
    $this->getJson('/api/v1/admin/equipment-types')->assertUnauthorized();
    $this->putJson('/api/v1/admin/branches/'.$this->branch->id.'/equipment-capacities', equipmentCapacityPayload($this->type->id, 1))->assertUnauthorized();
    actingAsPortalUser($this, $this->admin);
    $this->admin->increment('auth_generation');
    $this->getJson('/api/v1/admin/equipment-types')->assertUnauthorized();
});

test('requirements default empty replace preserve clear and claim admin ownership', function (): void {
    $id = $this->postJson('/api/v1/admin/services', $this->servicePayload)->assertCreated()
        ->assertJsonPath('data.equipment_requirements', [])->json('data.id');
    $rows = [['equipment_type_id' => $this->type->id, 'quantity' => 2], ['equipment_type_id' => $this->second->id, 'quantity' => 1]];
    $this->patchJson("/api/v1/admin/services/{$id}", ['equipment_requirements' => $rows])->assertOk()->assertJsonCount(2, 'data.equipment_requirements');
    $this->patchJson("/api/v1/admin/services/{$id}", ['name' => 'Preserve'])->assertOk()->assertJsonCount(2, 'data.equipment_requirements');
    $this->getJson("/api/v1/admin/services/{$id}")->assertOk()->assertJsonPath('data.equipment_requirements.0.equipment_type.code', 'LASER');
    $this->type->update(['is_active' => false]);
    $this->patchJson("/api/v1/admin/services/{$id}", ['description' => 'Existing requirements survive deactivation'])->assertOk()->assertJsonCount(2, 'data.equipment_requirements');
    $this->type->update(['is_active' => true]);
    $this->patchJson("/api/v1/admin/services/{$id}", ['equipment_requirements' => []])->assertOk()->assertJsonCount(0, 'data.equipment_requirements');
    expect(Service::findOrFail($id)->admin_managed_at)->not->toBeNull();
    $this->postJson('/api/v1/admin/services', [...$this->servicePayload, 'slug' => 'with-equipment', 'equipment_requirements' => $rows])
        ->assertCreated()->assertJsonCount(2, 'data.equipment_requirements');
    actingAsPortalUser($this, $this->manager);
    $this->patchJson("/api/v1/admin/services/{$id}", ['equipment_requirements' => []])->assertForbidden();
});

test('invalid duplicate inactive and malformed requirements leave service and links untouched', function (): void {
    $service = Service::create($this->servicePayload);
    $service->branches()->attach($this->branch->id, ['capacity' => 2, 'is_available' => true]);
    $before = $service->fresh()->getAttributes();
    foreach ([
        [['equipment_type_id' => 99999, 'quantity' => 1]],
        [['equipment_type_id' => $this->type->id, 'quantity' => 0]],
        [['equipment_type_id' => $this->type->id, 'quantity' => 1.5]],
        [['equipment_type_id' => $this->type->id, 'quantity' => 1], ['equipment_type_id' => $this->type->id, 'quantity' => 2]],
        [['equipment_type_id' => $this->type->id, 'quantity' => 1, 'service_id' => 99]],
    ] as $rows) {
        $this->patchJson('/api/v1/admin/services/'.$service->id, ['name' => 'Must not change', 'branches' => [], 'equipment_requirements' => $rows])->assertUnprocessable();
    }
    $this->type->update(['is_active' => false]);
    $this->patchJson('/api/v1/admin/services/'.$service->id, ['equipment_requirements' => [['equipment_type_id' => $this->type->id, 'quantity' => 1]]])->assertUnprocessable();
    expect($service->fresh()->getAttributes())->toBe($before)->and($service->branches()->count())->toBe(1);
    expect(fn () => DB::transaction(fn () => app(EquipmentManagementService::class)->lockRequirements([['equipment_type_id' => $this->type->id, 'quantity' => 1]])))
        ->toThrow(ValidationException::class);
});

test('capacity reduction with unfinished appointments is blocked atomically while increases work', function (): void {
    $service = Service::create($this->servicePayload);
    $service->branches()->attach($this->branch->id, ['is_available' => true, 'capacity' => 2]);
    $appointment = Appointment::create(['appointment_number' => 'EQ-APT', 'service_id' => $service->id, 'branch_id' => $this->branch->id,
        'status' => 'pending', 'service_name' => 'Snapshot', 'service_price' => 100, 'duration_minutes' => 60,
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    $snapshot = $appointment->fresh()->getAttributes();
    $url = '/api/v1/admin/branches/'.$this->branch->id.'/equipment-capacities';
    $this->putJson($url, equipmentCapacityPayload($this->type->id, 2))->assertOk();
    $this->putJson($url, ['capacities' => [
        ['equipment_type_id' => $this->second->id, 'quantity' => 5], ['equipment_type_id' => $this->type->id, 'quantity' => 1],
    ]])->assertUnprocessable();
    expect(BranchEquipmentCapacity::count())->toBe(1);
    $this->putJson($url, equipmentCapacityPayload($this->type->id, 3))->assertOk();
    $this->patchJson('/api/v1/admin/services/'.$service->id, ['equipment_requirements' => [['equipment_type_id' => $this->type->id, 'quantity' => 1]]])->assertOk();
    expect($appointment->fresh()->getAttributes())->toBe($snapshot)
        ->and((int) $service->branches()->first()->pivot->capacity)->toBe(2);
    $appointment->update(['status' => 'cancelled']);
    $this->putJson($url, equipmentCapacityPayload($this->type->id, 0))->assertOk();
});

test('database constraints protect foreign keys pair uniqueness and referenced equipment deletion', function (): void {
    $service = Service::create($this->servicePayload);
    $service->equipmentRequirements()->create(['equipment_type_id' => $this->type->id, 'quantity' => 1]);
    expect(fn () => $this->type->forceDelete())->toThrow(QueryException::class);
    expect(fn () => $service->equipmentRequirements()->create(['equipment_type_id' => $this->type->id, 'quantity' => 2]))->toThrow(QueryException::class);
    $this->assertDatabaseCount('service_equipment_requirements', 1);
    BranchEquipmentCapacity::create(['branch_id' => $this->branch->id, 'equipment_type_id' => $this->type->id, 'quantity' => 1]);
    expect(fn () => BranchEquipmentCapacity::create(['branch_id' => $this->branch->id, 'equipment_type_id' => $this->type->id, 'quantity' => 2]))->toThrow(QueryException::class);
});

test('late requirement write failure rolls back service ownership and branch updates', function (): void {
    $service = Service::create($this->servicePayload);
    $service->branches()->attach($this->branch->id, ['capacity' => 2, 'is_available' => true]);
    $before = $service->fresh()->getAttributes();
    DB::unprepared("CREATE TRIGGER fail_equipment_requirement BEFORE INSERT ON service_equipment_requirements BEGIN SELECT RAISE(ABORT, 'Forced requirement failure'); END");
    try {
        $this->patchJson('/api/v1/admin/services/'.$service->id, [
            'name' => 'Rollback', 'branches' => [],
            'equipment_requirements' => [['equipment_type_id' => $this->type->id, 'quantity' => 1]],
        ])->assertInternalServerError();
    } finally {
        DB::unprepared('DROP TRIGGER fail_equipment_requirement');
    }
    expect($service->fresh()->getAttributes())->toBe($before)->and($service->branches()->count())->toBe(1);
    $this->assertDatabaseCount('service_equipment_requirements', 0);
});

test('requirements ownership prevents importer overwrites', function (): void {
    $record = ['sourceId' => 'EQ1', 'sku' => 'EQ1', 'name' => 'Imported', 'price' => 100, 'durationMinutes' => 60];
    $service = Service::create(app(ClinicServiceJsonMapper::class)->map($record)['service']);
    $this->patchJson('/api/v1/admin/services/'.$service->id, ['equipment_requirements' => [['equipment_type_id' => $this->type->id, 'quantity' => 2]]])->assertOk();
    $result = app(ClinicServiceJsonImportService::class)->importJson(json_encode([$record], JSON_THROW_ON_ERROR), $this->branch);
    expect($result['skipped_admin_managed_services'])->toBe(1)->and($service->equipmentRequirements()->first()->quantity)->toBe(2);
});

test('automatic equipment type codes skip legacy collisions and stay stable on rename', function (): void {
    EquipmentType::create(['code' => 'IPL-0001', 'name' => 'Existing IPL']);
    $first = $this->postJson('/api/v1/admin/equipment-types', ['name' => 'Máy IPL'])
        ->assertCreated()->assertJsonPath('data.code', 'IPL-0002')->json('data.id');
    $this->postJson('/api/v1/admin/equipment-types', ['name' => 'Máy IPL khác'])
        ->assertCreated()->assertJsonPath('data.code', 'IPL-0003');
    $this->patchJson('/api/v1/admin/equipment-types/'.$first, ['name' => 'Máy đổi tên'])
        ->assertOk()->assertJsonPath('data.code', 'IPL-0002');
});

test('machine collection filters maintenance and sorts within authorized scope', function (): void {
    $first = $this->postJson('/api/v1/admin/equipment-units', ['name' => 'A machine', 'branch_id' => $this->branch->id,
        'equipment_type_id' => $this->type->id, 'next_maintenance_on' => today()->subDay()->toDateString()])->assertCreated()->json('data');
    $second = $this->postJson('/api/v1/admin/equipment-units', ['name' => 'Z machine', 'branch_id' => $this->branch->id,
        'equipment_type_id' => $this->type->id, 'next_maintenance_on' => today()->addDays(10)->toDateString()])->assertCreated()->json('data');
    $url = '/api/v1/admin/equipment-units?branch_id='.$this->branch->id.'&equipment_type_id='.$this->type->id;
    $this->getJson($url.'&status=active&maintenance=overdue&sort=asset_code&direction=desc')->assertOk()
        ->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $first['id']);
    $this->getJson($url.'&maintenance=scheduled&sort=name&direction=desc&per_page=1')->assertOk()
        ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('data.0.id', $second['id']);
    $this->getJson($url.'&sort=unsafe')->assertUnprocessable();
    $this->getJson($url.'&maintenance=unknown')->assertUnprocessable();
    actingAsPortalUser($this, $this->manager);
    $this->getJson('/api/v1/admin/equipment-units?branch_id='.$this->other->id.'&maintenance=scheduled')->assertOk()
        ->assertJsonPath('meta.pagination.total', 0);
});

test('physical machine list and detail inherit representative image without duplicating media storage', function (): void {
    $this->type->update(['image_url' => 'https://example.test/type.png', 'image_provenance' => ['kind' => 'generated']]);
    $id = $this->postJson('/api/v1/admin/equipment-units', ['name' => 'Laser', 'branch_id' => $this->branch->id, 'equipment_type_id' => $this->type->id])
        ->assertCreated()->json('data.id');
    foreach (['/api/v1/admin/equipment-units', '/api/v1/admin/equipment-units/'.$id] as $url) {
        $prefix = str_ends_with($url, (string) $id) ? 'data.' : 'data.0.';
        $this->getJson($url)->assertOk()->assertJsonPath($prefix.'image_url', 'https://example.test/type.png')
            ->assertJsonPath($prefix.'image_inherited', true)->assertJsonPath($prefix.'image_provenance.kind', 'generated');
    }
    $this->type->update(['image_url' => null]);
    $this->getJson('/api/v1/admin/equipment-units/'.$id)->assertOk()->assertJsonPath('data.image_url', null)->assertJsonPath('data.image_inherited', false);
});
