<?php

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentEvent;
use App\Models\Branch;
use App\Models\Service;
use App\Models\StaffAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    User::factory()->create(['role' => UserRole::SuperAdmin]);
    $this->branch = Branch::create(['code' => 'MZ-NK-01', 'name' => 'Mizuki Ninh Kiều', 'branch_type' => 'hybrid', 'phone' => '0900000000',
        'address' => 'Existing address', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    $this->service = Service::create(['name' => 'DEMO reviewed manual care', 'slug' => 'demo-review', 'category' => 'clinic',
        'price' => 300000, 'duration_minutes' => 30, 'is_active' => true, 'equipment_review' => ['classification' => 'zero']]);
    $this->partial = Service::create(['name' => 'Unresolved protocol', 'slug' => 'unresolved', 'category' => 'clinic',
        'price' => 450000, 'duration_minutes' => 60, 'is_active' => true, 'equipment_review' => ['classification' => 'required', 'completeness' => 'partial']]);
    $this->partial->branches()->attach($this->branch->id, ['is_available' => true, 'capacity' => 3]);
});

test('multi branch enrichment dry run does not write or invent branches', function (): void {
    $this->artisan('clinic:enrich-branches')->assertSuccessful();
    expect(Branch::count())->toBe(1)->and(User::count())->toBe(1)->and(Appointment::count())->toBe(0);
    expect($this->branch->services()->count())->toBe(1);
});

test('multi branch enrichment uses domain bookings and is idempotent without replacing manual configuration', function (): void {
    $before = $this->partial->fresh()->toArray();
    $this->artisan('clinic:enrich-branches', ['--apply' => true])->assertSuccessful();
    expect(Appointment::count())->toBe(33)
        ->and(Appointment::where('service_id', $this->partial->id)->count())->toBe(0)
        ->and(Appointment::whereNull('technician_id')->count())->toBe(0)
        ->and(Appointment::whereNull('equipment_snapshot_captured_at')->count())->toBe(0);
    expect(Appointment::where('status', 'completed')->count())->toBe(3);
    $staff = User::where('role', 'technician')->get();
    expect($staff)->toHaveCount(6);
    foreach ($staff as $person) {
        expect($person->staff_code)->not->toBeNull();
        expect($person->currentAssignment()->exists())->toBeTrue();
        expect($person->technicianWorkingHours()->count())->toBe(7);
    }
    $counts = ['users' => User::count(), 'appointments' => Appointment::count(),
        'events' => AppointmentEvent::count(), 'assignments' => StaffAssignment::count()];
    $this->artisan('clinic:enrich-branches', ['--apply' => true])->assertSuccessful();
    expect(['users' => User::count(), 'appointments' => Appointment::count(),
        'events' => AppointmentEvent::count(), 'assignments' => StaffAssignment::count()])->toBe($counts);
    expect($this->partial->fresh()->toArray())->toBe($before);
    expect((int) $this->partial->branches()->first()->pivot->capacity)->toBe(3);
    foreach (Appointment::get() as $appointment) {
        expect($appointment->starts_at->greaterThan($appointment->created_at))->toBeTrue();
        expect(AppointmentEvent::where('appointment_id', $appointment->id)->count())->toBeGreaterThanOrEqual(2);
    }
});

test('retail only existing branches remain untouched', function (): void {
    $this->branch->update(['branch_type' => 'store']);
    $this->artisan('clinic:enrich-branches', ['--apply' => true])->assertSuccessful();
    expect(User::count())->toBe(1)->and(Appointment::count())->toBe(0)->and($this->branch->services()->count())->toBe(1);
});
