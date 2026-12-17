<?php

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\EquipmentType;
use App\Models\EquipmentUnit;
use App\Models\User;
use App\Services\Admin\ClinicDevelopmentIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('normalization persists natural names only for marked generated records and remains idempotent', function (): void {
    $customer = User::factory()->create(['name' => 'DEMO Khách Clinic 1-1', 'email' => 'clinic-multibranch-v1.customer.1.1@demo.invalid', 'role' => UserRole::Customer]);
    $manual = User::factory()->create(['name' => 'DEMO Khách do người dùng đặt', 'role' => UserRole::Customer]);
    $tech = User::factory()->create(['name' => 'DEMO Kỹ thuật viên cơ sở 1', 'email' => 'clinic-multibranch-v1.technician.1.1@demo.invalid', 'role' => UserRole::Technician]);
    $branch = Branch::create(['code' => 'NORM-B', 'name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000', 'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    $type = EquipmentType::create(['name' => 'Máy điện di', 'code' => 'NORM', 'is_active' => true]);
    $unit = new EquipmentUnit(['name' => '[DEMO] Máy điện di', 'notes' => 'clinic-resources-v2-enrichment:2026-12']);
    $unit->forceFill(['branch_id' => $branch->id, 'equipment_type_id' => $type->id, 'asset_code' => 'NORM-A00001', 'status' => 'active'])->save();
    $this->artisan('clinic:normalize-presentation')->assertSuccessful();
    expect($customer->fresh()->name)->toBe($customer->name);
    $this->artisan('clinic:normalize-presentation', ['--apply' => true])->assertSuccessful();
    expect($customer->fresh()->name)->toBe(ClinicDevelopmentIdentity::name($customer->email));
    expect($tech->fresh()->name)->toBe(ClinicDevelopmentIdentity::name($tech->email));
    expect($manual->fresh()->name)->toBe($manual->name);
    expect($unit->fresh()->name)->toBe($type->name)->and($unit->fresh()->asset_code)->toBe('NORM-A00001');
    $customer->update(['name' => 'Nguyễn Hoài An']);
    $this->artisan('clinic:normalize-presentation', ['--apply' => true])->assertSuccessful();
    expect($customer->fresh()->name)->toBe('Nguyễn Hoài An');
    expect(User::count())->toBe(3)->and(EquipmentUnit::count())->toBe(1);
});

test('generated identity recognition rejects unrelated addresses and has stable natural output', function (): void {
    expect(ClinicDevelopmentIdentity::generatedEmail('clinic-multibranch-v1.history.customer.1.3@demo.invalid'))->toBeTrue();
    expect(ClinicDevelopmentIdentity::generatedEmail('clinic-multibranch-v1.history.technician.2@demo.invalid'))->toBeTrue();
    expect(ClinicDevelopmentIdentity::generatedEmail('clinic-multibranch-v1.customer.1.1@example.com'))->toBeFalse();
    expect(ClinicDevelopmentIdentity::name('same'))->toBe(ClinicDevelopmentIdentity::name('same'));
    expect(ClinicDevelopmentIdentity::name('same'))->not->toContain('DEMO');
});
