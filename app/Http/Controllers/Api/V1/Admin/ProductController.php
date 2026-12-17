<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Admin\AdminListRequest;
use App\Http\Requests\Admin\ProductMutationRequest;
use App\Http\Requests\Admin\ProductRegroupRequest;
use App\Http\Resources\Admin\ProductListResource;
use App\Http\Resources\Admin\ProductResource;
use App\Models\Product;
use App\Models\ProductCampaign;
use App\Models\ProductImage;
use App\Services\Admin\AdminMediaService;
use App\Services\Admin\AdminPortalService;
use App\Services\Admin\ProductLifecycleService;
use App\Services\Admin\ProductRegroupService;
use App\Services\CategoryHierarchyLock;
use App\Services\Media\MediaKeyGenerator;
use App\Services\Media\MediaUrlResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ProductController extends BaseController
{
    public function __construct(private readonly AdminPortalService $portal) {}

    public function index(AdminListRequest $request): JsonResponse
    {
        $items = $this->portal->products($request->validated());

        return $this->paginatedResponse($request, ProductListResource::collection($items), $items, 'Lấy danh sách sản phẩm thành công!');
    }

    public function store(ProductMutationRequest $request): JsonResponse
    {
        return $this->successResponse($request, new ProductResource(app(ProductLifecycleService::class)->save($request->user(), null, $request->validated())), 'Tạo sản phẩm thành công!', 201);
    }

    public function show(Request $request, int $product): JsonResponse
    {
        $item = $this->portal->product($product);

        return $item === null ? $this->errorResponse('Không tìm thấy sản phẩm', 404)
            : $this->successResponse($request, new ProductResource($item), 'Lấy sản phẩm thành công!');
    }

    public function update(ProductMutationRequest $request, int $product): JsonResponse
    {
        $item = app(ProductLifecycleService::class)->save($request->user(), $product, $request->validated());

        return $item === null ? $this->errorResponse('Không tìm thấy sản phẩm', 404)
            : $this->successResponse($request, new ProductResource($item), 'Cập nhật sản phẩm thành công!');
    }

    public function regroupPreview(ProductRegroupRequest $request, int $product): JsonResponse
    {
        return $this->successResponseRaw($request, app(ProductRegroupService::class)->preview($request->user(), $product, $request->validated()));
    }

    public function regroup(ProductRegroupRequest $request, int $product): JsonResponse
    {
        return $this->successResponseRaw($request, app(ProductRegroupService::class)->execute($request->user(), $product, $request->validated()), 'Đã cập nhật nhóm biến thể.');
    }

    public function lifecycle(Request $request, int $product): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:archive,restore,publish,unpublish']]);
        $saved = app(ProductLifecycleService::class)->transition($request->user(), $product, $data['action']);

        return $this->successResponse($request, new ProductResource($saved->load(['brand', 'category', 'images', 'variants'])), 'Đã cập nhật sản phẩm.');
    }

    public function bulk(Request $request): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:100'], 'ids.*' => ['integer', 'distinct'], 'action' => ['required', 'in:archive,restore,publish,unpublish,category,campaign'], 'category_id' => ['required_if:action,category', 'integer', 'exists:categories,id'], 'campaign_id' => ['required_if:action,campaign', 'integer', 'exists:product_campaigns,id']]);
        if ($data['action'] === 'campaign') {
            abort_unless($request->user()->role === UserRole::SuperAdmin, 403);
        }
        $results = [];
        foreach ($data['ids'] as $id) {
            try {
                if ($data['action'] === 'campaign') {
                    DB::transaction(function () use ($id, $data, $request): void {
                        $product = Product::lockForUpdate()->findOrFail($id);
                        $changes = $product->campaigns()->syncWithoutDetaching([$data['campaign_id']]);
                        if ($changes['attached'] !== []) {
                            DB::table('product_management_events')->insert(['product_id' => $id, 'actor_id' => $request->user()->id, 'action' => 'campaign_associated', 'changes' => json_encode(['campaign_id' => $data['campaign_id']]), 'created_at' => now()]);
                        }
                    });
                } elseif ($data['action'] === 'category') {
                    app(ProductLifecycleService::class)->save($request->user(), $id, ['category_id' => $data['category_id']]);
                } else {
                    app(ProductLifecycleService::class)->transition($request->user(), $id, $data['action']);
                }
                $results[] = ['id' => $id, 'success' => true];
            } catch (ValidationException $e) {
                $results[] = ['id' => $id, 'success' => false, 'errors' => $e->errors()];
            } catch (HttpExceptionInterface|ModelNotFoundException $e) {
                $results[] = ['id' => $id, 'success' => false, 'message' => 'Sản phẩm không hợp lệ cho thao tác này.'];
            }
        }

        return $this->successResponseRaw($request, $results);
    }

    public function contentImage(Request $request, int $product): JsonResponse
    {
        $data = $request->validate(['upload_token' => ['required', 'uuid'], 'alt_text' => ['nullable', 'string', 'max:255']]);
        $media = app(AdminMediaService::class);
        $promotions = [];
        try {
            $image = DB::transaction(function () use ($request, $product, $data, $media, &$promotions) {
                Product::query()->lockForUpdate()->findOrFail($product);
                $key = $media->promoteOwned($request->user(), $data['upload_token'], fn ($upload) => app(MediaKeyGenerator::class)->productGallery($product, $upload->extension), $promotions);

                return ProductImage::create(['product_id' => $product, 'image_url' => $key, 'role' => 'description', 'alt_text' => $data['alt_text'] ?? null, 'is_primary' => false, 'sort_order' => 0]);
            });

            return $this->successResponseRaw($request, ['id' => $image->id, 'image_url' => app(MediaUrlResolver::class)->resolvePublic($image->image_url), 'role' => 'description'], 'Ảnh nội dung đã được lưu.');
        } catch (\Throwable $e) {
            $media->compensateFailedPromotions($promotions);
            throw $e;
        }
    }

    public function campaigns(Request $request, int $product): JsonResponse
    {
        $p = Product::findOrFail($product);
        if ($request->isMethod('get')) {
            return $this->successResponseRaw($request, $p->campaigns()->get()->toArray());
        }
        abort_unless($request->user()->role === UserRole::SuperAdmin, 403);
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'preset' => ['required', 'in:promotion,sponsored,featured'], 'badge' => ['nullable', 'string', 'max:60'], 'starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date', 'after:starts_at'], 'priority' => ['sometimes', 'integer', 'min:0', 'max:10000'], 'is_active' => ['sometimes', 'boolean']]);
        $campaign = DB::transaction(function () use ($p, $data, $request) {
            $campaign = ProductCampaign::create($data);
            $p->campaigns()->attach($campaign->id);
            DB::table('product_management_events')->insert(['product_id' => $p->id, 'actor_id' => $request->user()->id, 'action' => 'campaign_associated', 'changes' => json_encode(['campaign_id' => $campaign->id]), 'created_at' => now()]);

            return $campaign;
        });

        return $this->successResponseRaw($request, $campaign->toArray(), 'Đã lưu lịch hiển thị chiến dịch.');
    }

    public function campaignOptions(Request $request): JsonResponse
    {
        return $this->successResponseRaw($request, ProductCampaign::orderByDesc('id')->limit(100)->get()->toArray());
    }

    public function events(Request $request, int $product): JsonResponse
    {
        Product::withTrashed()->findOrFail($product);

        return $this->successResponseRaw($request, DB::table('product_management_events as e')->leftJoin('users as u', 'u.id', '=', 'e.actor_id')->where('product_id', $product)->orderByDesc('e.id')->limit(100)->get(['e.id', 'e.action', 'e.changes', 'e.created_at', 'u.name as actor_name'])->map(fn ($event): array => (array) $event)->all());
    }

    public function updateCampaign(Request $request, int $campaign): JsonResponse
    {
        abort_unless($request->user()->role === UserRole::SuperAdmin, 403);
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $row = ProductCampaign::findOrFail($campaign);
        $row->fill($data)->save();

        return $this->successResponseRaw($request, $row->toArray());
    }

    public function duplicate(Request $request, int $product): JsonResponse
    {
        $copy = app(CategoryHierarchyLock::class)->run(fn () => DB::transaction(function () use ($product, $request) {
            $source = Product::with(['variants', 'images'])->lockForUpdate()->findOrFail($product);
            $copy = $source->replicate(['code', 'slug', 'source', 'external_id', 'source_url', 'source_variant_groups', 'external_rating', 'external_review_count', 'brand_featured_sort_order', 'representative_variant_id']);
            $copy->code = null;
            $copy->name = $source->name.' (Bản sao)';
            $copy->slug = Str::slug($copy->name).'-'.strtolower((string) Str::ulid());
            $copy->status = 'draft';
            $copy->is_active = false;
            $copy->save();
            $map = [];
            foreach ($source->variants as $v) {
                $new = $v->replicate(['sku', 'barcode', 'source', 'external_id', 'source_url']);
                $new->product_id = $copy->id;
                $new->sku = 'PV'.strtoupper((string) Str::ulid());
                $new->barcode = null;
                $new->save();
                $map[$v->id] = $new->id;
            }
            foreach (ProductImage::where('product_id', $source->id)->get() as $image) {
                $new = $image->replicate();
                $new->product_id = $copy->id;
                $new->product_variant_id = $image->product_variant_id ? ($map[$image->product_variant_id] ?? null) : null;
                $new->save();
            }
            DB::table('product_management_events')->insert(['product_id' => $copy->id, 'actor_id' => $request->user()->id, 'action' => 'duplicated', 'changes' => json_encode(['source_product_id' => $source->id]), 'created_at' => now()]);

            return $copy;
        }));

        return $this->successResponseRaw($request, ['product_id' => $copy->id], 'Đã tạo bản nháp mới.');
    }
}
