<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Admin\BranchEquipmentRequest;
use App\Http\Requests\Admin\EquipmentListRequest;
use App\Http\Requests\Admin\EquipmentTypeMutationRequest;
use App\Http\Resources\Admin\BranchEquipmentResource;
use App\Http\Resources\Admin\EquipmentTypeResource;
use App\Models\AppointmentEquipmentRequirement;
use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentType;
use App\Services\Admin\EquipmentManagementService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EquipmentController extends BaseController
{
    public function __construct(private readonly EquipmentManagementService $equipment) {}

    public function index(EquipmentListRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $branchId = $request->user()->role === UserRole::SuperAdmin
            ? ($filters['branch_id'] ?? null) : ($request->user()->branch_id ?? 0);
        $query = EquipmentType::query()->withCount([
            'units as operational_units_count' => fn ($units) => $units->when($branchId !== null, fn ($rows) => $rows->where('branch_id', $branchId))
                ->where('status', 'active')->whereDoesntHave('events', fn ($events) => $events->where('kind', 'maintenance')
                ->where('starts_at', '<=', now())->where('ends_at', '>', now())->whereNull('completed_at')),
            'units' => fn ($units) => $units->when($branchId !== null,
                fn ($rows) => $rows->where('branch_id', $branchId)),
            'serviceRequirements' => fn ($requirements) => $requirements->when(
                $request->user()->role !== UserRole::SuperAdmin,
                fn ($rows) => $rows->whereHas('service.branches', fn ($branches) => $branches->whereKey($request->user()->branch_id ?? 0)),
            ),
        ]);
        if (($filters['search'] ?? '') !== '') {
            $query->where(fn ($q) => $q->where('name', 'like', '%'.$filters['search'].'%')->orWhere('code', 'like', '%'.$filters['search'].'%'));
        }
        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', $filters['is_active']);
        }
        if (isset($filters['status'])) {
            $query->where('is_active', $filters['status'] === 'active');
        }
        if (isset($filters['operational_status'])) {
            $eligible = fn ($rows) => $rows->when($branchId !== null, fn ($rows) => $rows->where('branch_id', $branchId))
                ->where('status', 'active')->whereDoesntHave('events', fn ($events) => $events->where('kind', 'maintenance')
                ->where('starts_at', '<=', now())->where('ends_at', '>', now())->whereNull('completed_at'));
            if ($filters['operational_status'] === 'ready') {
                $query->where('is_active', true)->whereHas('units', $eligible);
            } else {
                $query->where(fn ($rows) => $rows->where('is_active', false)->orWhereDoesntHave('units', $eligible));
            }
        }
        $page = $query->orderBy($filters['sort'] ?? 'name', $filters['direction'] ?? 'asc')->orderBy('id')->paginate($filters['per_page'] ?? 20);

        return $this->paginatedResponse($request, EquipmentTypeResource::collection($page), $page);
    }

    public function trash(EquipmentListRequest $request): JsonResponse
    {
        abort_unless($request->user()->role === UserRole::SuperAdmin, 403);
        $query = EquipmentType::onlyTrashed();
        if (filled($request->validated('search'))) {
            $term = '%'.$request->validated('search').'%';
            $query->where(fn ($rows) => $rows->where('name', 'like', $term)->orWhere('code', 'like', $term));
        }
        $page = $query->orderByDesc('deleted_at')->orderBy('id')->paginate($request->validated('per_page') ?? 20);

        return $this->paginatedResponse($request, EquipmentTypeResource::collection($page), $page);
    }

    public function archive(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->role === UserRole::SuperAdmin, 403);

        return DB::transaction(function () use ($request, $id) {
            DB::table('clinic_equipment_codes')->where('id', 1)->lockForUpdate()->first();
            $type = EquipmentType::query()->lockForUpdate()->findOrFail($id);
            $dependencies = [
                'machines' => $type->units()->count(),
                'service_requirements' => $type->serviceRequirements()->count(),
                'appointment_snapshots' => AppointmentEquipmentRequirement::where('equipment_type_id', $id)->count(),
                'legacy_capacity' => BranchEquipmentCapacity::where('equipment_type_id', $id)->where('quantity', '>', 0)->count(),
            ];
            if (array_sum($dependencies) > 0) {
                return response()->json(['success' => false, 'data' => ['code' => 'equipment_dependencies', 'dependencies' => $dependencies],
                    'message' => 'Không thể lưu trữ: còn '.$dependencies['machines'].' máy, '.$dependencies['service_requirements'].' yêu cầu dịch vụ, '
                        .$dependencies['appointment_snapshots'].' snapshot lịch hẹn và '.$dependencies['legacy_capacity'].' nhóm công suất cũ. Hãy giữ lịch sử và dùng trạng thái ngừng hoạt động.'], 409);
            }
            $type->delete();

            return $this->successResponseRaw($request, ['id' => $id, 'deleted_at' => $type->deleted_at->toIso8601String()]);
        }, 3);
    }

    public function restore(Request $request, int $id): JsonResponse
    {
        abort_unless($request->user()->role === UserRole::SuperAdmin, 403);

        return DB::transaction(function () use ($request, $id) {
            DB::table('clinic_equipment_codes')->where('id', 1)->lockForUpdate()->first();
            $type = EquipmentType::onlyTrashed()->lockForUpdate()->findOrFail($id);
            $type->restore(); // Preserve active status, code and all metadata.

            return $this->successResponse($request, new EquipmentTypeResource($type));
        }, 3);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $branchId = $actor->role === UserRole::SuperAdmin ? null : ($actor->branch_id ?? 0);
        $type = EquipmentType::query()->withCount([
            'units' => fn ($units) => $units->when($branchId !== null, fn ($rows) => $rows->where('branch_id', $branchId)),
            'units as operational_units_count' => fn ($units) => $units->when($branchId !== null, fn ($rows) => $rows->where('branch_id', $branchId))
                ->where('status', 'active')->whereDoesntHave('events', fn ($events) => $events->where('kind', 'maintenance')
                ->where('starts_at', '<=', now())->where('ends_at', '>', now())->whereNull('completed_at')),
        ])->with([
            'serviceRequirements' => fn ($requirements) => $requirements
                ->when($actor->role !== UserRole::SuperAdmin,
                    fn ($rows) => $rows->whereHas('service.branches', fn ($branches) => $branches->whereKey($actor->branch_id ?? 0)))
                ->with('service:id,name,image_url,is_active')->orderBy('service_id'),
        ])->findOrFail($id);
        $distribution = DB::table('equipment_units as unit')->join('branches as branch', 'branch.id', '=', 'unit.branch_id')
            ->where('unit.equipment_type_id', $id)->when($branchId !== null, fn ($rows) => $rows->where('unit.branch_id', $branchId))
            ->selectRaw('branch.id, branch.name, COUNT(*) as total')->groupBy('branch.id', 'branch.name')->orderBy('branch.id')->get();
        $type->setAttribute('branch_distribution', $distribution);

        return $this->successResponse($request, new EquipmentTypeResource($type));
    }

    public function store(EquipmentTypeMutationRequest $request): JsonResponse
    {
        return $this->saveType($request, null);
    }

    public function update(EquipmentTypeMutationRequest $request, int $id): JsonResponse
    {
        return $this->saveType($request, $id);
    }

    private function saveType(EquipmentTypeMutationRequest $request, ?int $id): JsonResponse
    {
        try {
            $type = $this->equipment->saveType($request->user(), $id, $request->validated());
        } catch (QueryException $exception) {
            if (in_array((string) ($exception->errorInfo[0] ?? ''), ['23000', '23505'], true)
                && str_contains(strtolower($exception->getMessage()), 'code')) {
                throw ValidationException::withMessages(['code' => ['Mã loại thiết bị đã tồn tại.']]);
            }
            throw $exception;
        }

        return $this->successResponse($request, new EquipmentTypeResource($type), '', $id === null ? 201 : 200);
    }

    public function capacities(EquipmentListRequest $request, int $id): JsonResponse
    {
        $this->equipment->branch($request->user(), $id);
        $page = BranchEquipmentCapacity::query()->with('equipmentType')->where('branch_id', $id)
            ->orderBy('equipment_type_id')->paginate($request->validated('per_page') ?? 20);

        return $this->paginatedResponse($request, BranchEquipmentResource::collection($page), $page);
    }

    public function updateCapacities(BranchEquipmentRequest $request, int $id): JsonResponse
    {
        $rows = $this->equipment->updateCapacities($request->user(), $id, $request->validated('capacities'));

        return $this->successResponse($request, BranchEquipmentResource::collection($rows));
    }
}
