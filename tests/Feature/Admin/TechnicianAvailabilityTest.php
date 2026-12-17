<?php

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\BranchBusinessHour;
use App\Models\Service;
use App\Models\User;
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
    $fields = ['name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000', 'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true];
    $this->branch = Branch::create(['code' => 'TECH-A', ...$fields]);
    $this->other = Branch::create(['code' => 'TECH-B', ...$fields]);
    $this->technicians = User::factory()->count(2)->create(['role' => UserRole::Technician, 'branch_id' => $this->branch->id]);
    $this->admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $this->manager = User::factory()->create(['role' => UserRole::BranchManager, 'branch_id' => $this->branch->id]);
    $this->customer = User::factory()->create(['role' => UserRole::Customer]);
    $this->service = Service::create(['name' => 'Care', 'slug' => 'tech-care', 'category' => 'clinic', 'price' => 300000, 'duration_minutes' => 60, 'is_active' => true]);
    $this->service->branches()->attach($this->branch->id, ['capacity' => 3, 'is_available' => true]);
    $this->payload = ['branch_id' => $this->branch->id, 'service_id' => $this->service->id, 'appointment_date' => '2026-12-21', 'start_time' => '09:00'];
    $this->hoursUrl = '/api/v1/admin/staff/'.$this->technicians[0]->id.'/working-hours';
    $this->slotUrl = '/api/v1/clinics/'.$this->branch->id.'/services/'.$this->service->id.'/slots?date=2026-12-21';
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

test('customer does not choose technician and walk-in uses deterministic automatic allocation', function (): void {
    actingAsPortalUser($this, $this->customer);
    $this->postJson('/api/v1/customer/appointments', [...$this->payload, 'technician_id' => $this->technicians[1]->id])
        ->assertCreated()->assertJsonPath('data.technician.id', $this->technicians[0]->id)->assertJsonPath('data.status', 'pending');
    actingAsPortalUser($this, $this->admin);
    $this->postJson('/api/v1/admin/appointments/walk-in', [...$this->payload, 'customer_name' => 'Walk-in'])
        ->assertCreated()->assertJsonPath('data.technician.id', $this->technicians[1]->id);
    $this->postJson('/api/v1/admin/appointments/walk-in', [...$this->payload, 'customer_name' => 'Third'])
        ->assertUnprocessable();
    expect(Appointment::count())->toBe(2);
    $this->getJson($this->slotUrl)->assertOk()->assertJsonPath('data.slots.0.available', false);
});

test('allocation blocks overlaps across Services and allows back-to-back appointments', function (): void {
    $this->technicians[1]->update(['employment_status' => 'left']);
    $first = app(AppointmentService::class)->create($this->customer, $this->payload);
    $secondService = Service::create(['name' => 'Other', 'slug' => 'tech-other', 'category' => 'clinic', 'price' => 200000, 'duration_minutes' => 60, 'is_active' => true]);
    $secondService->branches()->attach($this->branch->id, ['is_available' => true, 'capacity' => 3]);
    $otherCustomer = User::factory()->create(['role' => UserRole::Customer]);
    expect(fn () => app(AppointmentService::class)->create($otherCustomer, [...$this->payload, 'service_id' => $secondService->id, 'start_time' => '09:30']))
        ->toThrow(ValidationException::class);
    $next = app(AppointmentService::class)->create($otherCustomer, [...$this->payload, 'service_id' => $secondService->id, 'start_time' => '10:00']);
    expect($next->technician_id)->toBe($first->technician_id)->and($next->starts_at->equalTo($first->ends_at))->toBeTrue();
});

test('left transferred and soft-deleted technicians are excluded', function (string $case): void {
    $this->technicians[1]->update(['employment_status' => 'left']);
    if ($case === 'left') {
        $this->technicians[0]->update(['employment_status' => 'left']);
    } elseif ($case === 'branch') {
        $this->technicians[0]->update(['branch_id' => $this->other->id]);
    } else {
        $this->technicians[0]->delete();
    }
    $this->getJson($this->slotUrl)->assertOk()->assertJsonPath('data.slots.0.remaining_capacity', 0);
    expect(fn () => app(AppointmentService::class)->create($this->customer, $this->payload))
        ->toThrow(ValidationException::class);
    expect(Appointment::count())->toBe(0);
})->with(['left', 'branch', 'trashed']);

test('unconfigured fallback follows branch hours and configured empty means unavailable', function (): void {
    actingAsPortalUser($this, $this->manager);
    $this->getJson($this->hoursUrl)->assertOk()->assertJsonPath('data.configured', false)->assertJsonPath('data.fallback', 'clinic_business_hours');
    $this->technicians[1]->update(['employment_status' => 'left']);
    BranchBusinessHour::create(['branch_id' => $this->branch->id, 'weekday' => 1, 'opens_at' => '10:00:00', 'closes_at' => '17:00:00', 'is_closed' => false]);
    expect(fn () => app(AppointmentService::class)->create($this->customer, $this->payload))->toThrow(ValidationException::class);
    $this->getJson($this->slotUrl)->assertOk()->assertJsonPath('data.slots.0.start_at', '2026-12-21T10:00:00+07:00');
    $this->putJson($this->hoursUrl, ['intervals' => []])->assertOk()->assertJsonPath('data.configured', true)->assertJsonPath('data.fallback', null);
    expect(fn () => app(AppointmentService::class)->create($this->customer, [...$this->payload, 'start_time' => '10:00']))->toThrow(ValidationException::class);
});

test('weekly intervals must cover entire duration without crossing breaks or closed weekdays', function (): void {
    actingAsPortalUser($this, $this->manager);
    $this->technicians[1]->update(['employment_status' => 'left']);
    $this->putJson($this->hoursUrl, ['intervals' => [
        ['weekday' => 1, 'starts_at' => '09:00', 'ends_at' => '10:00'],
        ['weekday' => 1, 'starts_at' => '11:00', 'ends_at' => '12:00'],
    ]])->assertOk();
    $this->getJson($this->slotUrl)->assertOk()->assertJsonPath('data.slots.0.available', true)
        ->assertJsonPath('data.slots.1.available', false)->assertJsonPath('data.slots.2.available', false)
        ->assertJsonPath('data.slots.4.available', true);
    expect(fn () => app(AppointmentService::class)->create($this->customer, [...$this->payload, 'start_time' => '09:30']))->toThrow(ValidationException::class);
    expect(fn () => app(AppointmentService::class)->create($this->customer, [...$this->payload, 'appointment_date' => '2026-12-22']))->toThrow(ValidationException::class);
    $appointment = app(AppointmentService::class)->create($this->customer, $this->payload);
    expect($appointment->ends_at->format('H:i'))->toBe('10:00');
    $this->putJson($this->hoursUrl, ['intervals' => []])->assertUnprocessable();
    expect($this->technicians[0]->technicianWorkingHours()->count())->toBe(2);
});

test('schedule API rejects overlap overnight malformed intervals and enforces branch roles', function (): void {
    actingAsPortalUser($this, $this->manager);
    foreach ([
        [['weekday' => 1, 'starts_at' => '10:00', 'ends_at' => '09:00']],
        [['weekday' => 1, 'starts_at' => '22:00', 'ends_at' => '02:00']],
        [['weekday' => 7, 'starts_at' => '09:00', 'ends_at' => '10:00']],
        [['weekday' => 1, 'starts_at' => '09:00', 'ends_at' => '10:00'], ['weekday' => 1, 'starts_at' => '09:30', 'ends_at' => '11:00']],
    ] as $intervals) {
        $this->putJson($this->hoursUrl, ['intervals' => $intervals])->assertUnprocessable();
    }
    $foreign = User::factory()->create(['role' => UserRole::Technician, 'branch_id' => $this->other->id]);
    $this->getJson('/api/v1/admin/staff/'.$foreign->id.'/working-hours')->assertNotFound();
    $this->putJson('/api/v1/admin/staff/'.$foreign->id.'/working-hours', ['intervals' => []])->assertNotFound();
    actingAsPortalUser($this, $this->technicians[0]);
    $this->putJson($this->hoursUrl, ['intervals' => []])->assertForbidden();
    actingAsPortalUser($this, $this->admin);
    $this->putJson('/api/v1/admin/staff/'.$foreign->id.'/working-hours', ['intervals' => []])->assertOk();
});

test('reassignment checks hours and overlap and releases previous technician', function (): void {
    $appointment = app(AppointmentService::class)->create($this->customer, $this->payload);
    actingAsPortalUser($this, $this->admin);
    $secondUrl = '/api/v1/admin/staff/'.$this->technicians[1]->id.'/working-hours';
    $this->putJson($secondUrl, ['intervals' => []])->assertOk();
    $action = '/api/v1/admin/appointments/'.$appointment->id.'/assign-technician';
    $this->postJson($action, ['technician_id' => $this->technicians[1]->id])->assertUnprocessable();
    $this->putJson($secondUrl, ['intervals' => [['weekday' => 1, 'starts_at' => '09:00', 'ends_at' => '17:00']]])->assertOk();
    $this->postJson($action, ['technician_id' => $this->technicians[1]->id])->assertOk()->assertJsonPath('data.technician.id', $this->technicians[1]->id);
    $next = app(AppointmentService::class)->create(User::factory()->create(['role' => UserRole::Customer]), $this->payload);
    expect($next->technician_id)->toBe($this->technicians[0]->id);
    $this->postJson($action, ['technician_id' => $this->technicians[0]->id])->assertUnprocessable();
});

test('failed appointment insertion rolls back allocation and retry can use same technician', function (): void {
    $event = 'eloquent.created: '.Appointment::class;
    Event::listen($event, function (): never {
        throw new RuntimeException('Forced booking failure');
    });
    try {
        expect(fn () => app(AppointmentService::class)->create($this->customer, $this->payload))->toThrow(RuntimeException::class);
    } finally {
        Event::forget($event);
    }
    expect(Appointment::count())->toBe(0);
    expect(app(AppointmentService::class)->create($this->customer, $this->payload)->technician_id)->toBe($this->technicians[0]->id);
});

test('only effective appointment statuses reserve technician time across Services', function (string $status, bool $blocked): void {
    $this->technicians[1]->update(['employment_status' => 'left']);
    $otherService = Service::create(['name' => 'Other', 'slug' => 'status-other', 'category' => 'clinic', 'price' => 1, 'duration_minutes' => 60]);
    Appointment::create(['appointment_number' => 'TECH-STATUS', 'branch_id' => $this->branch->id, 'service_id' => $otherService->id,
        'technician_id' => $this->technicians[0]->id, 'status' => $status,
        'service_name' => 'Other', 'service_price' => 1, 'duration_minutes' => 60,
        'starts_at' => '2026-12-21 09:00:00', 'ends_at' => '2026-12-21 10:00:00']);
    $this->getJson($this->slotUrl)->assertOk()->assertJsonPath('data.slots.0.available', ! $blocked);
    if ($blocked) {
        expect(fn () => app(AppointmentService::class)->create($this->customer, $this->payload))->toThrow(ValidationException::class);
    } else {
        expect(app(AppointmentService::class)->create($this->customer, $this->payload)->technician_id)->toBe($this->technicians[0]->id);
    }
})->with([['pending', true], ['confirmed', true], ['in_progress', true], ['cancelled', false], ['completed', false], ['no_show', false]]);

test('date exceptions override weekly hours and partial unavailability leaves later slots open', function (): void {
    $this->technicians[1]->update(['employment_status' => 'left']);
    actingAsPortalUser($this, $this->admin);
    $date = '2026-12-21';
    $weekly = [['weekday' => 1, 'starts_at' => '09:00', 'ends_at' => '12:00']];
    $exception = ['date' => $date, 'mode' => 'unavailable', 'intervals' => [], 'reason' => 'Không có mặt'];
    $this->putJson($this->hoursUrl, ['exceptions' => [$exception]])->assertOk()
        ->assertJsonPath('data.configured', false)
        ->assertJsonPath('data.exceptions.0.reason', 'Không có mặt');
    $this->getJson($this->slotUrl)->assertOk()->assertJsonPath('data.slots.0.available', false);

    $exception['intervals'] = [['starts_at' => '09:30', 'ends_at' => '10:00']];
    $this->putJson($this->hoursUrl, ['intervals' => $weekly, 'exceptions' => [$exception]])->assertOk();
    $this->getJson($this->slotUrl)->assertOk()->assertJsonPath('data.slots.0.available', false);
    $this->postJson('/api/v1/admin/appointments/walk-in', [...$this->payload, 'customer_name' => 'Walk-in'])->assertUnprocessable();

    $exception['mode'] = 'override';
    $exception['intervals'] = [['starts_at' => '14:00', 'ends_at' => '16:00']];
    $this->putJson($this->hoursUrl, ['intervals' => $weekly, 'exceptions' => [$exception]])->assertOk();
    $this->postJson('/api/v1/admin/appointments/walk-in', [...$this->payload, 'start_time' => '14:00', 'customer_name' => 'Walk-in'])->assertCreated();

    $this->putJson($this->hoursUrl, ['intervals' => $weekly, 'exceptions' => []])->assertUnprocessable();
    $this->getJson($this->hoursUrl)->assertOk()->assertJsonPath('data.exceptions.0.mode', 'override');
    expect(Appointment::count())->toBe(1);
});

test('unexpected absence preview remains read only and emergency confirmation flags unresolved appointments', function (): void {
    $appointment = app(AppointmentService::class)->create($this->customer, $this->payload);
    actingAsPortalUser($this, $this->admin);
    $payload = ['exceptions' => [['date' => '2026-12-21', 'mode' => 'unavailable', 'intervals' => [], 'reason' => 'Vắng đột xuất']]];
    $this->postJson($this->hoursUrl.'/impact-preview', $payload)->assertOk()
        ->assertJsonPath('data.affected.0.id', $appointment->id)
        ->assertJsonPath('data.affected.0.candidates.0.id', $this->technicians[1]->id);
    $this->assertDatabaseCount('technician_schedule_exceptions', 0);
    $this->putJson($this->hoursUrl, $payload)->assertUnprocessable();
    $this->putJson($this->hoursUrl, [...$payload, 'confirm_conflicts' => true])->assertOk();
    $incident = DB::table('appointment_equipment_incidents')->sole();
    expect($incident->kind)->toBe('technician')->and($incident->resolved_at)->toBeNull();
    $this->getJson('/api/v1/admin/appointments/attention-count')->assertOk()
        ->assertJsonPath('data.pending', 1)->assertJsonPath('data.unresolved', 1)->assertJsonPath('data.attention', 1);
    $this->putJson($this->hoursUrl, [...$payload, 'confirm_conflicts' => true])->assertOk();
    $this->assertDatabaseCount('appointment_equipment_incidents', 1);
    $this->assertDatabaseCount('notifications', 1);
    $resolve = '/api/v1/admin/appointments/'.$appointment->id.'/incidents/'.$incident->id.'/resolve';
    $this->postJson('/api/v1/admin/orders/'.$appointment->id.'/incidents/'.$incident->id.'/resolve',
        ['resolution_notes' => 'Không thuộc namespace này'])->assertNotFound();
    $this->postJson($resolve, ['resolution_notes' => 'Chưa đủ điều kiện'])->assertUnprocessable();
    $this->postJson('/api/v1/admin/appointments/'.$appointment->id.'/assign-technician',
        ['technician_id' => $this->technicians[1]->id])->assertOk();
    $this->postJson($resolve, ['resolution_notes' => 'Đã phân công người thay thế và liên hệ khách.'])->assertOk();
    expect($appointment->fresh()->technician_id)->toBe($this->technicians[1]->id);
    $next = app(AppointmentService::class)->create(User::factory()->create(['role' => UserRole::Customer]),
        [...$this->payload, 'start_time' => '10:00']);
    expect($next->technician_id)->toBe($this->technicians[1]->id);
});

test('emergency confirmation cannot bypass a weekly conflict or unrelated date and stays branch scoped', function (): void {
    app(AppointmentService::class)->create($this->customer, $this->payload);
    actingAsPortalUser($this, $this->admin);
    $this->putJson($this->hoursUrl, ['intervals' => [], 'confirm_conflicts' => true])->assertUnprocessable();
    $this->putJson($this->hoursUrl, ['exceptions' => [
        ['date' => '2026-12-21', 'mode' => 'override', 'intervals' => [['starts_at' => '14:00', 'ends_at' => '15:00']]],
        ['date' => '2026-12-22', 'mode' => 'unavailable', 'intervals' => [], 'reason' => 'Another day'],
    ], 'confirm_conflicts' => true])->assertUnprocessable();
    $this->assertDatabaseCount('appointment_equipment_incidents', 0);
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager, 'branch_id' => $this->other->id]));
    $this->postJson($this->hoursUrl.'/impact-preview', ['intervals' => []])->assertNotFound();
});
