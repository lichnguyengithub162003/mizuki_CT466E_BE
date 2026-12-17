<?php

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentType;
use App\Models\EquipmentUnit;
use App\Models\Service;
use App\Models\ServiceEquipmentRequirement;
use App\Models\User;
use App\Services\Admin\ClinicCatalogEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

test('review differentiates named electroporation from injectables and documents zero and unresolved procedures', function (): void {
    $evidence = app(ClinicCatalogEvidence::class);
    $rows = [
        ['Mesoderm Vitamin C', 'Bước 1: Dùng máy Aqua Mesoderm đưa dưỡng chất. Bước 2: Massage.', 'required', 'aqua'],
        ['Điện Di Lạnh Vitamin C', 'Bước 1: Dùng máy Cool-Relax II. Bước 2: Làm sạch.', 'required', 'cold'],
        ['Mesotherapy tiêm', 'Tiêm dưỡng chất thủ công. Không mô tả máy.', 'unresolved', null],
        ['Ủ Trắng Vùng Mông', 'Bước 1: Lau khăn. Bước 2: Thoa hỗn hợp dưỡng. Bước 3: Massage.', 'zero', null],
        ['Ủ Dưỡng Toàn Thân', 'Bước 1: Thoa dưỡng. Bước 2: Dùng máy vòm.', 'unresolved', null],
        ['Chăm sóc chuyên sâu vùng mắt', 'Mỏi mắt khi dùng máy tính. Bước 1: Tẩy trang. Bước 2: Massage với đá nóng và mặt nạ.', 'zero', null],
        ['Combo ASSH', 'Chiếu ánh sáng sinh học đỏ và xanh, chưa rõ thiết bị.', 'unresolved', null],
    ];
    foreach ($rows as [$name, $description, $classification, $equipment]) {
        $result = $evidence->classify(new Service(['name' => $name, 'description' => $description]));
        expect($result['classification'])->toBe($classification)->and($result['equipment'])->toBe($equipment);
    }
});

test('review metadata survives enrichment reruns without duplicating shared demo capacity', function (): void {
    User::factory()->create(['role' => UserRole::SuperAdmin]);
    $branch = Branch::create(['code' => 'AQUA', 'name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000',
        'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    $services = collect([1, 2])->map(function ($n) use ($branch) {
        $row = Service::create(['name' => 'Mesoderm Vitamin '.$n, 'slug' => 'aqua-'.$n, 'category' => 'clinic',
            'price' => 1, 'duration_minutes' => 60, 'description' => 'Bước 1: Đi máy Aqua Mesoderm. Bước 2: Massage.']);
        $row->branches()->attach($branch->id, ['capacity' => 2, 'is_available' => true]);

        return $row;
    });
    $manual = Service::create(['name' => 'Ủ Trắng Vùng Mông', 'slug' => 'manual-mask', 'category' => 'clinic',
        'price' => 1, 'duration_minutes' => 30, 'description' => 'Bước 1: Thoa hỗn hợp. Bước 2: Massage và lau sạch.']);
    foreach ([1, 2] as $_) {
        $this->artisan('clinic:enrich-resources', ['--apply' => true])->assertSuccessful();
    }
    expect(EquipmentType::count())->toBe(1)->and(EquipmentUnit::count())->toBe(1)
        ->and(ServiceEquipmentRequirement::count())->toBe(2);
    foreach ($services as $service) {
        expect($service->fresh()->equipment_review['classification'])->toBe('required')
            ->and($service->fresh()->equipment_review['content_sha256'])->toHaveLength(64);
    }
    expect($manual->fresh()->equipment_review['classification'])->toBe('zero')->and($manual->equipmentRequirements()->count())->toBe(0);
});

test('equipment enrichment is dry run by default additive and idempotent', function (): void {
    User::factory()->create(['role' => UserRole::SuperAdmin]);
    $branch = Branch::create(['code' => 'ENRICH', 'name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000',
        'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    $service = Service::create(['name' => 'Điều trị bằng IPL', 'slug' => 'ipl', 'category' => 'clinic',
        'price' => 1, 'duration_minutes' => 60, 'description' => 'IPL']);
    $service->branches()->attach($branch->id, ['capacity' => 2, 'is_available' => true]);
    $this->artisan('clinic:enrich-resources')->assertSuccessful();
    expect(EquipmentType::count())->toBe(0);
    $this->artisan('clinic:enrich-resources', ['--apply' => true])->assertSuccessful();
    expect(EquipmentType::count())->toBe(1)->and(EquipmentUnit::count())->toBe(1)
        ->and($service->equipmentRequirements()->first()->quantity)->toBe(1);
    $unit = EquipmentUnit::sole();
    expect($unit->name)->toBe($unit->equipmentType->name)->and($unit->serial_number)->toBeNull()
        ->and($unit->acquired_on)->toBeNull()->and($unit->notes)->toContain('chưa xác minh');
    $code = $unit->asset_code;
    $this->artisan('clinic:enrich-resources', ['--apply' => true])->assertSuccessful();
    expect(EquipmentType::count())->toBe(1)->and(EquipmentUnit::count())->toBe(1)
        ->and(EquipmentUnit::sole()->asset_code)->toBe($code)->and($service->equipmentRequirements()->count())->toBe(1);
});

test('invalid report destination is rejected before enrichment writes', function (): void {
    User::factory()->create(['role' => UserRole::SuperAdmin]);
    Service::create(['name' => 'Điều trị bằng IPL', 'slug' => 'ipl-report-guard', 'category' => 'clinic',
        'price' => 1, 'duration_minutes' => 60, 'description' => 'IPL']);
    $missing = storage_path('clinic-report-missing-'.uniqid().'/report.json');
    $this->artisan('clinic:enrich-resources', ['--apply' => true, '--report' => $missing])->assertFailed();
    expect(EquipmentType::count())->toBe(0);
    expect(Service::where('slug', 'ipl-report-guard')->firstOrFail()->equipment_review)->toBeNull();
});

test('enrichment preserves manually owned empty requirements and does not infer equipment from cross selling', function (): void {
    User::factory()->create(['role' => UserRole::SuperAdmin]);
    $service = Service::create(['name' => 'IPL', 'slug' => 'manual', 'category' => 'clinic', 'price' => 1,
        'duration_minutes' => 60, 'admin_managed_at' => now()]);
    Service::create(['name' => 'Peel da', 'slug' => 'peel', 'category' => 'clinic', 'price' => 1,
        'duration_minutes' => 60, 'description' => 'Có thể tham khảo thêm IPL, Laser Pico, RF.']);
    $this->artisan('clinic:enrich-resources', ['--apply' => true])->assertSuccessful();
    expect(EquipmentType::count())->toBe(0)->and($service->equipmentRequirements()->count())->toBe(0);
});

test('legacy reconciliation preserves exact capacity unknown asset fields and is idempotent', function (): void {
    User::factory()->create(['role' => UserRole::SuperAdmin]);
    $branch = Branch::create(['code' => 'LEGACY', 'name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000',
        'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    $type = EquipmentType::create(['name' => 'Legacy IPL', 'code' => 'IPL-L', 'is_active' => true]);
    $capacity = BranchEquipmentCapacity::create(['branch_id' => $branch->id, 'equipment_type_id' => $type->id, 'quantity' => 2]);
    $args = ['branch' => $branch->id, 'equipment' => $type->id];
    $this->artisan('clinic:reconcile-equipment', $args)->assertSuccessful();
    expect(EquipmentUnit::count())->toBe(0)->and($capacity->fresh()->quantity)->toBe(2);
    $this->artisan('clinic:reconcile-equipment', [...$args, '--apply' => true])->assertSuccessful();
    expect(EquipmentUnit::count())->toBe(2)->and($capacity->fresh()->quantity)->toBe(0);
    foreach (EquipmentUnit::all() as $unit) {
        expect($unit->serial_number)->toBeNull()->and($unit->name)->toStartWith('[ĐỐI SOÁT]')->and($unit->status)->toBe('active');
    }
    $this->artisan('clinic:reconcile-equipment', [...$args, '--apply' => true])->assertSuccessful();
    expect(EquipmentUnit::count())->toBe(2);
});

test('managed pool backfill preserves legacy quantities and marks only pools with physical assets', function (): void {
    $branch = Branch::create(['code' => 'BACKFILL', 'name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000',
        'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    $types = collect(range(1, 3))->map(fn ($n) => EquipmentType::create(['name' => 'Type '.$n, 'code' => 'BF-'.$n, 'is_active' => true]));
    $mixed = BranchEquipmentCapacity::create(['branch_id' => $branch->id, 'equipment_type_id' => $types[0]->id, 'quantity' => 2]);
    $legacy = BranchEquipmentCapacity::create(['branch_id' => $branch->id, 'equipment_type_id' => $types[1]->id, 'quantity' => 3]);
    foreach ([0, 2] as $index) {
        $unit = new EquipmentUnit(['name' => 'Unverified legacy fixture']);
        $unit->forceFill(['branch_id' => $branch->id, 'equipment_type_id' => $types[$index]->id, 'asset_code' => 'BF-A'.$index, 'status' => 'active'])->save();
    }
    Schema::table('branch_equipment_capacities', fn ($table) => $table->dropColumn('managed_at'));
    (require database_path('migrations/2026_12_15_000006_preserve_managed_equipment_pools.php'))->up();
    expect($mixed->fresh()->quantity)->toBe(2)->and($mixed->fresh()->managed_at)->not->toBeNull();
    expect($legacy->fresh()->quantity)->toBe(3)->and($legacy->fresh()->managed_at)->toBeNull();
    $projected = BranchEquipmentCapacity::where('equipment_type_id', $types[2]->id)->sole();
    expect($projected->quantity)->toBe(0)->and($projected->managed_at)->not->toBeNull();
    expect(EquipmentUnit::count())->toBe(2);
});

test('enrichment does not change equipment assumptions for an existing future commitment', function (): void {
    User::factory()->create(['role' => UserRole::SuperAdmin]);
    $branch = Branch::create(['code' => 'FUTURE', 'name' => 'Clinic', 'branch_type' => 'clinic', 'phone' => '0900000000',
        'address' => 'CT', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    $service = Service::create(['name' => 'IPL', 'slug' => 'future-ipl', 'category' => 'clinic', 'price' => 1, 'duration_minutes' => 60]);
    $service->branches()->attach($branch->id, ['capacity' => 2, 'is_available' => true]);
    $appointment = Appointment::create(['appointment_number' => 'ENRICH-FUTURE', 'branch_id' => $branch->id,
        'service_id' => $service->id, 'status' => 'confirmed', 'service_name' => 'IPL', 'service_price' => 1, 'duration_minutes' => 60,
        'starts_at' => now()->addDays(7), 'ends_at' => now()->addDays(7)->addHour()]);
    $before = $appointment->fresh()->getAttributes();
    $this->artisan('clinic:enrich-resources', ['--apply' => true])->assertSuccessful();
    expect($service->equipmentRequirements()->count())->toBe(0)->and(EquipmentUnit::count())->toBe(0)
        ->and($appointment->fresh()->getAttributes())->toBe($before)->and($appointment->equipmentRequirements()->count())->toBe(0);
});
