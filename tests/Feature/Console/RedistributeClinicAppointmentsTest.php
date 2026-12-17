<?php

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentEvent;
use App\Models\Branch;
use App\Models\Service;
use App\Models\User;
use App\Services\Customer\AppointmentService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('development redistribution is dry-run safe guards interacted records and preserves snapshots and identities', function (): void {
    Carbon::setTestNow('2026-12-15 08:00:00');
    CarbonImmutable::setTestNow('2026-12-15 08:00:00');
    try {
        User::factory()->create(['role' => UserRole::SuperAdmin]);
        $branch = Branch::create(['code' => 'BALANCED', 'name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000', 'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
        User::factory()->create(['role' => UserRole::Technician, 'branch_id' => $branch->id]);
        $service = Service::create(['name' => 'Care', 'slug' => 'balanced-care', 'category' => 'clinic', 'price' => 200000, 'duration_minutes' => 30,
            'is_active' => true, 'equipment_review' => ['classification' => 'zero']]);
        $service->branches()->attach($branch->id, ['is_available' => true, 'capacity' => 1]);
        $ids = [];
        for ($i = 2; $i <= 4; $i++) {
            $customer = User::factory()->create(['role' => UserRole::Customer, 'email' => 'clinic-multibranch-v1.customer.'.$branch->id.'.'.$i.'@demo.invalid']);
            $row = app(AppointmentService::class)->create($customer, ['branch_id' => $branch->id, 'service_id' => $service->id,
                'appointment_date' => '2026-12-'.(18 + $i), 'start_time' => '09:00', 'customer_note' => 'clinic-multibranch-v1:'.$branch->id.':'.$i]);
            $ids[] = $row->id;
        }
        AppointmentEvent::create(['appointment_id' => $ids[2], 'action' => 'manual_note_added', 'metadata' => [], 'occurred_at' => now()]);
        $before = Appointment::orderBy('id')->get()->map->getRawOriginal()->all();
        $events = AppointmentEvent::count();
        $this->artisan('clinic:redistribute-appointments')->assertSuccessful();
        expect(Appointment::orderBy('id')->get()->map->getRawOriginal()->all())->toBe($before);
        expect(AppointmentEvent::count())->toBe($events);
        $this->artisan('clinic:redistribute-appointments', ['--apply' => true])->assertSuccessful();
        expect(Appointment::find($ids[0])->starts_at->format('H:i'))->toBe('11:00');
        expect(Appointment::find($ids[1])->starts_at->format('H:i'))->toBe('14:00');
        expect(Appointment::find($ids[2])->getRawOriginal())->toBe($before[2]);
        foreach (array_slice($ids, 0, 2) as $index => $id) {
            $current = Appointment::find($id)->getRawOriginal();
            foreach (['id', 'appointment_number', 'user_id', 'branch_id', 'service_id', 'status', 'service_price', 'duration_minutes', 'equipment_snapshot_captured_at', 'created_at'] as $field) {
                expect($current[$field])->toBe($before[$index][$field]);
            }
        }
        $after = Appointment::orderBy('id')->get()->map->getRawOriginal()->all();
        $events = AppointmentEvent::count();
        $this->artisan('clinic:redistribute-appointments', ['--apply' => true])->assertSuccessful();
        expect(Appointment::orderBy('id')->get()->map->getRawOriginal()->all())->toBe($after);
        expect(AppointmentEvent::count())->toBe($events);
    } finally {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }
});
