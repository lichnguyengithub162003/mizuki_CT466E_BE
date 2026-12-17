<?php

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\EquipmentType;
use App\Models\EquipmentUnit;
use App\Models\Service;
use App\Models\User;
use App\Services\Admin\ClinicCatalogEvidence;
use App\Services\Import\ClinicServiceJsonImportService;
use App\Support\Import\ClinicServiceJsonMapper;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

require_once __DIR__.'/../../Support/PortalStaffSession.php';

beforeEach(function (): void {
    $this->clinic = Branch::query()->create([
        'code' => 'SVC-A', 'name' => 'Clinic A', 'branch_type' => 'clinic',
        'ghn_district_id' => 1442, 'ghn_ward_code' => '21012',
        'address' => 'Can Tho', 'phone' => '0900000000', 'province_code' => 'CT', 'is_active' => true,
    ]);
    $this->secondClinic = Branch::query()->create([
        'code' => 'SVC-B', 'name' => 'Clinic B', 'branch_type' => 'hybrid',
        'ghn_district_id' => 1442, 'ghn_ward_code' => '21012',
        'address' => 'Can Tho', 'phone' => '0900000000', 'province_code' => 'CT', 'is_active' => true,
    ]);
    $this->admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $this->manager = User::factory()->create(['role' => UserRole::BranchManager, 'branch_id' => $this->clinic->id]);
    $this->payload = [
        'name' => 'Skin care', 'slug' => 'skin-care', 'category' => 'skin_care',
        'price' => 300000, 'duration_minutes' => 60,
        'branches' => [['id' => $this->clinic->id, 'is_available' => true, 'capacity' => 2]],
    ];
});

test('admin creates and partially updates service with atomic ownership and branch replacement', function (): void {
    actingAsPortalUser($this, $this->admin);
    $id = $this->postJson('/api/v1/admin/services', $this->payload)->assertCreated()
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.sort_order', 0)
        ->assertJsonPath('data.branches.0.capacity', 2)->json('data.id');
    expect(Service::findOrFail($id)->admin_managed_at)->not->toBeNull();
    $this->patchJson("/api/v1/admin/services/{$id}", ['name' => 'Edited', 'is_active' => false])
        ->assertOk()->assertJsonPath('data.name', 'Edited')->assertJsonCount(1, 'data.branches');
    $this->patchJson("/api/v1/admin/services/{$id}", ['branches' => [
        ['id' => $this->secondClinic->id, 'is_available' => false, 'capacity' => 3],
    ]])->assertOk()->assertJsonCount(1, 'data.branches')
        ->assertJsonPath('data.branches.0.id', $this->secondClinic->id)
        ->assertJsonPath('data.branches.0.is_available', false);
    $this->patchJson("/api/v1/admin/services/{$id}", ['branches' => []])->assertOk()->assertJsonCount(0, 'data.branches');
});

test('archiving a service retains its identity and history, and restore leaves booking disabled', function (): void {
    actingAsPortalUser($this, $this->admin);
    $id = $this->postJson('/api/v1/admin/services', $this->payload)->assertCreated()->json('data.id');
    $appointment = Appointment::create([
        'appointment_number' => 'SVC-ARCHIVE-HISTORY', 'branch_id' => $this->clinic->id,
        'service_id' => $id, 'service_name' => 'Skin care', 'service_price' => 300000,
        'duration_minutes' => 60, 'status' => 'completed',
        'starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHour(),
    ]);
    $this->deleteJson("/api/v1/admin/services/{$id}")->assertOk();
    expect(Service::find($id))->toBeNull();
    expect(Service::withTrashed()->findOrFail($id)->is_active)->toBeFalse();
    expect($appointment->fresh()->service_id)->toBe($id);
    $trash = $this->getJson('/api/v1/admin/services/trash')->assertOk()->assertJsonPath('data.0.id', $id);
    expect($trash->json('data.0.deleted_at'))->not->toBeNull();
    $this->postJson("/api/v1/admin/services/{$id}/restore")->assertOk()
        ->assertJsonPath('data.id', $id)->assertJsonPath('data.is_active', false);
    expect(Service::findOrFail($id)->branches()->count())->toBe(1);
    expect($appointment->fresh()->service_id)->toBe($id);
    $this->getJson('/api/v1/admin/services/trash')->assertOk()->assertJsonCount(0, 'data');
});

test('future commitments block service archive and non-admin staff cannot access trash mutations', function (): void {
    actingAsPortalUser($this, $this->admin);
    $id = $this->postJson('/api/v1/admin/services', $this->payload)->assertCreated()->json('data.id');
    $appointment = Appointment::create([
        'appointment_number' => 'SVC-ARCHIVE-FUTURE', 'branch_id' => $this->clinic->id,
        'service_id' => $id, 'service_name' => 'Skin care', 'service_price' => 300000,
        'duration_minutes' => 60, 'status' => 'confirmed',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
    ]);
    $this->deleteJson("/api/v1/admin/services/{$id}")->assertStatus(409);
    expect(Service::findOrFail($id)->is_active)->toBeTrue();
    expect($appointment->fresh()->status->value)->toBe('confirmed');
    actingAsPortalUser($this, $this->manager);
    $this->getJson('/api/v1/admin/services/trash')->assertForbidden();
    $this->deleteJson("/api/v1/admin/services/{$id}")->assertForbidden();
    $this->postJson("/api/v1/admin/services/{$id}/restore")->assertForbidden();
});

test('cold electroporation does not count its own primary machine as an unresolved extra dependency', function (): void {
    $review = app(ClinicCatalogEvidence::class);
    $service = new Service([
        'name' => 'Điện Di Lạnh Vitamin C Vùng Nách',
        'description' => 'Dùng máy Cool-Relax II. Bước 1: Làm sạch. Bước 2: Điện di lạnh bằng máy Cool - Relax II. Bước 3: Thoa lotion.',
    ]);
    expect($review->classify($service)['completeness'])->toBe('primary_verified');
    $service->description .= ' Bước 4: Xông bằng máy khác.';
    expect($review->classify($service)['completeness'])->toBe('partial');
});

test('list composes filters search sorting and bounded pagination with stable ties', function (): void {
    actingAsPortalUser($this, $this->admin);
    $ids = [];
    foreach (['one', 'two', 'three'] as $slug) {
        $ids[] = $this->postJson('/api/v1/admin/services', array_replace($this->payload, ['slug' => $slug]))
            ->assertCreated()->json('data.id');
    }
    $query = '/api/v1/admin/services?search=Skin&category=skin_care&is_active=1&branch_id='.$this->clinic->id.'&sort_by=price&sort_direction=asc&per_page=1&page=2';
    $this->getJson($query)->assertOk()->assertJsonPath('meta.pagination.total', 3)
        ->assertJsonPath('meta.pagination.last_page', 3)->assertJsonPath('data.0.id', $ids[1]);
    $this->getJson('/api/v1/admin/services?sort_by=price&sort_direction=desc')->assertOk()->assertJsonPath('data.0.id', $ids[2]);
    $this->getJson('/api/v1/admin/services?is_active=0')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/admin/services?search=missing')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/admin/services?sort_by=slug;drop&per_page=101')->assertUnprocessable();
});

test('manager sees only own branch services and own pivots and cannot write', function (): void {
    actingAsPortalUser($this, $this->admin);
    $shared = $this->postJson('/api/v1/admin/services', array_replace($this->payload, ['branches' => [
        ...$this->payload['branches'], ['id' => $this->secondClinic->id, 'is_available' => true, 'capacity' => 4],
    ]]))->assertCreated()->json('data.id');
    $other = $this->postJson('/api/v1/admin/services', array_replace($this->payload, ['slug' => 'other', 'branches' => [
        ['id' => $this->secondClinic->id, 'is_available' => true, 'capacity' => 1],
    ]]))->assertCreated()->json('data.id');
    actingAsPortalUser($this, $this->manager);
    $this->getJson('/api/v1/admin/services')->assertOk()->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonCount(1, 'data.0.branches');
    $this->getJson("/api/v1/admin/services/{$shared}")->assertOk()->assertJsonCount(1, 'data.branches');
    $this->getJson("/api/v1/admin/services/{$other}")->assertNotFound();
    $this->getJson('/api/v1/admin/services?branch_id='.$this->secondClinic->id)->assertOk()->assertJsonCount(0, 'data');
    $this->postJson('/api/v1/admin/services', $this->payload)->assertForbidden();
    $this->patchJson("/api/v1/admin/services/{$shared}", ['name' => 'forbidden'])->assertForbidden();
    $this->manager->update(['branch_id' => null]);
    actingAsPortalUser($this, $this->manager->refresh());
    $this->getJson('/api/v1/admin/services')->assertOk()->assertJsonCount(0, 'data');
});

test('guest other roles and revoked staff sessions are rejected', function (): void {
    $this->getJson('/api/v1/admin/services')->assertUnauthorized();
    foreach ([UserRole::Customer, UserRole::Cashier, UserRole::SalesStaff, UserRole::Technician] as $role) {
        actingAsPortalUser($this, User::factory()->create(['role' => $role]));
        $this->getJson('/api/v1/admin/services')->assertForbidden();
        $this->postJson('/api/v1/admin/services', $this->payload)->assertForbidden();
    }
    actingAsPortalUser($this, $this->admin);
    $this->admin->increment('auth_generation');
    $this->getJson('/api/v1/admin/services')->assertUnauthorized();
});

test('mutation rejects invalid price duration branches media and protected ownership fields', function (array $invalid): void {
    actingAsPortalUser($this, $this->admin);
    $this->postJson('/api/v1/admin/services', array_replace($this->payload, $invalid))->assertUnprocessable();
    $this->assertDatabaseCount('services', 0);
    $this->assertDatabaseCount('branch_services', 0);
})->with([
    [['price' => -1]], [['duration_minutes' => 0]], [['duration_minutes' => 1.5]],
    [['slug' => 'INVALID SLUG']], [['name' => '']],
    [['branches' => [['id' => 99999, 'is_available' => true, 'capacity' => 1]]]],
    [['branches' => [['id' => 1, 'is_available' => true, 'capacity' => 0]]]],
    [['image_url' => 'cloudinary:someone/else']], [['image_url' => 'public/other.jpg']],
    [['image_url' => 'javascript:alert(1)']], [['image_upload_token' => 'arbitrary']],
    [['admin_managed_at' => '2026-01-01']],
]);

test('branch associations reject duplicates stores deleted branches and unexpected keys', function (): void {
    actingAsPortalUser($this, $this->admin);
    $this->postJson('/api/v1/admin/services', array_replace($this->payload, ['branches' => [
        ['id' => $this->clinic->id, 'is_available' => true, 'capacity' => 1, 'service_id' => 99],
    ]]))->assertUnprocessable();
    $this->postJson('/api/v1/admin/services', array_replace($this->payload, ['branches' => [
        ...$this->payload['branches'], ...$this->payload['branches'],
    ]]))->assertUnprocessable();
    $this->clinic->update(['branch_type' => 'store']);
    $this->postJson('/api/v1/admin/services', $this->payload)->assertUnprocessable();
    $this->clinic->update(['branch_type' => 'clinic']);
    $this->clinic->delete();
    $this->postJson('/api/v1/admin/services', $this->payload)->assertUnprocessable();
});

test('soft-deleted slug remains reserved and is never restored by admin create', function (): void {
    $deleted = Service::create(collect($this->payload)->except('branches')->all());
    $deleted->delete();
    $before = $deleted->fresh()->getAttributes();
    actingAsPortalUser($this, $this->admin);
    $this->postJson('/api/v1/admin/services', $this->payload)->assertUnprocessable();
    expect($deleted->fresh()->getAttributes())->toBe($before);
    $this->getJson("/api/v1/admin/services/{$deleted->id}")->assertNotFound();
    $this->getJson('/api/v1/admin/services')->assertOk()->assertJsonCount(0, 'data');
    $this->patchJson("/api/v1/admin/services/{$deleted->id}", ['name' => 'no restore'])->assertNotFound();
});

test('admin edits are protected against importer and preserve appointment snapshots and public catalog', function (): void {
    $record = ['sourceId' => 'M1A', 'sku' => 'M1A', 'name' => 'Imported', 'price' => 300000, 'durationMinutes' => 60];
    $mapped = app(ClinicServiceJsonMapper::class)->map($record);
    $service = Service::create($mapped['service']);
    $service->branches()->attach($this->clinic->id, ['is_available' => true, 'capacity' => 2]);
    $appointment = Appointment::create([
        'appointment_number' => 'APT-M1A', 'branch_id' => $this->clinic->id, 'service_id' => $service->id,
        'status' => 'pending', 'service_name' => 'Imported', 'service_price' => 300000,
        'duration_minutes' => 60, 'starts_at' => '2026-12-20 09:00:00', 'ends_at' => '2026-12-20 10:00:00',
    ]);
    $before = $appointment->fresh()->getAttributes();
    actingAsPortalUser($this, $this->admin);
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['name' => 'Admin', 'price' => 500000, 'duration_minutes' => 90, 'image_url' => 'https://example.test/service.jpg'])
        ->assertOk();
    $this->getJson('/api/v1/clinics/'.$this->clinic->id.'/services')->assertOk()
        ->assertJsonPath('data.0.name', 'Admin')->assertJsonPath('data.0.capacity', 2);
    $result = app(ClinicServiceJsonImportService::class)->importJson(json_encode([$record], JSON_THROW_ON_ERROR), $this->secondClinic);
    expect($result['skipped_admin_managed_services'])->toBe(1)
        ->and($service->fresh()->name)->toBe('Admin')
        ->and($service->branches()->count())->toBe(1)
        ->and($appointment->fresh()->getAttributes())->toBe($before);
    $this->patchJson("/api/v1/admin/services/{$service->id}", ['is_active' => false])->assertOk();
    $this->getJson('/api/v1/clinics/'.$this->clinic->id.'/services')->assertOk()->assertJsonCount(0, 'data');
});

test('write failure rolls back ownership and service edits', function (): void {
    $service = Service::create(collect($this->payload)->except('branches')->all());
    $event = 'eloquent.updating: '.Service::class;
    Event::listen($event, function (): never {
        throw new RuntimeException('Forced failure');
    });
    actingAsPortalUser($this, $this->admin);
    $this->withoutExceptionHandling();
    try {
        expect(fn () => $this->patchJson("/api/v1/admin/services/{$service->id}", ['name' => 'Not saved']))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }
    expect($service->fresh()->name)->toBe('Skin care')->and($service->fresh()->admin_managed_at)->toBeNull();
});

test('pivot failure rolls back service marker and all branch membership changes', function (): void {
    $service = Service::create(collect($this->payload)->except('branches')->all());
    $service->branches()->attach($this->clinic->id, ['is_available' => true, 'capacity' => 2]);
    // Isolated SQLite fault after sync has detached the original pivot.
    DB::unprepared("CREATE TRIGGER fail_service_pivot BEFORE INSERT ON branch_services BEGIN SELECT RAISE(ABORT, 'Forced pivot failure'); END");
    actingAsPortalUser($this, $this->admin);
    $this->withoutExceptionHandling();
    try {
        expect(fn () => $this->patchJson("/api/v1/admin/services/{$service->id}", [
            'name' => 'Should roll back',
            'branches' => [['id' => $this->secondClinic->id, 'is_available' => false, 'capacity' => 5]],
        ]))->toThrow(QueryException::class);
    } finally {
        DB::unprepared('DROP TRIGGER fail_service_pivot');
    }
    expect($service->fresh()->admin_managed_at)->toBeNull()
        ->and($service->fresh()->name)->toBe('Skin care')
        ->and($service->branches()->pluck('branches.id')->all())->toBe([$this->clinic->id])
        ->and((int) $service->branches()->first()->pivot->capacity)->toBe(2);
});

test('configured branches are not reported operational without equipment and eligible staff', function (): void {
    actingAsPortalUser($this, $this->admin);
    $type = EquipmentType::query()->create(['code' => 'READY', 'name' => 'Readiness machine', 'is_active' => true]);
    $id = $this->postJson('/api/v1/admin/services', $this->payload)->assertCreated()->json('data.id');
    Service::findOrFail($id)->equipmentRequirements()->create(['equipment_type_id' => $type->id, 'quantity' => 1]);
    $url = '/api/v1/admin/services?search=Skin';
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.branches.0.is_available', true)
        ->assertJsonPath('data.0.branches.0.readiness.ready', false)
        ->assertJsonPath('data.0.branches.0.readiness.equipment_ready', false)
        ->assertJsonPath('data.0.branches.0.readiness.eligible_technicians', 0);
    $unit = new EquipmentUnit(['name' => 'DEMO readiness']);
    $unit->forceFill(['equipment_type_id' => $type->id, 'branch_id' => $this->clinic->id, 'asset_code' => 'READY-A00001', 'status' => 'active'])->save();
    $staff = User::factory()->create(['role' => UserRole::Technician, 'branch_id' => $this->clinic->id, 'employment_status' => 'working']);
    // Off-duty today does not mean all future slots are unavailable.
    $staff->forceFill(['technician_schedule_configured_at' => now()])->save();
    $staff->technicianWorkingHours()->create(['weekday' => (now()->dayOfWeek + 1) % 7, 'starts_at' => '09:00', 'ends_at' => '17:00']);
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.branches.0.readiness.ready', true);
    $unit->forceFill(['status' => 'faulty'])->save();
    $this->getJson("/api/v1/admin/services/{$id}")->assertOk()->assertJsonPath('data.branches.0.readiness.equipment_ready', false);
    $unit->forceFill(['status' => 'active', 'branch_id' => $this->secondClinic->id])->save();
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.branches.0.readiness.equipment_ready', false);
    $unit->forceFill(['branch_id' => $this->clinic->id])->save();
    $staff->delete();
    $this->getJson($url)->assertOk()->assertJsonPath('data.0.branches.0.readiness.eligible_technicians', 0);
    expect(EquipmentUnit::count())->toBe(1);
});

test('explicit incomplete equipment configuration blocks new customer bookings without altering configured offerings', function (): void {
    actingAsPortalUser($this, $this->admin);
    $id = $this->postJson('/api/v1/admin/services', $this->payload)->assertCreated()->json('data.id');
    $service = Service::findOrFail($id);
    $customer = User::factory()->create(['role' => UserRole::Customer]);
    foreach ([['classification' => 'unresolved'], ['classification' => 'required', 'completeness' => 'partial'], ['classification' => 'required', 'completeness' => 'primary_verified']] as $review) {
        $service->update(['equipment_review' => $review]);
        actingAsPortalUser($this, $customer);
        $this->getJson('/api/v1/clinics/'.$this->clinic->id.'/services')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/v1/customer/appointments', ['branch_id' => $this->clinic->id, 'service_id' => $id,
            'appointment_date' => now()->addDays(3)->toDateString(), 'start_time' => '09:00'])->assertUnprocessable();
        expect($service->branches()->first()->pivot->is_available)->toBe(1);
    }
    $service->update(['equipment_review' => ['classification' => 'zero']]);
    $this->getJson('/api/v1/clinics/'.$this->clinic->id.'/services')->assertOk()->assertJsonCount(1, 'data');
});
