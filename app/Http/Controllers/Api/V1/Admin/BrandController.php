<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Admin\BrandDeleteRequest;
use App\Http\Requests\Admin\BrandListRequest;
use App\Http\Requests\Admin\BrandMutationRequest;
use App\Http\Resources\Admin\BrandResource;
use App\Http\Resources\Catalog\BrandResource as CatalogBrandResource;
use App\Models\Brand;
use App\Models\Product;
use App\Models\Promotion;
use App\Services\Admin\AdminPortalService;
use App\Services\Admin\BrandLifecycleService;
use App\Services\BrandService;
use App\Services\Media\MediaUrlResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class BrandController extends BaseController
{
    public function __construct(
        private readonly AdminPortalService $portal,
        private readonly BrandLifecycleService $lifecycle,
        private readonly MediaUrlResolver $mediaUrls,
        private readonly BrandService $brands,
    ) {}

    public function index(BrandListRequest $request): JsonResponse
    {
        $items = $this->portal->brands($request->validated());

        return $this->paginatedResponse($request, BrandResource::collection($items), $items, 'Lấy danh sách thương hiệu thành công!');
    }

    public function originCountries(Request $request): JsonResponse
    {
        $countries = Brand::query()->whereNotNull('origin_country')->where('origin_country', '<>', '')
            ->distinct()->orderBy('origin_country')->pluck('origin_country')->all();

        return $this->successResponseRaw($request, $countries, 'Lấy xuất xứ thương hiệu thành công!');
    }

    public function store(BrandMutationRequest $request): JsonResponse
    {
        $brand = $this->portal->createBrand($request->user(), $request->validated());
        $this->lifecycle->record($brand, $request->user(), 'created');

        return $this->successResponse($request, new BrandResource($brand), 'Tạo thương hiệu thành công!', 201);
    }

    public function show(Request $request, int $brand): JsonResponse
    {
        $item = $this->portal->brand($brand);

        return $item === null ? $this->errorResponse('Không tìm thấy thương hiệu', 404) : $this->successResponse($request, new BrandResource($item), 'Lấy thương hiệu thành công!');
    }

    public function update(BrandMutationRequest $request, int $brand): JsonResponse
    {
        $item = $this->portal->updateBrand($request->user(), $brand, $request->validated());
        if ($item === null) {
            return $this->errorResponse('Không tìm thấy thương hiệu', 404);
        }
        $this->lifecycle->record($item, $request->user(), 'updated', ['fields' => array_keys($request->validated())]);

        return $this->successResponse($request, new BrandResource($item), 'Cập nhật thương hiệu thành công!');
    }

    public function deletePreview(Request $request, int $brand): JsonResponse
    {
        $preview = $this->lifecycle->deletePreview($brand);

        return $preview === null ? $this->errorResponse('Không tìm thấy thương hiệu', 404)
            : $this->successResponseRaw($request, $preview, 'Xem tác động xóa thương hiệu thành công!');
    }

    public function destroy(BrandDeleteRequest $request, int $brand): JsonResponse
    {
        $data = $request->validated();
        $result = $this->lifecycle->delete($request->user(), $brand, $data['mode'], $data['confirm_name'] ?? null);

        return $result === null ? $this->errorResponse('Không tìm thấy thương hiệu', 404)
            : $this->successResponseRaw($request, $result, 'Đã đưa thương hiệu vào thùng rác.');
    }

    public function trash(Request $request): JsonResponse
    {
        $filters = Validator::make($request->query(), [
            'search' => ['sometimes', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();
        $items = $this->lifecycle->trash($filters);

        return $this->paginatedResponse($request, BrandResource::collection($items), $items, 'Lấy thùng rác thương hiệu thành công!');
    }

    public function restore(Request $request, int $brand): JsonResponse
    {
        $data = Validator::make($request->all(), ['restore_products' => ['sometimes', 'boolean']])->validate();
        $result = $this->lifecycle->restore($request->user(), $brand, (bool) ($data['restore_products'] ?? false));

        return $result === null ? $this->errorResponse('Không tìm thấy thương hiệu đã xóa', 404)
            : $this->successResponseRaw($request, [
                'brand' => (new BrandResource($result['brand']))->resolve($request),
                'restored_product_count' => $result['restored_product_count'],
            ], 'Khôi phục thương hiệu thành công!');
    }

    public function events(Request $request, int $brand): JsonResponse
    {
        if (! DB::table('brands')->where('id', $brand)->exists()) {
            return $this->errorResponse('Không tìm thấy thương hiệu', 404);
        }

        $filters = Validator::make($request->query(), [
            'action' => ['sometimes', 'string', 'max:48'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();
        $events = DB::table('brand_events')
            ->leftJoin('users', 'users.id', '=', 'brand_events.actor_id')
            ->where('brand_events.brand_id', $brand)
            ->when(isset($filters['action']), fn ($query) => $query->where('brand_events.action', $filters['action']))
            ->select('brand_events.id', 'brand_events.action', 'brand_events.changes', 'brand_events.created_at', 'brand_events.actor_id', 'users.name as actor_name')
            ->orderByDesc('brand_events.created_at')->orderByDesc('brand_events.id')
            ->paginate((int) ($filters['per_page'] ?? 20));

        return $this->successResponseRaw($request, [
            'items' => $events->through(fn ($event): array => [
                'id' => $event->id,
                'action' => $event->action,
                'changes' => json_decode($event->changes ?? '{}', true),
                'created_at' => $event->created_at,
                'actor' => $event->actor_id === null ? null : [
                    'id' => $event->actor_id,
                    'name' => $event->actor_name,
                ],
            ])->items(),
            'pagination' => [
                'current_page' => $events->currentPage(),
                'last_page' => $events->lastPage(),
                'per_page' => $events->perPage(),
                'total' => $events->total(),
            ],
        ], 'Lấy lịch sử thương hiệu thành công!');
    }

    public function featuredProduct(Request $request, int $brand, int $product): JsonResponse
    {
        $data = Validator::make($request->all(), ['featured' => ['required', 'boolean']])->validate();
        $result = DB::transaction(function () use ($request, $brand, $product, $data): ?array {
            $brandRecord = Brand::query()->whereKey($brand)->lockForUpdate()->first();
            if ($brandRecord === null) {
                return null;
            }
            $item = Product::query()->where('brand_id', $brand)->whereKey($product)->lockForUpdate()->first();
            if ($item === null) {
                return null;
            }

            $previous = $item->brand_featured_sort_order;
            if ($data['featured'] && $previous === null) {
                $item->brand_featured_sort_order = (int) Product::query()
                    ->where('brand_id', $brand)->max('brand_featured_sort_order') + 1;
            } elseif (! $data['featured']) {
                $item->brand_featured_sort_order = null;
            }
            if ($item->isDirty('brand_featured_sort_order')) {
                $item->save();
                $this->lifecycle->record($brandRecord, $request->user(), 'featured_product_changed', [
                    'product_id' => $product,
                    'featured' => $item->brand_featured_sort_order !== null,
                ]);
            }

            return ['product_id' => $product, 'brand_featured_sort_order' => $item->brand_featured_sort_order];
        });

        return $result === null ? $this->errorResponse('Không tìm thấy sản phẩm trong thương hiệu', 404)
            : $this->successResponseRaw($request, $result, 'Cập nhật sản phẩm nổi bật thành công!');
    }

    public function storefront(Request $request, int $brand): JsonResponse
    {
        $filters = Validator::make($request->query(), ['config_only' => ['sometimes', 'boolean']])->validate();
        $item = Brand::query()->find($brand);
        if ($item === null) {
            return $this->errorResponse('Không tìm thấy thương hiệu', 404);
        }
        $content = ! empty($filters['config_only']) ? ['featured_products' => [], 'promotions' => []]
            : (new CatalogBrandResource($this->brands->loadStorefrontContent($item)))->resolve($request);

        return $this->successResponseRaw($request, [
            'published' => $this->presentStorefront($item->storefront_published),
            'draft' => $this->presentStorefront($item->storefront_draft),
            'featured_products' => $content['featured_products'],
            'promotions' => $content['promotions'],
        ], 'Lấy thiết kế gian hàng thành công!');
    }

    public function saveStorefrontDraft(Request $request, int $brand): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'preset' => ['required', 'in:editorial,gallery'],
            'intro' => ['nullable', 'string', 'max:1200'],
            'sections' => ['required', 'array', 'min:1', 'max:3'],
            'sections.*' => ['required', 'string', 'distinct', 'in:story,featured,vouchers'],
            'desktop_banner_upload_token' => ['sometimes', 'uuid'],
            'mobile_banner_upload_token' => ['sometimes', 'uuid'],
            'supporting_image_upload_token' => ['sometimes', 'uuid'],
            'remove_desktop_banner' => ['sometimes', 'boolean'],
            'remove_mobile_banner' => ['sometimes', 'boolean'],
            'remove_supporting_image' => ['sometimes', 'boolean'],
        ])->validate();
        $layout = array_intersect_key($data, array_flip(['preset', 'intro', 'sections']));
        $draft = $this->portal->saveBrandStorefrontDraft($request->user(), $brand, $layout, $data);
        if ($draft === null) {
            return $this->errorResponse('Không tìm thấy thương hiệu', 404);
        }
        $item = Brand::query()->findOrFail($brand);
        $this->lifecycle->record($item, $request->user(), 'storefront_draft_saved', ['preset' => $data['preset']]);

        return $this->successResponseRaw($request, ['draft' => $this->presentStorefront($draft)], 'Đã lưu bản nháp gian hàng.');
    }

    public function publishStorefront(Request $request, int $brand): JsonResponse
    {
        $published = DB::transaction(function () use ($request, $brand): ?array {
            $item = Brand::query()->whereKey($brand)->lockForUpdate()->first();
            if ($item === null) {
                return null;
            }
            if ($item->storefront_draft === null) {
                return [];
            }

            $item->storefront_published = $item->storefront_draft;
            $item->storefront_draft = null;
            $item->save();
            $this->lifecycle->record($item, $request->user(), 'storefront_published', ['preset' => $item->storefront_published['preset']]);

            return $item->storefront_published;
        });

        if ($published === null) {
            return $this->errorResponse('Không tìm thấy thương hiệu', 404);
        }
        if ($published === []) {
            return $this->errorResponse('Chưa có bản nháp để xuất bản', 409);
        }

        return $this->successResponseRaw($request, ['published' => $this->presentStorefront($published)], 'Đã xuất bản gian hàng.');
    }

    public function discardStorefrontDraft(Request $request, int $brand): JsonResponse
    {
        $item = Brand::query()->find($brand);
        if ($item === null) {
            return $this->errorResponse('Không tìm thấy thương hiệu', 404);
        }
        $item->storefront_draft = null;
        $item->save();
        $this->lifecycle->record($item, $request->user(), 'storefront_draft_discarded');

        return $this->successResponseRaw($request, ['draft' => null], 'Đã bỏ bản nháp gian hàng.');
    }

    public function promotions(Request $request, int $brand): JsonResponse
    {
        if (! Brand::query()->whereKey($brand)->exists()) {
            return $this->errorResponse('Không tìm thấy thương hiệu', 404);
        }
        $filters = Validator::make($request->query(), [
            'search' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', 'in:scheduled,active,expired,paused'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();
        $now = now();
        $query = Promotion::query()->whereHas('brands', fn ($query) => $query->whereKey($brand))
            ->withCount('usages')
            ->with(['brands' => fn ($query) => $query->whereKey($brand)]);
        if (filled($filters['search'] ?? null)) {
            $term = '%'.trim($filters['search']).'%';
            $query->where(fn ($query) => $query->where('name', 'like', $term)->orWhere('code', 'like', $term));
        }
        switch ($filters['status'] ?? null) {
            case 'paused':
                $query->where('is_active', false);
                break;
            case 'scheduled':
                $query->where('is_active', true)->where('starts_at', '>', $now);
                break;
            case 'expired':
                $query->where('is_active', true)->whereNotNull('ends_at')->where('ends_at', '<', $now);
                break;
            case 'active':
                $query->where('is_active', true)->where('starts_at', '<=', $now)
                    ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $now));
                break;
        }
        $items = $query->orderByDesc('starts_at')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 15));

        return $this->successResponseRaw($request, [
            'items' => $items->getCollection()->map(fn (Promotion $item): array => [
                'id' => $item->id,
                'name' => $item->name,
                'code' => $item->code,
                'discount_type' => $item->discount_type,
                'discount_value' => $item->discount_value,
                'starts_at' => $item->starts_at?->toISOString(),
                'ends_at' => $item->ends_at?->toISOString(),
                'usage_count' => (int) $item->usages_count,
                'status' => ! $item->is_active ? 'paused'
                    : ($item->starts_at->isFuture() ? 'scheduled'
                        : ($item->ends_at?->isPast() ? 'expired' : 'active')),
                'show_on_storefront' => (bool) $item->brands->first()?->pivot?->show_on_storefront,
            ])->values()->all(),
            'pagination' => [
                'current_page' => $items->currentPage(), 'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(), 'total' => $items->total(),
            ],
        ], 'Lấy ưu đãi thương hiệu thành công!');
    }

    public function promotionOptions(Request $request): JsonResponse
    {
        $filters = Validator::make($request->query(), [
            'search' => ['sometimes', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ])->validate();
        $search = trim((string) ($filters['search'] ?? ''));
        $items = Promotion::query()
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")))
            ->orderBy('name')->orderBy('id')->paginate(15);

        return $this->successResponseRaw($request, [
            'items' => $items->through(fn ($item): array => [
                'id' => $item->id, 'name' => $item->name, 'code' => $item->code,
                'is_active' => (bool) $item->is_active,
            ])->items(),
            'pagination' => [
                'current_page' => $items->currentPage(), 'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(), 'total' => $items->total(),
            ],
        ], 'Lấy ưu đãi có sẵn thành công!');
    }

    public function associatePromotion(Request $request, int $brand, int $promotion): JsonResponse
    {
        $data = Validator::make($request->all(), ['show_on_storefront' => ['sometimes', 'boolean']])->validate();
        $item = Brand::query()->find($brand);
        $campaign = Promotion::query()->find($promotion);
        if ($item === null || $campaign === null) {
            return $this->errorResponse('Không tìm thấy thương hiệu hoặc ưu đãi', 404);
        }
        $visible = (bool) ($data['show_on_storefront'] ?? false);
        if ($visible && ($campaign->applies_to !== 'order' || ! empty($campaign->scope['user_ids'] ?? [])
            || $campaign->branches()->exists())) {
            return $this->errorResponse('Ưu đãi giới hạn không thể công khai trên gian hàng', 422);
        }
        $item->promotions()->syncWithoutDetaching([$campaign->id => ['show_on_storefront' => $visible]]);
        $this->lifecycle->record($item, $request->user(), 'promotion_associated', [
            'promotion_id' => $campaign->id, 'show_on_storefront' => $visible,
        ]);

        return $this->successResponseRaw($request, ['promotion_id' => $campaign->id], 'Đã liên kết ưu đãi thương hiệu.');
    }

    public function dissociatePromotion(Request $request, int $brand, int $promotion): JsonResponse
    {
        $item = Brand::query()->find($brand);
        if ($item === null) {
            return $this->errorResponse('Không tìm thấy thương hiệu', 404);
        }
        $item->promotions()->detach($promotion);
        $this->lifecycle->record($item, $request->user(), 'promotion_dissociated', ['promotion_id' => $promotion]);

        return $this->successResponseRaw($request, ['promotion_id' => $promotion], 'Đã bỏ liên kết ưu đãi.');
    }

    /** @param array<string, mixed>|null $config @return array<string, mixed>|null */
    private function presentStorefront(?array $config): ?array
    {
        if ($config === null) {
            return null;
        }
        if (isset($config['assets']) && is_array($config['assets'])) {
            foreach ($config['assets'] as $key => $reference) {
                $config['assets'][$key] = $this->mediaUrls->resolvePublic($reference);
            }
        }

        return $config;
    }
}
