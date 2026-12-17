<?php

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentEquipmentRequirement;
use App\Models\Branch;
use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentType;
use App\Models\EquipmentUnit;
use App\Models\EquipmentUnitEvent;
use App\Models\Service;
use App\Models\User;
use App\Services\Admin\EquipmentIncidentService;
use App\Services\Customer\AppointmentService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/PortalStaffSession.php';
uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-14 08:00:00');
    CarbonImmutable::setTestNow('2026-12-14 08:00:00');
    $this->branch = Branch::create(['code' => 'POOL', 'name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000', 'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    User::factory()->count(5)->create(['role' => UserRole::Technician, 'branch_id' => $this->branch->id]);
    $this->admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $this->laser = EquipmentType::create(['code' => 'LASER', 'name' => 'Laser', 'is_active' => true]);
    $this->led = EquipmentType::create(['code' => 'LED', 'name' => 'LED', 'is_active' => true]);
    $this->laserCapacity = BranchEquipmentCapacity::create(['branch_id' => $this->branch->id, 'equipment_type_id' => $this->laser->id, 'quantity' => 1]);
    $this->a = Service::create(['name' => 'Service A', 'slug' => 'pool-a', 'category' => 'clinic', 'price' => 300000, 'duration_minutes' => 60, 'is_active' => true]);
    $this->b = Service::create(['name' => 'Service B', 'slug' => 'pool-b', 'category' => 'clinic', 'price' => 200000, 'duration_minutes' => 60, 'is_active' => true]);
    foreach ([$this->a, $this->b] as $service) {
        $service->branches()->attach($this->branch->id, ['capacity' => 5, 'is_available' => true]);
        $service->equipmentRequirements()->create(['equipment_type_id' => $this->laser->id, 'quantity' => 1]);
    }
    $this->payload = ['branch_id' => $this->branch->id, 'appointment_date' => '2026-12-21', 'start_time' => '09:00'];
    actingAsPortalUser($this, $this->admin);
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

function poolBook(object $test, Service $service, string $time = '09:00'): Appointment
{
    return app(AppointmentService::class)->create(User::factory()->create(['role' => UserRole::Customer]),
        [...$test->payload, 'service_id' => $service->id, 'start_time' => $time]);
}

function poolSlotUrl(object $test, Service $service): string
{
    return '/api/v1/clinics/'.$test->branch->id.'/services/'.$service->id.'/slots?date=2026-12-21';
}

test('Services share the equipment pool and reject full or partial overlaps but allow back-to-back', function (): void {
    $first = poolBook($this, $this->a);
    expect($first->equipment_snapshot_captured_at)->not->toBeNull()
        ->and($first->equipmentRequirements()->first()->quantity)->toBe(1);
    foreach (['09:00', '09:30'] as $time) {
        expect(fn () => poolBook($this, $this->b, $time))->toThrow(ValidationException::class);
    }
    $this->getJson(poolSlotUrl($this, $this->b))->assertOk()->assertJsonPath('data.slots.0.available', false)
        ->assertJsonPath('data.slots.0.remaining_capacity', 0);
    expect(poolBook($this, $this->b, '10:00')->id)->not->toBe($first->id);
    expect(Appointment::count())->toBe(2)->and(AppointmentEquipmentRequirement::count())->toBe(2);
});

test('capacity two admits two simultaneous bookings and rejects a third', function (): void {
    $this->laserCapacity->update(['quantity' => 2]);
    $this->getJson(poolSlotUrl($this, $this->a))->assertOk()->assertJsonPath('data.slots.0.remaining_capacity', 2);
    poolBook($this, $this->a);
    poolBook($this, $this->b);
    expect(fn () => poolBook($this, $this->a))->toThrow(ValidationException::class);
    expect(Appointment::count())->toBe(2);
});

test('multiple equipment quantities are converted into complete resource sets', function (): void {
    $this->laserCapacity->update(['quantity' => 5]);
    $this->a->equipmentRequirements()->update(['quantity' => 2]);
    $this->a->equipmentRequirements()->create(['equipment_type_id' => $this->led->id, 'quantity' => 3]);
    BranchEquipmentCapacity::create(['branch_id' => $this->branch->id, 'equipment_type_id' => $this->led->id, 'quantity' => 3]);
    $this->getJson(poolSlotUrl($this, $this->a))->assertOk()->assertJsonPath('data.slots.0.remaining_capacity', 1);
    $first = poolBook($this, $this->a);
    expect($first->equipmentRequirements()->pluck('quantity')->all())->toBe([2, 3]);
    expect(fn () => poolBook($this, $this->a))->toThrow(ValidationException::class);
    // Laser still has three free units, so Service B (laser only) remains bookable.
    poolBook($this, $this->b);
    expect(Appointment::count())->toBe(2);
});

test('peak sweep does not sum bookings that overlap the request but never overlap each other', function (): void {
    $this->laserCapacity->update(['quantity' => 2]);
    $this->a->branches()->updateExistingPivot($this->branch->id, ['capacity' => 2]);
    poolBook($this, $this->a, '09:00');
    poolBook($this, $this->a, '10:00');
    $this->getJson(poolSlotUrl($this, $this->a))->assertOk()->assertJsonPath('data.slots.1.remaining_capacity', 1);
    poolBook($this, $this->a, '09:30');
    expect(Appointment::count())->toBe(3);
    expect(fn () => poolBook($this, $this->b, '09:30'))->toThrow(ValidationException::class);
});

test('Service without equipment has a known empty snapshot and still respects technician and service capacity', function (): void {
    $this->a->equipmentRequirements()->delete();
    $this->laserCapacity->update(['quantity' => 0]);
    $this->a->branches()->updateExistingPivot($this->branch->id, ['capacity' => 1]);
    $first = poolBook($this, $this->a);
    expect($first->equipment_snapshot_captured_at)->not->toBeNull()->and($first->equipmentRequirements()->count())->toBe(0);
    expect(fn () => poolBook($this, $this->a))->toThrow(ValidationException::class);
    $this->getJson(poolSlotUrl($this, $this->a))->assertOk()->assertJsonPath('data.slots.0.remaining_capacity', 0);
    // A Service requiring a missing/inactive/zero capacity resource cannot book.
    expect(fn () => poolBook($this, $this->b))->toThrow(ValidationException::class);
});

test('available equipment cannot compensate for exhausted technicians', function (): void {
    $this->laserCapacity->update(['quantity' => 10]);
    User::query()->where('role', 'technician')->where('branch_id', $this->branch->id)->where('id', '!=', User::where('role', 'technician')->min('id'))->update(['employment_status' => 'left']);
    poolBook($this, $this->a);
    $this->getJson(poolSlotUrl($this, $this->b))->assertOk()->assertJsonPath('data.slots.0.available', false);
    expect(fn () => poolBook($this, $this->b))->toThrow(ValidationException::class);
});

test('confirm start cancel complete and reassignment never duplicate or rewrite equipment snapshots', function (): void {
    $first = poolBook($this, $this->a);
    $before = $first->equipmentRequirements()->first()->getAttributes();
    $url = '/api/v1/admin/appointments/'.$first->id;
    $replacement = User::where('role', 'technician')->where('id', '!=', $first->technician_id)->firstOrFail();
    $this->postJson($url.'/assign-technician', ['technician_id' => $replacement->id])->assertOk();
    $this->postJson($url.'/confirm')->assertOk();
    $this->postJson($url.'/start')->assertOk();
    expect(fn () => poolBook($this, $this->b))->toThrow(ValidationException::class);
    $this->postJson($url.'/complete')->assertOk();
    expect($first->equipmentRequirements()->first()->getAttributes())->toBe($before);
    $second = poolBook($this, $this->b);
    $this->postJson('/api/v1/admin/appointments/'.$second->id.'/cancel')->assertOk();
    poolBook($this, $this->a);
    expect(AppointmentEquipmentRequirement::count())->toBe(3);
});

test('editing or hiding Service preserves historical requirement snapshots and equipment occupancy', function (): void {
    $first = poolBook($this, $this->a);
    $snapshot = $first->equipmentRequirements()->first()->getAttributes();
    $this->patchJson('/api/v1/admin/services/'.$this->a->id, ['is_active' => false, 'equipment_requirements' => []])->assertOk();
    expect($first->equipmentRequirements()->first()->getAttributes())->toBe($snapshot);
    expect(fn () => poolBook($this, $this->b))->toThrow(ValidationException::class);
});

test('unknown legacy appointment blocks equipment conservatively without guessing history', function (): void {
    $legacy = Appointment::create(['appointment_number' => 'LEGACY-POOL', 'branch_id' => $this->branch->id, 'service_id' => $this->a->id,
        'status' => 'pending', 'service_name' => 'Historical unknown', 'service_price' => 123, 'duration_minutes' => 60,
        'starts_at' => '2026-12-21 09:00:00', 'ends_at' => '2026-12-21 10:00:00']);
    $before = $legacy->fresh()->getAttributes();
    expect(fn () => poolBook($this, $this->b))->toThrow(ValidationException::class);
    $this->getJson(poolSlotUrl($this, $this->b))->assertOk()->assertJsonPath('data.slots.0.available', false);
    $this->a->equipmentRequirements()->delete();
    poolBook($this, $this->a);
    expect($legacy->fresh()->getAttributes())->toBe($before)->and($legacy->equipmentRequirements()->count())->toBe(0);
    $legacy->update(['status' => 'cancelled']);
    poolBook($this, $this->b);
});

test('capacity decreases use peak snapshot occupancy and reject only unsafe reductions', function (): void {
    $this->laserCapacity->update(['quantity' => 4]);
    poolBook($this, $this->a, '09:00');
    poolBook($this, $this->b, '10:00');
    $url = '/api/v1/admin/branches/'.$this->branch->id.'/equipment-capacities';
    $payload = fn (int $qty) => ['capacities' => [['equipment_type_id' => $this->laser->id, 'quantity' => $qty]]];
    $this->putJson($url, $payload(1))->assertOk();
    $this->putJson($url, $payload(0))->assertUnprocessable();
    expect($this->laserCapacity->fresh()->quantity)->toBe(1);
    poolBook($this, $this->a, '11:00');
});

test('customer HTTP and Admin walk-in share allocation rules with existing envelopes', function (): void {
    $customer = User::factory()->create(['role' => UserRole::Customer]);
    actingAsPortalUser($this, $customer);
    $id = $this->postJson('/api/v1/customer/appointments', [...$this->payload, 'service_id' => $this->a->id])->assertCreated()
        ->assertJsonPath('success', true)->assertJsonStructure(['data' => ['technician', 'service', 'starts_at', 'ends_at']])->json('data.id');
    actingAsPortalUser($this, $this->admin);
    $this->postJson('/api/v1/admin/appointments/walk-in', [...$this->payload, 'service_id' => $this->b->id, 'customer_name' => 'Walk-in'])->assertUnprocessable();
    actingAsPortalUser($this, $customer);
    $this->postJson('/api/v1/customer/appointments/'.$id.'/cancel')->assertOk();
    actingAsPortalUser($this, $this->admin);
    $this->postJson('/api/v1/admin/appointments/walk-in', [...$this->payload, 'service_id' => $this->b->id, 'customer_name' => 'Walk-in'])->assertCreated();
});

test('snapshot insertion failure rolls back Appointment and every partially inserted requirement', function (): void {
    BranchEquipmentCapacity::create(['branch_id' => $this->branch->id, 'equipment_type_id' => $this->led->id, 'quantity' => 1]);
    $this->a->equipmentRequirements()->create(['equipment_type_id' => $this->led->id, 'quantity' => 1]);
    $event = 'eloquent.creating: '.AppointmentEquipmentRequirement::class;
    $count = 0;
    Event::listen($event, function () use (&$count): void {
        if (++$count === 2) {
            throw new RuntimeException('Forced snapshot failure');
        }
    });
    try {
        expect(fn () => poolBook($this, $this->a))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }
    expect(Appointment::count())->toBe(0)->and(AppointmentEquipmentRequirement::count())->toBe(0);
    poolBook($this, $this->a);
    expect(AppointmentEquipmentRequirement::count())->toBe(2);
});

test('quantity greater than one uses weighted occupancy rather than Appointment counts', function (): void {
    $this->laserCapacity->update(['quantity' => 3]);
    $this->a->equipmentRequirements()->update(['quantity' => 2]);
    $this->getJson(poolSlotUrl($this, $this->a))->assertOk()->assertJsonPath('data.slots.0.remaining_capacity', 1);
    poolBook($this, $this->a);
    expect(fn () => poolBook($this, $this->a))->toThrow(ValidationException::class);
    poolBook($this, $this->b);
    expect(fn () => poolBook($this, $this->b))->toThrow(ValidationException::class);
});

test('long appointments block equipment through their entire duration', function (): void {
    $this->a->update(['duration_minutes' => 90]);
    poolBook($this, $this->a);
    expect(fn () => poolBook($this, $this->b, '10:00'))->toThrow(ValidationException::class);
    poolBook($this, $this->b, '10:30');
    expect(Appointment::count())->toBe(2);
});

test('inactive or missing branch equipment prevents new allocation without borrowing another branch pool', function (): void {
    $this->laserCapacity->delete();
    $other = $this->branch->replicate();
    $other->code = 'POOL-B';
    $other->save();
    BranchEquipmentCapacity::create(['branch_id' => $other->id, 'equipment_type_id' => $this->laser->id, 'quantity' => 10]);
    expect(fn () => poolBook($this, $this->a))->toThrow(ValidationException::class);
    $this->getJson(poolSlotUrl($this, $this->a))->assertOk()->assertJsonPath('data.slots.0.remaining_capacity', 0);
    BranchEquipmentCapacity::create(['branch_id' => $this->branch->id, 'equipment_type_id' => $this->laser->id, 'quantity' => 10]);
    $this->laser->update(['is_active' => false]);
    expect(fn () => poolBook($this, $this->a))->toThrow(ValidationException::class);
});

test('known empty snapshot does not become an unknown legacy allocation when Service requirements change', function (): void {
    $this->a->equipmentRequirements()->delete();
    $first = poolBook($this, $this->a);
    $this->patchJson('/api/v1/admin/services/'.$this->a->id, ['equipment_requirements' => [['equipment_type_id' => $this->laser->id, 'quantity' => 1]]])->assertOk();
    poolBook($this, $this->b);
    expect($first->fresh()->equipment_snapshot_captured_at)->not->toBeNull()
        ->and($first->equipmentRequirements()->count())->toBe(0);
});

test('Service capacity cannot be reduced below already reserved peak while safe reduction is accepted', function (): void {
    $this->laserCapacity->update(['quantity' => 5]);
    poolBook($this, $this->a);
    poolBook($this, $this->a);
    $url = '/api/v1/admin/services/'.$this->a->id;
    $payload = fn (int $qty) => ['branches' => [['id' => $this->branch->id, 'is_available' => true, 'capacity' => $qty]]];
    $this->patchJson($url, $payload(1))->assertUnprocessable();
    $this->patchJson($url, $payload(2))->assertOk();
    expect(Appointment::count())->toBe(2)->and(AppointmentEquipmentRequirement::count())->toBe(2);
});

test('physical units replace the zero legacy pool and notify only the displaced commitment', function (): void {
    $this->laserCapacity->update(['quantity' => 0]);
    $endpoint = '/api/v1/admin/equipment-units';
    $payload = ['branch_id' => $this->branch->id, 'equipment_type_id' => $this->laser->id];
    $ids = [];
    foreach (range(1, 3) as $number) {
        $ids[] = $this->postJson($endpoint, [...$payload, 'name' => 'Laser '.$number])->assertCreated()
            ->assertJsonPath('data.asset_code', 'LASER-A0000'.$number)->json('data.id');
    }
    $confirmed = poolBook($this, $this->a);
    $confirmed->update(['status' => 'confirmed']);
    $pending = poolBook($this, $this->b);
    $this->postJson($endpoint.'/'.$ids[0].'/status', ['status' => 'faulty', 'reason' => 'Cần kiểm tra'])->assertOk();
    expect(DB::table('appointment_equipment_incidents')->count())->toBe(0);
    $this->postJson($endpoint.'/'.$ids[1].'/maintenance', [
        'starts_at' => '2026-12-21T09:30:00+07:00', 'ends_at' => '2026-12-21T10:30:00+07:00',
        'reason' => 'Bảo trì định kỳ',
    ])->assertOk();
    $incident = DB::table('appointment_equipment_incidents')->sole();
    expect($incident->appointment_id)->toBe($pending->id);
    expect($pending->refresh()->status->value)->toBe('pending');
    $this->getJson(poolSlotUrl($this, $this->a))->assertOk()->assertJsonPath('data.slots.0.remaining_capacity', 0);
    $read = '/api/v1/customer/appointments/equipment-notifications/'.$incident->notification_id.'/read';
    actingAsPortalUser($this, $confirmed->user);
    $this->postJson($read)->assertNotFound();
    actingAsPortalUser($this, $pending->user);
    $this->postJson($read)->assertOk();
    expect(DB::table('appointment_equipment_incidents')->sole()->resolved_at)->toBeNull();
    actingAsPortalUser($this, $this->admin);
    $this->postJson($endpoint.'/'.$ids[0].'/status', ['status' => 'active', 'reason' => 'Đã kiểm tra'])->assertOk();
    expect(DB::table('appointment_equipment_incidents')->sole()->resolved_at)->toBeNull();
    $this->postJson('/api/v1/admin/appointments/'.$pending->id.'/incidents/'.$incident->id.'/resolve',
        ['resolution_notes' => 'Đã kiểm tra và xác nhận phục vụ theo lịch.'])->assertOk();
    expect(DB::table('appointment_equipment_incidents')->sole()->resolved_at)->not->toBeNull();
});

test('leaves legacy positive capacity alone and protects physical pools from manual edits', function (): void {
    $endpoint = '/api/v1/admin/equipment-units';
    $payload = ['branch_id' => $this->branch->id, 'equipment_type_id' => $this->laser->id, 'name' => 'Laser'];
    $this->postJson($endpoint, $payload)->assertUnprocessable();
    $this->laserCapacity->update(['quantity' => 0]);
    $id = $this->postJson($endpoint, $payload)->assertCreated()->json('data.id');
    $this->putJson('/api/v1/admin/branches/'.$this->branch->id.'/equipment-capacities', ['capacities' => [
        ['equipment_type_id' => $this->laser->id, 'quantity' => 2],
    ]])->assertUnprocessable();
    $other = $this->branch->replicate();
    $other->code = 'OTHER-POOL';
    $other->save();
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager, 'branch_id' => $other->id]));
    $this->getJson($endpoint.'/'.$id)->assertNotFound();
    $this->postJson($endpoint.'/'.$id.'/status', ['status' => 'retired', 'reason' => 'Ngoài phạm vi'])->assertNotFound();
});

test('impact preview is read only and uses the same prioritized allocation as status mutation', function (): void {
    $this->laserCapacity->update(['quantity' => 0]);
    $unit = $this->postJson('/api/v1/admin/equipment-units', [
        'branch_id' => $this->branch->id, 'equipment_type_id' => $this->laser->id, 'name' => 'Laser',
    ])->assertCreated()->json('data.id');
    $appointment = poolBook($this, $this->a);
    $beforeEvents = EquipmentUnitEvent::count();
    $this->postJson("/api/v1/admin/equipment-units/{$unit}/impact-preview", ['status' => 'faulty'])
        ->assertOk()->assertJsonPath('data.impacted.0.id', $appointment->id)->assertJsonCount(0, 'data.fulfillable');
    expect(EquipmentUnit::findOrFail($unit)->status)->toBe('active')
        ->and(EquipmentUnitEvent::count())->toBe($beforeEvents);
    $this->assertDatabaseCount('appointment_equipment_incidents', 0);
    $this->postJson("/api/v1/admin/equipment-units/{$unit}/status", ['status' => 'faulty', 'reason' => 'Emergency'])->assertOk();
    $this->assertDatabaseHas('appointment_equipment_incidents', ['appointment_id' => $appointment->id, 'resolved_at' => null]);
});

test('maintenance preview clips intervals without persisting a maintenance event', function (): void {
    $this->laserCapacity->update(['quantity' => 0]);
    $unit = $this->postJson('/api/v1/admin/equipment-units', [
        'branch_id' => $this->branch->id, 'equipment_type_id' => $this->laser->id, 'name' => 'Laser',
    ])->assertCreated()->json('data.id');
    $appointment = poolBook($this, $this->a);
    $url = "/api/v1/admin/equipment-units/{$unit}/impact-preview";
    $this->postJson($url, ['status' => 'active', 'starts_at' => '2026-12-21T10:00:00+07:00', 'ends_at' => '2026-12-21T11:00:00+07:00'])
        ->assertOk()->assertJsonCount(0, 'data.impacted');
    $this->postJson($url, ['status' => 'active', 'starts_at' => '2026-12-21T09:30:00+07:00', 'ends_at' => '2026-12-21T10:30:00+07:00'])
        ->assertOk()->assertJsonPath('data.impacted.0.id', $appointment->id);
    expect(EquipmentUnitEvent::where('kind', 'maintenance')->count())->toBe(0);
});

test('transfer preserves asset identity requires acknowledgement and leaves source commitment actionable', function (): void {
    $this->laserCapacity->update(['quantity' => 0]);
    $unit = $this->postJson('/api/v1/admin/equipment-units', [
        'branch_id' => $this->branch->id, 'equipment_type_id' => $this->laser->id, 'name' => 'Laser',
    ])->assertCreated()->json('data');
    $appointment = poolBook($this, $this->a);
    $destination = $this->branch->replicate();
    $destination->code = 'TRANSFER';
    $destination->save();
    $url = "/api/v1/admin/equipment-units/{$unit['id']}/transfer";
    $payload = ['branch_id' => $destination->id, 'reason' => 'Điều chuyển'];
    $this->postJson($url, $payload)->assertUnprocessable();
    $this->postJson($url, [...$payload, 'confirm_impact' => true])->assertOk()
        ->assertJsonPath('data.asset_code', $unit['asset_code'])->assertJsonPath('data.branch_id', $destination->id)
        ->assertJsonPath('data.status', 'active');
    $this->assertDatabaseHas('appointment_equipment_incidents', ['appointment_id' => $appointment->id, 'resolved_at' => null]);
    $this->putJson('/api/v1/admin/branches/'.$this->branch->id.'/equipment-capacities', ['capacities' => [
        ['equipment_type_id' => $this->laser->id, 'quantity' => 5],
    ]])->assertUnprocessable();
    // A later source-side reconciliation must not resolve an incident just because the final asset left.
    DB::transaction(function () use ($appointment): void {
        $result = app(EquipmentIncidentService::class)->evaluate($this->branch->id);
        expect(array_keys($result['impacted']))->toBe([$appointment->id]);
    });
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager, 'branch_id' => $destination->id]));
    $this->postJson($url, [...$payload, 'confirm_impact' => true])->assertForbidden();
});

test('preview remains scoped and retired assets cannot be transferred or resurrected', function (): void {
    $this->laserCapacity->update(['quantity' => 0]);
    $unit = $this->postJson('/api/v1/admin/equipment-units', [
        'branch_id' => $this->branch->id, 'equipment_type_id' => $this->laser->id, 'name' => 'Laser',
    ])->assertCreated()->json('data.id');
    $this->postJson("/api/v1/admin/equipment-units/{$unit}/status", ['status' => 'retired', 'reason' => 'End of service'])->assertOk();
    $this->postJson("/api/v1/admin/equipment-units/{$unit}/status", ['status' => 'active', 'reason' => 'No'])->assertUnprocessable();
    $this->postJson("/api/v1/admin/equipment-units/{$unit}/transfer", ['branch_id' => $this->branch->id, 'reason' => 'No', 'confirm_impact' => true])->assertUnprocessable();
    $other = $this->branch->replicate();
    $other->code = 'SCOPE';
    $other->save();
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager, 'branch_id' => $other->id]));
    $this->postJson("/api/v1/admin/equipment-units/{$unit}/impact-preview", ['status' => 'active'])->assertNotFound();
});

test('equipment changes do not notify a commitment whose only shortage is another pool', function (): void {
    $this->laserCapacity->update(['quantity' => 0]);
    $payload = ['branch_id' => $this->branch->id, 'equipment_type_id' => $this->laser->id, 'name' => 'Laser'];
    $unit = $this->postJson('/api/v1/admin/equipment-units', $payload)->assertCreated()->json('data.id');
    $this->postJson('/api/v1/admin/equipment-units', $payload)->assertCreated();
    $appointment = poolBook($this, $this->a);
    $appointment->equipmentRequirements()->create(['equipment_type_id' => $this->led->id, 'quantity' => 1]);
    $this->postJson("/api/v1/admin/equipment-units/{$unit}/impact-preview", ['status' => 'faulty'])
        ->assertOk()->assertJsonCount(0, 'data.impacted');
    $this->postJson("/api/v1/admin/equipment-units/{$unit}/status", ['status' => 'faulty', 'reason' => 'Emergency'])->assertOk();
    $this->assertDatabaseCount('appointment_equipment_incidents', 0);
    $this->assertDatabaseCount('notifications', 0);
    $this->getJson("/api/v1/admin/equipment-units/{$unit}/reservations")->assertOk()
        ->assertJsonPath('data.0.id', $appointment->id)->assertJsonPath('meta.pagination.total', 1);
});
