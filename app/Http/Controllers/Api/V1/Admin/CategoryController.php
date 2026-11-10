<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Admin\CategoryListRequest;
use App\Http\Requests\Admin\CategoryMutationRequest;
use App\Http\Resources\Admin\CategoryResource;
use App\Services\Admin\AdminPortalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class CategoryController extends BaseController
{
    public function __construct(private readonly AdminPortalService $portal) {}

    public function index(CategoryListRequest $request): JsonResponse
    {
        $items = $this->portal->categories($request->validated());

        return $this->paginatedResponse($request, CategoryResource::collection($items), $items, 'Lấy danh sách danh mục thành công!');
    }

    public function trash(Request $request): JsonResponse
    {
        $filters = Validator::make($request->query(), [
            'search' => ['sometimes', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();
        $items = $this->portal->trashedCategories($filters);

        return $this->paginatedResponse($request, CategoryResource::collection($items), $items, 'Lấy danh sách danh mục đã xóa thành công!');
    }

    public function store(CategoryMutationRequest $request): JsonResponse
    {
        return $this->successResponse($request, new CategoryResource($this->portal->createCategory($request->user(), $request->validated())), 'Tạo danh mục thành công!', 201);
    }

    public function show(Request $request, int $category): JsonResponse
    {
        $item = $this->portal->category($category);

        return $item === null ? $this->errorResponse('Không tìm thấy danh mục', 404) : $this->successResponse($request, new CategoryResource($item), 'Lấy danh mục thành công!');
    }

    public function update(CategoryMutationRequest $request, int $category): JsonResponse
    {
        $item = $this->portal->updateCategory($request->user(), $category, $request->validated());

        return $item === null ? $this->errorResponse('Không tìm thấy danh mục', 404) : $this->successResponse($request, new CategoryResource($item), 'Cập nhật danh mục thành công!');
    }

    public function destroy(Request $request, int $category): JsonResponse
    {
        try {
            $deleted = $this->portal->deleteCategory($category);
        } catch (ConflictHttpException $exception) {
            return $this->errorResponse($exception->getMessage(), 409);
        } catch (Throwable $exception) {
            report($exception);

            return $this->errorResponse('Không thể xóa danh mục do lỗi hệ thống. Vui lòng thử lại sau.', 500);
        }

        if ($deleted === null) {
            return $this->errorResponse('Không tìm thấy danh mục', 404);
        }

        if (! $deleted) {
            return $this->errorResponse('Danh mục còn sản phẩm được gán trực tiếp. Vui lòng chuyển sản phẩm trước khi xóa.', 409);
        }

        return $this->successResponseRaw($request, ['id' => $category], 'Xóa danh mục thành công!');
    }

    public function restore(Request $request, int $id): JsonResponse
    {
        try {
            $restored = $this->portal->restoreCategory($id);
        } catch (ConflictHttpException $exception) {
            return $this->errorResponse($exception->getMessage(), 409);
        } catch (Throwable $exception) {
            report($exception);

            return $this->errorResponse('Không thể khôi phục danh mục do lỗi hệ thống. Vui lòng thử lại sau.', 500);
        }

        return $restored === null
            ? $this->errorResponse('Không tìm thấy danh mục đã xóa', 404)
            : $this->successResponse($request, new CategoryResource($restored), 'Khôi phục danh mục thành công!');
    }
}
