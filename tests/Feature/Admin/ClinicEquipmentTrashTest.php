<?php

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\EquipmentType;
use App\Models\EquipmentUnit;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/../../Support/PortalStaffSession.php';
uses(RefreshDatabase::class);
beforeEach(function () {
    $this->branch = Branch::create(['code' => 'TRASH-EQ', 'name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000', 'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    $this->admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $this->type = EquipmentType::create(['name' => 'Archived device', 'code' => 'TR-01', 'is_active' => false]);
    actingAsPortalUser($this, $this->admin);
});
test('archive and restore are soft deletion and preserve identity and inactive status', function () {
    $url = '/api/v1/admin/equipment-types/'.$this->type->id;
    $this->deleteJson($url)->assertOk();
    expect(EquipmentType::find($this->type->id))->toBeNull();
    expect(EquipmentType::withTrashed()->findOrFail($this->type->id)->trashed())->toBeTrue();
    $this->getJson('/api/v1/admin/equipment-types')->assertOk()->assertJsonPath('meta.pagination.total', 0);
    $this->getJson('/api/v1/admin/equipment-types/trash?search=TR-01')->assertOk()->assertJsonPath('data.0.code', 'TR-01');
    $this->postJson($url.'/restore')->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.code', 'TR-01');
    $this->postJson($url.'/restore')->assertNotFound();
});
test('archive blocks service dependencies without clearing mappings', function () {
    $service = Service::create(['name' => 'Care', 'slug' => 'trash-care', 'category' => 'clinic', 'price' => 1, 'duration_minutes' => 60]);
    $service->equipmentRequirements()->create(['equipment_type_id' => $this->type->id, 'quantity' => 1]);
    $this->deleteJson('/api/v1/admin/equipment-types/'.$this->type->id)->assertConflict()->assertJsonPath('data.dependencies.service_requirements', 1);
    expect($service->equipmentRequirements()->count())->toBe(1)->and($this->type->fresh()->trashed())->toBeFalse();
});
test('retirement is distinct from archive and protects machine history', function () {
    $unit = new EquipmentUnit(['name' => 'Retired machine']);
    $unit->forceFill(['asset_code' => 'TR-A1', 'branch_id' => $this->branch->id, 'equipment_type_id' => $this->type->id, 'status' => 'retired'])->save();
    $unit->events()->create(['kind' => 'status_changed', 'new_status' => 'retired', 'reason' => 'Historical']);
    $this->deleteJson('/api/v1/admin/equipment-types/'.$this->type->id)->assertConflict()->assertJsonPath('data.dependencies.machines', 1);
    $this->getJson('/api/v1/admin/equipment-types/trash')->assertJsonPath('meta.pagination.total', 0);
    expect($unit->fresh()->status)->toBe('retired')->and($unit->events()->count())->toBe(1);
});
test('snapshot references prevent archive even without current service mapping', function () {
    $service = Service::create(['name' => 'Care', 'slug' => 'snapshot-care', 'category' => 'clinic', 'price' => 1, 'duration_minutes' => 60]);
    $appointment = Appointment::create(['appointment_number' => 'TR-SNAPSHOT', 'branch_id' => $this->branch->id, 'service_id' => $service->id, 'status' => 'completed', 'service_name' => 'Care', 'service_price' => 1, 'duration_minutes' => 60, 'starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHour()]);
    $appointment->equipmentRequirements()->create(['equipment_type_id' => $this->type->id, 'quantity' => 1]);
    $this->deleteJson('/api/v1/admin/equipment-types/'.$this->type->id)->assertConflict()->assertJsonPath('data.dependencies.appointment_snapshots', 1);
});
test('manager cannot archive restore or read trash', function () {
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager, 'branch_id' => $this->branch->id]));
    $this->getJson('/api/v1/admin/equipment-types/trash')->assertForbidden();
    $this->deleteJson('/api/v1/admin/equipment-types/'.$this->type->id)->assertForbidden();
    $this->postJson('/api/v1/admin/equipment-types/'.$this->type->id.'/restore')->assertForbidden();
});
test('operational filters and sorting do not label an active empty definition as ready', function () {
    $this->type->update(['is_active' => true]);
    $this->getJson('/api/v1/admin/equipment-types?operational_status=ready')->assertOk()->assertJsonPath('meta.pagination.total', 0);
    $this->getJson('/api/v1/admin/equipment-types?operational_status=unavailable&sort=code&direction=desc')->assertOk()->assertJsonPath('data.0.code', 'TR-01');
    $this->getJson('/api/v1/admin/equipment-types?sort=invalid')->assertUnprocessable();
});
