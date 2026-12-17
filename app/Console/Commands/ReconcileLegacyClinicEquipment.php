<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentType;
use App\Models\EquipmentUnit;
use App\Models\User;
use App\Services\Admin\EquipmentManagementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileLegacyClinicEquipment extends Command
{
    protected $signature = 'clinic:reconcile-equipment {branch : Branch ID} {equipment : Equipment definition ID} {--apply}';

    protected $description = 'Dry-run legacy aggregate conversion; derived assets explicitly have unverified physical identity.';

    public function handle(EquipmentManagementService $equipment): int
    {
        $branchId = filter_var($this->argument('branch'), FILTER_VALIDATE_INT);
        $typeId = filter_var($this->argument('equipment'), FILTER_VALIDATE_INT);
        if (! $branchId || ! $typeId) {
            $this->error('Positive IDs required.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        if ($apply && ! app()->environment(['local', 'testing'])) {
            $this->error('Local/testing only.');

            return self::FAILURE;
        }
        if ($apply && app()->environment('local')
            && (DB::connection()->getDriverName() !== 'mysql'
                || ! in_array(DB::connection()->getConfig('host'), ['localhost', '127.0.0.1', '::1'], true)
                || DB::selectOne('SELECT DATABASE() AS db')->db !== 'mizuki_db')) {
            $this->error('Unexpected development database.');

            return self::FAILURE;
        }
        if (! $apply) {
            $row = BranchEquipmentCapacity::where('branch_id', $branchId)->where('equipment_type_id', $typeId)->firstOrFail();
            $this->line('Legacy capacity: '.$row->quantity.'. No writes. Existing managed assets make conversion ambiguous.');

            return self::SUCCESS;
        }
        $actor = User::query()->where('role', UserRole::SuperAdmin)->firstOrFail();
        $count = DB::transaction(function () use ($actor, $equipment, $branchId, $typeId): int {
            $equipment->branch($actor, $branchId, true);
            $type = EquipmentType::query()->lockForUpdate()->findOrFail($typeId);
            $capacity = BranchEquipmentCapacity::query()->where('branch_id', $branchId)->where('equipment_type_id', $typeId)->lockForUpdate()->firstOrFail();
            if ($capacity->quantity === 0) {
                return 0;
            }
            if (EquipmentUnit::query()->where('branch_id', $branchId)->where('equipment_type_id', $typeId)->exists()) {
                throw new \RuntimeException('Ambiguous mixed pool; manual review required, no changes.');
            }
            if ($capacity->quantity > 100) {
                throw new \RuntimeException('Review legacy quantities above 100 manually.');
            }
            $sequence = DB::table('clinic_equipment_codes')->where('id', 2)->lockForUpdate()->first();
            $number = (int) $sequence->next_number;
            $count = (int) $capacity->quantity;
            for ($index = 1; $index <= $count; $index++) {
                $unit = new EquipmentUnit(['name' => '[ĐỐI SOÁT] '.$type->name.' '.$index,
                    'notes' => 'Được chuyển từ công suất legacy. Danh tính vật lý chưa xác minh; không phải xác nhận sở hữu máy thật.']);
                $unit->forceFill(['branch_id' => $branchId, 'equipment_type_id' => $typeId, 'status' => 'active',
                    'asset_code' => sprintf('%s-A%05d', $type->code, $number++)])->save();
                $unit->events()->create(['kind' => 'created', 'actor_id' => $actor->id, 'new_status' => 'active',
                    'reason' => 'Đối soát số lượng legacy; giữ nguyên công suất, chưa xác minh danh tính máy.']);
            }
            DB::table('clinic_equipment_codes')->where('id', 2)->update(['next_number' => $number]);
            $capacity->update(['quantity' => 0, 'managed_at' => now()]);

            return $count;
        }, 3);
        $this->line("Derived assets created: {$count}; no historical reservation snapshots changed.");

        return self::SUCCESS;
    }
}
