<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Admin\ServiceListRequest;
use App\Http\Requests\Admin\ServiceMutationRequest;
use App\Http\Resources\Admin\ServiceResource;
use App\Repositories\AdminServiceRepository;
use App\Services\Admin\ClinicServiceReadiness;
use App\Services\Admin\ServiceManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServiceController extends BaseController
{
    public function __construct(
        private readonly AdminServiceRepository $services,
        private readonly ServiceManagementService $management,
    ) {}

    public function index(ServiceListRequest $request): JsonResponse
    {
        $page = $this->services->paginate($request->user(), $request->validated());
        app(ClinicServiceReadiness::class)->attach($page->getCollection());

        return $this->paginatedResponse($request, ServiceResource::collection($page), $page, 'Lấy danh sách dịch vụ thành công.');
    }

    public function trash(ServiceListRequest $request): JsonResponse
    {
        abort_unless($request->user()->role === UserRole::SuperAdmin, 403);
        $page = $this->services->paginate($request->user(), [...$request->validated(), 'trash' => true]);

        return $this->paginatedResponse($request, ServiceResource::collection($page), $page, 'Lấy dịch vụ đã lưu trữ thành công.');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->management->archive($request->user(), $id);

        return $this->successResponseRaw($request, null, 'Đã lưu trữ dịch vụ.');
    }

    public function restore(Request $request, int $id): JsonResponse
    {
        return $this->successResponse($request, new ServiceResource($this->management->restore($request->user(), $id)), 'Đã khôi phục dịch vụ ở trạng thái ngừng hiển thị.');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $service = $this->services->scopedQuery($request->user())->find($id);

        if ($service === null) {
            return $this->errorResponse('Không tìm thấy dịch vụ.', 404);
        }
        app(ClinicServiceReadiness::class)->attach(collect([$service]));

        return $this->successResponse($request, new ServiceResource($service), 'Lấy dịch vụ thành công.');
    }

    public function store(ServiceMutationRequest $request): JsonResponse
    {
        $service = $this->management->save($request->user(), null, $request->validated());

        return $this->successResponse($request, new ServiceResource($service), 'Tạo dịch vụ thành công.', 201);
    }

    public function update(ServiceMutationRequest $request, int $id): JsonResponse
    {
        $service = $this->management->save($request->user(), $id, $request->validated());

        return $this->successResponse($request, new ServiceResource($service), 'Cập nhật dịch vụ thành công.');
    }
}
