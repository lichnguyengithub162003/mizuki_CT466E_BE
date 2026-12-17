<?php

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentEvent;
use App\Models\Branch;
use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentType;
use App\Models\Service;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/PortalStaffSession.php';
uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-14 08:00:00');
    CarbonImmutable::setTestNow('2026-12-14 08:00:00');
    $fields = ['name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000', 'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true];
    $this->branch = Branch::create(['code' => 'OPS-A', ...$fields]);
    $this->other = Branch::create(['code' => 'OPS-B', ...$fields]);
    $this->admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $this->manager = User::factory()->create(['role' => UserRole::BranchManager, 'branch_id' => $this->branch->id]);
    $this->techs = User::factory()->count(2)->create(['role' => UserRole::Technician, 'branch_id' => $this->branch->id]);
    $this->customer = User::factory()->create(['role' => UserRole::Customer]);
    $this->service = Service::create(['name' => 'Care', 'slug' => 'operations-care', 'category' => 'clinic', 'price' => 100000, 'duration_minutes' => 60, 'is_active' => true]);
    $this->service->branches()->attach($this->branch->id, ['is_available' => true, 'capacity' => 2]);
    actingAsPortalUser($this, $this->admin);
});
afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

function operationsAppointment(object $test, array $extra = []): Appointment
{
    return Appointment::create(array_replace(['appointment_number' => 'OPS-'.Str::random(12),
        'branch_id' => $test->branch->id, 'service_id' => $test->service->id, 'status' => 'pending', 'service_name' => 'Care',
        'service_price' => 100000, 'duration_minutes' => 60, 'starts_at' => '2026-12-21 09:00:00', 'ends_at' => '2026-12-21 10:00:00'], $extra));
}

test('calendar overlaps boundaries and list shares service search date filters and sorting', function (): void {
    $overlap = operationsAppointment($this, ['starts_at' => '2026-12-20 23:30:00', 'ends_at' => '2026-12-21 00:30:00', 'appointment_number' => 'OPS-BOUNDARY']);
    operationsAppointment($this, ['starts_at' => '2026-12-20 23:00:00', 'ends_at' => '2026-12-21 00:00:00']);
    operationsAppointment($this, ['starts_at' => '2026-12-22 00:00:00', 'ends_at' => '2026-12-22 01:00:00']);
    $query = '?date_from=2026-12-21&date_to=2026-12-21&service_id='.$this->service->id.'&search=BOUNDARY';
    foreach (['/api/v1/admin/appointments/calendar', '/api/v1/admin/appointments'] as $url) {
        $this->getJson($url.$query)->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $overlap->id);
    }
    $this->getJson('/api/v1/admin/appointments/calendar')->assertUnprocessable();
    $this->getJson('/api/v1/admin/appointments/calendar?date_from=2026-01-01&date_to=2026-12-31')->assertUnprocessable();
    $this->getJson('/api/v1/admin/appointments?sort_by=invalid')->assertUnprocessable();
});

test('creation-time sorting is applied before pagination with stable ID ties', function (): void {
    $old = operationsAppointment($this, ['created_at' => '2026-12-01 08:00:00', 'starts_at' => '2026-12-25 09:00:00', 'ends_at' => '2026-12-25 10:00:00']);
    $new = operationsAppointment($this, ['created_at' => '2026-12-02 08:00:00']);
    $tie = operationsAppointment($this, ['created_at' => '2026-12-02 08:00:00']);
    $this->getJson('/api/v1/admin/appointments?sort_by=created_at&sort_direction=desc&per_page=1')->assertOk()->assertJsonPath('data.0.id', $tie->id);
    $this->getJson('/api/v1/admin/appointments?sort_by=created_at&sort_direction=desc&per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $new->id);
    $this->getJson('/api/v1/admin/appointments?sort_by=created_at&sort_direction=asc&per_page=1')->assertOk()->assertJsonPath('data.0.id', $old->id);
});

test('admin registered bookings are visible only to their customer and lifecycle is shared', function (): void {
    $payload = ['branch_id' => $this->branch->id, 'service_id' => $this->service->id,
        'appointment_date' => '2026-12-21', 'start_time' => '09:00', 'customer_id' => $this->customer->id];
    $id = $this->postJson('/api/v1/admin/appointments/walk-in', $payload)->assertCreated()->json('data.id');
    expect(Appointment::findOrFail($id)->user_id)->toBe($this->customer->id);
    actingAsPortalUser($this, $this->customer);
    $this->getJson('/api/v1/customer/appointments')->assertOk()->assertJsonPath('data.0.id', $id);
    $this->getJson('/api/v1/customer/appointments/'.$id)->assertOk()->assertJsonPath('data.status', 'confirmed');
    $other = User::factory()->create(['role' => UserRole::Customer]);
    actingAsPortalUser($this, $other);
    $this->getJson('/api/v1/customer/appointments/'.$id)->assertNotFound();
});

test('customer and admin bookings share capacity and guest phone never binds an unrelated account', function (): void {
    $this->service->branches()->updateExistingPivot($this->branch->id, ['capacity' => 1]);
    $payload = ['branch_id' => $this->branch->id, 'service_id' => $this->service->id,
        'appointment_date' => '2026-12-21', 'start_time' => '09:00'];
    actingAsPortalUser($this, $this->customer);
    $id = $this->postJson('/api/v1/customer/appointments', $payload)->assertCreated()->json('data.id');
    actingAsPortalUser($this, $this->admin);
    $this->getJson('/api/v1/admin/appointments?attention=required')->assertOk()->assertJsonPath('data.0.id', $id);
    $this->postJson('/api/v1/admin/appointments/'.$id.'/confirm')->assertOk();
    actingAsPortalUser($this, $this->customer);
    $this->getJson('/api/v1/customer/appointments/'.$id)->assertOk()->assertJsonPath('data.status', 'confirmed');
    actingAsPortalUser($this, $this->admin);
    $this->postJson('/api/v1/admin/appointments/walk-in', [...$payload, 'customer_name' => 'QA Guest'])->assertUnprocessable();
    $this->customer->update(['phone' => '0901234567']);
    $guestId = $this->postJson('/api/v1/admin/appointments/walk-in', [...$payload, 'start_time' => '11:00', 'customer_name' => 'QA Guest', 'customer_phone' => '0901234567'])->assertCreated()->json('data.id');
    expect(Appointment::findOrFail($guestId)->user_id)->toBeNull();
    actingAsPortalUser($this, $this->customer);
    $this->postJson('/api/v1/customer/appointments/'.$id.'/cancel')->assertOk();
    actingAsPortalUser($this, $this->admin);
    $this->postJson('/api/v1/admin/appointments/walk-in', [...$payload, 'customer_name' => 'QA Replacement'])->assertCreated();
});

test('calendar never truncates a busy day and uses stable paginated ordering', function (): void {
    for ($i = 0; $i < 105; $i++) {
        operationsAppointment($this);
    }
    $url = '/api/v1/admin/appointments/calendar?date_from=2026-12-21&date_to=2026-12-21&per_page=100';
    $first = $this->getJson($url)->assertOk()->assertJsonCount(100, 'data')->assertJsonPath('meta.pagination.total', 105);
    $second = $this->getJson($url.'&page=2')->assertOk()->assertJsonCount(5, 'data');
    expect($second->json('data.0.id'))->toBeGreaterThan($first->json('data.99.id'));
});

test('calendar pending counts available technicians and audit enforce branch isolation', function (): void {
    $own = operationsAppointment($this);
    $foreign = operationsAppointment($this, ['branch_id' => $this->other->id]);
    actingAsPortalUser($this, $this->manager);
    $this->getJson('/api/v1/admin/appointments/pending-count')->assertOk()->assertJsonPath('data.pending', 1);
    $this->getJson('/api/v1/admin/appointments/calendar?date_from=2026-12-21&date_to=2026-12-21&branch_id='.$this->other->id)
        ->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $own->id);
    foreach (['events', 'available-technicians'] as $suffix) {
        $this->getJson('/api/v1/admin/appointments/'.$foreign->id.'/'.$suffix)->assertNotFound();
    }
    $this->getJson('/api/v1/admin/appointments/'.$own->id.'/available-technicians')->assertOk()->assertJsonCount(2, 'data');
    operationsAppointment($this, ['technician_id' => $this->techs[0]->id]);
    $this->getJson('/api/v1/admin/appointments/'.$own->id.'/available-technicians')->assertOk()->assertJsonCount(1, 'data');
    actingAsPortalUser($this, $this->customer);
    $this->getJson('/api/v1/admin/appointments/pending-count')->assertForbidden();
});

test('audit captures actors and valid actions atomically without customer or notes payloads', function (): void {
    actingAsPortalUser($this, $this->customer);
    $id = $this->postJson('/api/v1/customer/appointments', ['branch_id' => $this->branch->id, 'service_id' => $this->service->id,
        'appointment_date' => '2026-12-21', 'start_time' => '09:00', 'customer_note' => 'Sensitive note'])->assertCreated()->json('data.id');
    actingAsPortalUser($this, $this->admin);
    $url = '/api/v1/admin/appointments/'.$id;
    $this->postJson($url.'/confirm')->assertOk();
    $this->postJson($url.'/assign-technician', ['technician_id' => $this->techs[1]->id])->assertOk();
    $this->postJson($url.'/start')->assertOk();
    $this->postJson($url.'/complete')->assertOk()->assertJsonPath('data.allowed_actions', []);
    $events = $this->getJson($url.'/events')->assertOk()->assertJsonPath('meta.pagination.total', 6)->json('data');
    expect(array_column($events, 'action'))->toBe(['completed', 'started', 'technician_reassigned', 'confirmed', 'technician_assigned', 'created'])
        ->and($events[0]['actor']['id'])->toBe($this->admin->id)
        ->and($events[5]['actor']['id'])->toBe($this->customer->id)
        ->and(json_encode($events))->not->toContain('Sensitive note');
    $this->postJson($url.'/confirm')->assertUnprocessable();
    expect(AppointmentEvent::where('appointment_id', $id)->count())->toBe(6);
});

test('audit failure rolls back booking rather than recording a partial history', function (): void {
    $event = 'eloquent.creating: '.AppointmentEvent::class;
    Event::listen($event, fn () => throw new RuntimeException('Audit unavailable'));
    try {
        $this->postJson('/api/v1/admin/appointments/walk-in', ['branch_id' => $this->branch->id, 'service_id' => $this->service->id,
            'appointment_date' => '2026-12-21', 'start_time' => '09:00', 'customer_name' => 'Walk-in'])->assertInternalServerError();
    } finally {
        Event::forget($event);
    }
    expect(Appointment::count())->toBe(0)->and(AppointmentEvent::count())->toBe(0);
});

test('walk-in creation returns the captured equipment rather than a cached empty relation', function (): void {
    $type = EquipmentType::create(['name' => 'LED', 'code' => 'OPS-LED', 'is_active' => true]);
    BranchEquipmentCapacity::create(['branch_id' => $this->branch->id, 'equipment_type_id' => $type->id, 'quantity' => 1]);
    $this->service->equipmentRequirements()->create(['equipment_type_id' => $type->id, 'quantity' => 1]);
    $response = $this->postJson('/api/v1/admin/appointments/walk-in', ['branch_id' => $this->branch->id,
        'service_id' => $this->service->id, 'appointment_date' => '2026-12-21', 'start_time' => '09:00', 'customer_name' => 'Walk-in'])
        ->assertCreated()->assertJsonPath('data.equipment_snapshot_captured', true)
        ->assertJsonCount(1, 'data.equipment_requirements')->assertJsonPath('data.equipment_requirements.0.code', 'OPS-LED');
    $this->getJson('/api/v1/admin/appointments/'.$response->json('data.id'))->assertOk()
        ->assertJsonPath('data.equipment_requirements.0.equipment_type_id', $type->id);
});

test('appointment search covers code customer phone and historical service name across all pages', function (): void {
    $row = operationsAppointment($this, ['appointment_number' => 'SEARCH-CODE-2026', 'customer_name' => 'Nguyễn Ngọc Anh',
        'customer_phone' => '090-123-4567', 'service_name' => 'Điện di dưỡng da', 'status' => 'completed']);
    operationsAppointment($this, ['appointment_number' => 'SEARCH-OTHER', 'status' => 'completed']);
    foreach (['SEARCH-CODE', 'Nguyễn Ngọc Anh', '090 1234567', 'Điện di dưỡng da'] as $keyword) {
        $this->getJson('/api/v1/admin/appointments?per_page=1&search='.urlencode($keyword))->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $row->id);
    }
});

test('attention derives from active assignment and clears only on authoritative resolution', function (): void {
    $row = operationsAppointment($this);
    foreach (['completed', 'cancelled'] as $status) {
        operationsAppointment($this, ['status' => $status]);
    }
    $this->getJson('/api/v1/admin/appointments?attention=required')->assertOk()->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.needs_technician_assignment', true);
    $this->getJson('/api/v1/admin/appointments/'.$row->id)->assertOk()->assertJsonPath('data.requires_attention', true);
    $this->getJson('/api/v1/admin/appointments?status=completed')->assertOk()->assertJsonPath('data.0.requires_attention', false);
    $this->postJson('/api/v1/admin/appointments/'.$row->id.'/assign-technician', ['technician_id' => $this->techs[0]->id])->assertOk();
    $this->getJson('/api/v1/admin/appointments?attention=required')->assertOk()->assertJsonPath('meta.pagination.total', 1);
    $this->getJson('/api/v1/admin/appointments/'.$row->id)->assertOk()->assertJsonPath('data.requires_attention', true)
        ->assertJsonPath('data.attention_reasons.0', 'pending_confirmation');
    $this->postJson('/api/v1/admin/appointments/'.$row->id.'/confirm')->assertOk();
    $this->getJson('/api/v1/admin/appointments?attention=required')->assertOk()->assertJsonPath('meta.pagination.total', 0);
    $this->getJson('/api/v1/admin/appointments/'.$row->id)->assertOk()->assertJsonPath('data.requires_attention', false);
    $this->techs[0]->technicianScheduleExceptions()->create(['date' => '2026-12-21', 'mode' => 'unavailable', 'intervals' => [], 'reason' => 'Test absence']);
    $this->getJson('/api/v1/admin/appointments/'.$row->id)->assertOk()->assertJsonPath('data.requires_attention', true)
        ->assertJsonPath('data.attention_reasons.0', 'invalid_assignment');
    $this->getJson('/api/v1/admin/appointments?attention=unassigned')->assertOk()->assertJsonPath('meta.pagination.total', 1);
    $this->getJson('/api/v1/admin/appointments/pending-count')->assertOk()->assertJsonPath('data.pending', 0);
});

test('attention counts are deduplicated within authorized filters and technician search uses the full result set', function (): void {
    $this->techs[0]->update(['name' => 'Nguyễn Kỹ Thuật']);
    $own = operationsAppointment($this, ['technician_id' => $this->techs[0]->id]);
    operationsAppointment($this, ['branch_id' => $this->other->id]);
    $this->getJson('/api/v1/admin/appointments?search='.urlencode('Nguyễn Kỹ Thuật').'&per_page=1')
        ->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $own->id);
    $this->getJson('/api/v1/admin/appointments/attention-count?branch_id='.$this->branch->id)
        ->assertOk()->assertJsonPath('data.pending', 1)->assertJsonPath('data.attention', 1)
        ->assertJsonPath('data.unassigned', 0);
    $this->getJson('/api/v1/admin/appointments?branch_id='.$this->branch->id.'&attention=required&sort_by=attention')
        ->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $own->id);
});

test('scheduled sorting is stable and service media preserves historical snapshots', function (): void {
    $this->service->update(['image_url' => 'https://example.test/service.png', 'price' => 999999]);
    $a = operationsAppointment($this, ['status' => 'completed']);
    $b = operationsAppointment($this, ['status' => 'completed']);
    $this->getJson('/api/v1/admin/appointments?sort_by=starts_at&sort_direction=desc&per_page=1')->assertOk()->assertJsonPath('data.0.id', $b->id);
    $this->getJson('/api/v1/admin/appointments?sort_by=starts_at&sort_direction=asc&per_page=1')->assertOk()->assertJsonPath('data.0.id', $a->id);
    $this->getJson('/api/v1/admin/appointments/'.$a->id)->assertOk()->assertJsonPath('data.service.price', 100000)
        ->assertJsonPath('data.service.image_url', 'https://example.test/service.png');
});
