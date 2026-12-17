<?php

namespace App\Services\Admin;

use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentUnit;
use App\Models\User;
use App\Services\ClinicBookingCapacityService;
use Illuminate\Support\Collection;

/** Batched operational snapshot, never a promise that a particular slot is free. */
class ClinicServiceReadiness
{
    public function attach(Collection $services): void
    {
        $branches = $services->flatMap->branches->pluck('id')->unique();
        $types = $services->flatMap->equipmentRequirements->pluck('equipment_type_id')->unique();
        $staff = User::query()->whereIn('branch_id', $branches)->where('role', 'technician')
            ->where('employment_status', 'working')
            ->where(fn ($staff) => $staff->whereNull('technician_schedule_configured_at')->orWhereHas('technicianWorkingHours'))
            ->selectRaw('branch_id, COUNT(*) AS total')
            ->groupBy('branch_id')->pluck('total', 'branch_id');
        $now = now();
        $end = $now->copy()->addSecond();
        $units = EquipmentUnit::query()->whereIn('branch_id', $branches)->whereIn('equipment_type_id', $types)
            ->with(['events' => fn ($rows) => $rows->where('kind', 'maintenance')
                ->where('starts_at', '<', $end)->where('ends_at', '>', $now)
                ->where(fn ($events) => $events->whereNull('completed_at')->orWhere('completed_at', '>', $now))])
            ->get()->groupBy(fn ($unit) => $unit->branch_id.':'.$unit->equipment_type_id);
        $legacy = BranchEquipmentCapacity::query()->whereIn('branch_id', $branches)->whereIn('equipment_type_id', $types)
            ->get()->keyBy(fn ($row) => $row->branch_id.':'.$row->equipment_type_id);
        $capacity = app(ClinicBookingCapacityService::class);
        foreach ($services as $service) {
            $readiness = collect();
            foreach ($service->branches as $branch) {
                $ready = true;
                foreach ($service->equipmentRequirements as $requirement) {
                    $key = $branch->id.':'.$requirement->equipment_type_id;
                    $pool = $units->get($key);
                    $available = $pool === null
                        ? ($legacy->get($key)?->managed_at !== null ? 0 : (int) ($legacy->get($key)?->quantity ?? 0))
                        : $capacity->remainingUnitPool($pool, [], $requirement->equipment_type_id, $now, $end);
                    if (! $requirement->equipmentType?->is_active || $available < $requirement->quantity) {
                        $ready = false;
                    }
                }
                $count = (int) ($staff->get($branch->id) ?? 0);
                $reasons = [];
                if (! $service->is_active) {
                    $reasons[] = 'Dịch vụ ngừng hoạt động';
                }
                if (! $branch->is_active || ! $branch->supportsClinic()) {
                    $reasons[] = 'Chi nhánh không hoạt động Clinic';
                }
                if (! $branch->pivot->is_available) {
                    $reasons[] = 'Tạm dừng cung cấp';
                }
                if (! $ready) {
                    $reasons[] = 'Thiếu thiết bị sẵn sàng';
                }
                if ($count === 0) {
                    $reasons[] = 'Chưa có kỹ thuật viên đủ điều kiện';
                }
                if (! $service->bookingConfigurationComplete()) {
                    $reasons[] = 'Yêu cầu thiết bị cần đối soát';
                }
                $readiness->put($branch->id, ['ready' => $reasons === [], 'equipment_ready' => $ready, 'configuration_complete' => $service->bookingConfigurationComplete(),
                    'eligible_technicians' => $count, 'reasons' => $reasons]);
            }
            $service->setAttribute('branch_readiness', $readiness);
            $service->setAttribute('equipment_ready_by_branch', $readiness->map(fn ($row) => $row['equipment_ready']));
        }
    }
}
