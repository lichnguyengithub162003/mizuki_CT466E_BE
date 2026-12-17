<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Api\V1\BaseController;
use App\Models\Appointment;
use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentType;
use App\Models\EquipmentUnit;
use App\Models\EquipmentUnitEvent;
use App\Models\ServiceEquipmentRequirement;
use App\Services\Admin\EquipmentIncidentService;
use App\Services\Admin\EquipmentManagementService;
use App\Services\ClinicBookingCapacityService;
use App\Services\Media\MediaUrlResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EquipmentUnitController extends BaseController
{
    public function __construct(
        private readonly EquipmentManagementService $equipment,
        private readonly EquipmentIncidentService $incidents,
    ) {}

    private function scope(Request $request): Builder
    {
        $actor = $request->user();

        return EquipmentUnit::query()->when($actor->role !== UserRole::SuperAdmin,
            fn ($query) => $query->where('branch_id', $actor->branch_id ?? 0));
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'equipment_type_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(EquipmentUnit::STATUSES)],
            'maintenance' => ['nullable', Rule::in(['overdue', 'scheduled'])],
            'sort' => ['nullable', Rule::in(['name', 'asset_code', 'updated_at'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $query = $this->scope($request)->with(['branch:id,name', 'equipmentType:id,name,code,image_url,image_provenance']);
        foreach (['branch_id', 'equipment_type_id', 'status'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (filled($filters['search'] ?? null)) {
            $keyword = '%'.trim($filters['search']).'%';
            $query->where(fn ($rows) => $rows->where('name', 'like', $keyword)->orWhere('asset_code', 'like', $keyword));
        }
        if (($filters['maintenance'] ?? null) === 'overdue') {
            $query->where('status', '!=', 'retired')->where('next_maintenance_on', '<', today()->toDateString());
        } elseif (($filters['maintenance'] ?? null) === 'scheduled') {
            $query->whereNotNull('next_maintenance_on');
        }
        $page = $query->orderBy($filters['sort'] ?? 'name', $filters['direction'] ?? 'asc')->orderBy('id')->paginate($filters['per_page'] ?? 20);

        return $this->successResponseRaw($request, $page->map(fn ($unit) => $this->present($unit))->all(), meta: ['pagination' => [
            'current_page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'last_page' => $page->lastPage(), 'total' => $page->total(),
        ]]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $unit = $this->scope($request)->with(['branch:id,name', 'equipmentType:id,name,code,image_url,image_provenance', 'events' => fn ($rows) => $rows->latest('id')])->findOrFail($id);

        return $this->successResponseRaw($request, $this->present($unit));
    }

    private function present(EquipmentUnit $unit): array
    {
        return [...$unit->toArray(),
            'image_url' => app(MediaUrlResolver::class)->resolvePublic($unit->equipmentType?->image_url),
            'image_provenance' => $unit->equipmentType?->image_provenance,
            'image_inherited' => $unit->equipmentType?->image_url !== null];
    }

    public function reservations(Request $request, int $id): JsonResponse
    {
        $filters = $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $unit = $this->scope($request)->findOrFail($id);
        $page = Appointment::query()->where('branch_id', $unit->branch_id)
            ->whereIn('status', ['pending', 'confirmed', 'in_progress'])->where('ends_at', '>', now())
            ->whereHas('equipmentRequirements', fn ($rows) => $rows->where('equipment_type_id', $unit->equipment_type_id))
            ->orderBy('starts_at')->orderBy('id')->paginate($filters['per_page'] ?? 20);

        return $this->successResponseRaw($request, $page->map(fn ($row) => [
            'id' => $row->id, 'number' => $row->appointment_number, 'service' => $row->service_name,
            'starts_at' => $row->starts_at->toIso8601String(), 'ends_at' => $row->ends_at->toIso8601String(), 'status' => $row->status->value,
        ])->all(), meta: ['pagination' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    private function metadata(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'manufacturer' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'acquired_on' => ['nullable', 'date_format:Y-m-d'],
            'commissioned_on' => ['nullable', 'date_format:Y-m-d'],
            'warranty_until' => ['nullable', 'date_format:Y-m-d'],
            'next_maintenance_on' => ['nullable', 'date_format:Y-m-d'],
            'expected_life_months' => ['nullable', 'integer', 'between:1,1200'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'asset_code' => ['prohibited'],
            'status' => ['prohibited'],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->metadata($request);
        $pool = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'equipment_type_id' => ['required', 'integer', 'min:1'],
        ]);
        $unit = DB::transaction(function () use ($request, $data, $pool): EquipmentUnit {
            $branch = $this->equipment->branch($request->user(), (int) $pool['branch_id'], true);
            $type = EquipmentType::query()->lockForUpdate()->findOrFail($pool['equipment_type_id']);
            abort_unless($type->is_active, 422, 'Loại thiết bị đã ngừng hoạt động.');
            $legacy = BranchEquipmentCapacity::query()->where('branch_id', $branch->id)
                ->where('equipment_type_id', $type->id)->lockForUpdate()->first();
            if (($legacy?->quantity ?? 0) > 0) {
                throw ValidationException::withMessages([
                    'equipment_type_id' => ['Nhóm thiết bị này đang dùng số lượng cũ. Cần đối soát công suất trước khi chuyển sang quản lý từng thiết bị.'],
                ]);
            }
            BranchEquipmentCapacity::query()->updateOrCreate(
                ['branch_id' => $branch->id, 'equipment_type_id' => $type->id],
                ['quantity' => 0, 'managed_at' => now()],
            );
            $sequence = DB::table('clinic_equipment_codes')->where('id', 2)->lockForUpdate()->first();
            $number = (int) $sequence->next_number;
            $unit = new EquipmentUnit($data);
            $unit->forceFill([
                'branch_id' => $branch->id, 'equipment_type_id' => $type->id, 'status' => 'active',
                'asset_code' => sprintf('%s-A%05d', $type->code, $number),
            ])->save();
            DB::table('clinic_equipment_codes')->where('id', 2)->update(['next_number' => $number + 1]);
            $event = $unit->events()->create(['kind' => 'created', 'actor_id' => $request->user()->id, 'new_status' => 'active']);
            $this->incidents->reconcile($unit, $event);

            return $unit;
        }, 3);

        return $this->successResponseRaw($request, $unit->toArray(), status: 201);
    }

    private function change(Request $request, int $id, callable $callback): JsonResponse
    {
        $branchId = $this->scope($request)->findOrFail($id)->branch_id;
        $unit = DB::transaction(function () use ($request, $id, $branchId, $callback): EquipmentUnit {
            $this->equipment->branch($request->user(), $branchId, true);
            $unit = $this->scope($request)->where('branch_id', $branchId)->lockForUpdate()->findOrFail($id);
            $callback($unit);

            return $unit->refresh();
        }, 3);

        return $this->successResponseRaw($request, $unit->toArray());
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $this->metadata($request);
        $request->validate(['branch_id' => ['prohibited'], 'equipment_type_id' => ['prohibited']]);

        return $this->change($request, $id, function (EquipmentUnit $unit) use ($request, $data): void {
            $unit->fill($data);
            if ($unit->isDirty()) {
                $unit->save();
                $unit->events()->create(['kind' => 'updated', 'actor_id' => $request->user()->id]);
            }
        });
    }

    public function preview(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(EquipmentUnit::STATUSES)],
            'starts_at' => ['nullable', 'date_format:Y-m-d\\TH:i:sP', 'after_or_equal:now'],
            'ends_at' => ['required_with:starts_at', 'date_format:Y-m-d\\TH:i:sP', 'after:starts_at'],
        ]);
        $branchId = $this->scope($request)->findOrFail($id)->branch_id;
        $result = DB::transaction(function () use ($request, $id, $branchId, $data): array {
            $this->equipment->branch($request->user(), $branchId, true);
            $unit = $this->scope($request)->with(['events' => fn ($rows) => $rows->where('kind', 'maintenance')])->lockForUpdate()->findOrFail($id);
            $unit->status = $data['status'];
            if (isset($data['starts_at'])) {
                $unit->events->push(new EquipmentUnitEvent([
                    'kind' => 'maintenance', 'starts_at' => $this->localTime($data['starts_at']),
                    'ends_at' => $this->localTime($data['ends_at']),
                ]));
            }
            $evaluation = $this->incidents->evaluate($branchId, $unit);
            $describe = fn ($appointment) => [
                'id' => $appointment->id, 'number' => $appointment->appointment_number,
                'status' => $appointment->status->value, 'starts_at' => $appointment->starts_at->toIso8601String(),
                'service' => $appointment->service_name,
            ];

            $capacity = app(ClinicBookingCapacityService::class);
            $now = now();
            $end = $now->copy()->addSecond();
            $pool = EquipmentUnit::query()->where('branch_id', $branchId)->where('equipment_type_id', $unit->equipment_type_id)
                ->with(['events' => fn ($events) => $events->where('kind', 'maintenance')])->get()
                ->map(fn ($row) => $row->id === $unit->id ? $unit : $row);
            $remaining = $capacity->remainingUnitPool($pool, [], $unit->equipment_type_id, $now, $end);
            $services = ServiceEquipmentRequirement::query()->where('equipment_type_id', $unit->equipment_type_id)
                ->where('quantity', '>', $remaining)->whereHas('service.branches', fn ($branches) => $branches->whereKey($branchId))
                ->with('service:id,name')->get()->map(fn ($row) => ['id' => $row->service_id, 'name' => $row->service?->name])->all();

            return [
                'branch_id' => $branchId, 'equipment_type_id' => $unit->equipment_type_id,
                'remaining_effective_capacity_now' => $remaining, 'operationally_unavailable_services' => $services,
                'fulfillable' => $evaluation['accepted']->filter(fn ($row) => $row->equipmentRequirements->contains('equipment_type_id', $unit->equipment_type_id))->map($describe)->values()->all(),
                'impacted' => array_values(array_map($describe, array_filter($evaluation['impacted'],
                    fn ($row) => in_array($unit->equipment_type_id, $evaluation['shortages'][$row->id], true)))),
                'unknown_legacy_appointment_ids' => $evaluation['unknown'],
            ];
        });

        return $this->successResponseRaw($request, $result);
    }

    public function transfer(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->role === UserRole::SuperAdmin, 403);
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000'],
            'confirm_impact' => ['required', 'accepted'],
        ]);
        $source = $this->scope($request)->findOrFail($id)->branch_id;
        $unit = DB::transaction(function () use ($request, $id, $source, $data): EquipmentUnit {
            $branches = array_unique([$source, (int) $data['branch_id']]);
            sort($branches, SORT_NUMERIC);
            foreach ($branches as $branch) {
                $this->equipment->branch($request->user(), $branch, true);
            }
            $unit = $this->scope($request)->where('branch_id', $source)->lockForUpdate()->findOrFail($id);
            abort_if($unit->status === 'retired', 422, 'Thiết bị đã ngừng sử dụng.');
            if ($source === (int) $data['branch_id']) {
                return $unit;
            }
            $legacy = BranchEquipmentCapacity::query()->where('branch_id', $data['branch_id'])
                ->where('equipment_type_id', $unit->equipment_type_id)->lockForUpdate()->first();
            abort_if(($legacy?->quantity ?? 0) > 0, 422, 'Chi nhánh đích cần đối soát số lượng cũ.');
            abort_if($unit->events()->where('kind', 'maintenance')->whereNull('completed_at')
                ->where('ends_at', '>', now())->exists(), 422, 'Hãy hoàn tất lịch bảo trì trước khi chuyển.');
            BranchEquipmentCapacity::query()->updateOrCreate(
                ['branch_id' => $source, 'equipment_type_id' => $unit->equipment_type_id],
                ['quantity' => 0, 'managed_at' => now()],
            );
            BranchEquipmentCapacity::query()->updateOrCreate(
                ['branch_id' => $data['branch_id'], 'equipment_type_id' => $unit->equipment_type_id],
                ['quantity' => 0, 'managed_at' => now()],
            );
            $event = $unit->events()->create([
                'kind' => 'transferred', 'actor_id' => $request->user()->id, 'previous_status' => $unit->status,
                'reason' => $data['reason'], 'resolution_notes' => json_encode(['from_branch_id' => $source, 'to_branch_id' => (int) $data['branch_id']]),
            ]);
            $unit->forceFill(['status' => 'inactive'])->save();
            $this->incidents->reconcile($unit, $event);
            $unit->forceFill(['status' => $event->previous_status ?? 'active', 'branch_id' => $data['branch_id']])->save();
            $unit->unsetRelation('branch');
            $this->incidents->reconcile($unit, $event);

            return $unit;
        }, 3);

        return $this->successResponseRaw($request, $unit->toArray());
    }

    public function status(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(EquipmentUnit::STATUSES)],
            'reason' => ['required', 'string', 'max:2000'],
            'expected_restoration_at' => ['nullable', 'date_format:Y-m-d\TH:i:sP', 'after:now'],
            'resolution_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        return $this->change($request, $id, function (EquipmentUnit $unit) use ($request, $data): void {
            if ($unit->status === $data['status']) {
                return;
            }
            abort_if($unit->status === 'retired', 422, 'Thiết bị đã ngừng sử dụng.');
            $previous = $unit->status;
            $unit->forceFill(['status' => $data['status']])->save();
            $event = $unit->events()->create([
                'kind' => 'status_changed', 'actor_id' => $request->user()->id,
                'previous_status' => $previous, 'new_status' => $data['status'],
                'reason' => $data['reason'], 'resolution_notes' => $data['resolution_notes'] ?? null,
                'expected_restoration_at' => isset($data['expected_restoration_at']) ? $this->localTime($data['expected_restoration_at']) : null,
            ]);
            $this->incidents->reconcile($unit, $event);
        });
    }

    private function localTime(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value)->setTimezone(config('app.timezone'));
    }

    public function schedule(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i:sP', 'after_or_equal:now'],
            'ends_at' => ['required', 'date_format:Y-m-d\TH:i:sP', 'after:starts_at'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        return $this->change($request, $id, function (EquipmentUnit $unit) use ($request, $data): void {
            abort_if($unit->status === 'retired', 422, 'Thiết bị đã ngừng sử dụng.');
            $start = $this->localTime($data['starts_at']);
            $end = $this->localTime($data['ends_at']);
            if ($unit->events()->where('kind', 'maintenance')->whereNull('completed_at')
                ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists()) {
                throw ValidationException::withMessages(['starts_at' => ['Khoảng bảo trì trùng lịch hiện có.']]);
            }
            $event = $unit->events()->create([
                'kind' => 'maintenance', 'actor_id' => $request->user()->id,
                'starts_at' => $start, 'ends_at' => $end, 'reason' => $data['reason'],
            ]);
            $this->incidents->reconcile($unit, $event);
        });
    }

    public function complete(Request $request, int $id, int $eventId): JsonResponse
    {
        $data = $request->validate(['resolution_notes' => ['nullable', 'string', 'max:2000']]);

        return $this->change($request, $id, function (EquipmentUnit $unit) use ($request, $eventId, $data): void {
            $event = $unit->events()->where('kind', 'maintenance')->findOrFail($eventId);
            if ($event->completed_at !== null) {
                return;
            }
            abort_if($event->starts_at->isFuture(), 422, 'Lịch bảo trì chưa bắt đầu.');
            $event->update(['completed_at' => now(), 'resolution_notes' => $data['resolution_notes'] ?? null]);
            $completion = $unit->events()->create([
                'kind' => 'maintenance_completed', 'actor_id' => $request->user()->id,
                'reason' => '#'.$event->id, 'resolution_notes' => $data['resolution_notes'] ?? null,
            ]);
            $this->incidents->reconcile($unit, $completion);
        });
    }
}
