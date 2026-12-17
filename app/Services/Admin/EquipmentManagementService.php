<?php

namespace App\Services\Admin;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentType;
use App\Models\EquipmentUnit;
use App\Models\User;
use App\Services\ClinicBookingCapacityService;
use App\Services\Media\MediaKeyGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class EquipmentManagementService
{
    public function __construct(
        private readonly ClinicBookingCapacityService $capacity,
        private readonly AdminMediaService $media,
        private readonly MediaKeyGenerator $keys,
    ) {}

    public function branch(User $actor, int $id, bool $lock = false): Branch
    {
        abort_unless($actor->role === UserRole::SuperAdmin
            || ($actor->role === UserRole::BranchManager && $actor->branch_id === $id), 403);
        $query = Branch::query()->whereIn('branch_type', ['clinic', 'hybrid']);

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
    }

    public function saveType(User $actor, ?int $id, array $data): EquipmentType
    {
        $promotions = [];
        $oldImage = null;
        $token = $data['image_upload_token'] ?? null;
        $remove = (bool) ($data['remove_image'] ?? false);
        unset($data['image_upload_token'], $data['remove_image']);
        if ($token !== null && $remove) {
            throw ValidationException::withMessages(['image_upload_token' => ['Chỉ được thay hoặc bỏ ảnh trong một lần lưu.']]);
        }

        try {
            $saved = DB::transaction(function () use ($id, $data, $actor, $token, $remove, &$oldImage, &$promotions): EquipmentType {
                // Serialize registry writes, including legacy callers supplying explicit codes.
                $sequence = DB::table('clinic_equipment_codes')->where('id', 1)->lockForUpdate()->first();
                $type = $id === null ? new EquipmentType : EquipmentType::query()->lockForUpdate()->findOrFail($id);
                if ($id !== null && isset($data['code']) && $data['code'] !== $type->code) {
                    throw ValidationException::withMessages(['code' => ['Mã loại thiết bị không thể thay đổi.']]);
                }
                if ($id === null && ! isset($data['code'])) {
                    $name = strtoupper(Str::ascii($data['name']));
                    preg_match('/\b(IPL|LED|DIODE|HIFU|CO2|ND[\s:.-]*YAG|RF)\b/', $name, $matches);
                    $prefix = isset($matches[1]) ? preg_replace('/[^A-Z0-9]/', '', $matches[1]) : 'TB';
                    $number = (int) $sequence->next_number;
                    do {
                        $code = sprintf('%s-%04d', $prefix, $number++);
                    } while (EquipmentType::withTrashed()->where('code', $code)->lockForUpdate()->first() !== null);
                    DB::table('clinic_equipment_codes')->where('id', 1)->update(['next_number' => $number]);
                    $data['code'] = $code;
                }
                $oldImage = $type->image_url;
                $type->fill($data)->save();
                if ($token !== null) {
                    $type->image_provenance = null;
                    $type->image_url = $this->media->promoteOwned($actor, $token,
                        fn ($upload) => $this->keys->equipmentType($type->id, $upload->extension), $promotions);
                    $type->save();
                } elseif ($remove) {
                    $type->image_provenance = null;
                    $type->image_url = null;
                    $type->save();
                }

                return $type->refresh();
            });
        } catch (Throwable $error) {
            $this->media->compensateFailedPromotions($promotions);
            throw $error;
        }
        $this->media->cleanupPromotedStaging($promotions);
        if ($oldImage !== $saved->image_url) {
            $this->media->cleanupReplaced([$oldImage]);
        }

        return $saved;
    }

    // Caller owns the transaction: Service -> equipment types ordered by ID -> requirements.
    public function lockRequirements(array $requirements): void
    {
        $ids = array_column($requirements, 'equipment_type_id');
        $types = EquipmentType::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        if (count(array_unique($ids)) !== count($ids) || $types->count() !== count($ids)
            || $types->contains(fn ($type) => ! $type->is_active)) {
            throw ValidationException::withMessages(['equipment_requirements' => ['Loại thiết bị phải tồn tại, đang hoạt động và không trùng lặp.']]);
        }
    }

    public function updateCapacities(User $actor, int $branchId, array $rows)
    {
        return DB::transaction(function () use ($actor, $branchId, $rows) {
            // Branch -> equipment types ordered by ID -> capacity rows. No Service locks here.
            $this->branch($actor, $branchId, true);
            $ids = array_column($rows, 'equipment_type_id');
            $types = EquipmentType::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($types->count() !== count($rows)) {
                throw ValidationException::withMessages(['capacities' => ['Loại thiết bị không hợp lệ hoặc bị trùng.']]);
            }
            $existing = BranchEquipmentCapacity::query()->where('branch_id', $branchId)
                ->whereIn('equipment_type_id', $ids)->orderBy('equipment_type_id')->lockForUpdate()->get()->keyBy('equipment_type_id');
            if ($existing->contains(fn ($row) => $row->managed_at !== null)
                || EquipmentUnit::query()->where('branch_id', $branchId)->whereIn('equipment_type_id', $ids)->exists()) {
                throw ValidationException::withMessages(['capacities' => ['Công suất nhóm này được tính từ thiết bị vật lý.']]);
            }
            $appointments = $this->capacity->occupancy($branchId, now(), null, true);
            foreach ($rows as $row) {
                if ($row['quantity'] < ($existing->get($row['equipment_type_id'])?->quantity ?? 0)
                    && ($appointments->contains(fn ($appointment) => $appointment->equipment_snapshot_captured_at === null)
                        || $this->capacity->peak($appointments, now(), null, $row['equipment_type_id']) > $row['quantity'])) {
                    throw ValidationException::withMessages(['capacities' => ['Không thể giảm capacity dưới lượng thiết bị đã đặt hoặc khi còn lịch cũ chưa xác minh snapshot.']]);
                }
            }
            foreach ($rows as $row) {
                BranchEquipmentCapacity::query()->updateOrCreate(
                    ['branch_id' => $branchId, 'equipment_type_id' => $row['equipment_type_id']],
                    ['quantity' => $row['quantity']],
                );
            }

            return BranchEquipmentCapacity::query()->with('equipmentType')->where('branch_id', $branchId)
                ->whereIn('equipment_type_id', $ids)->orderBy('equipment_type_id')->get();
        }, 3);
    }
}
