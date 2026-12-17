<?php

namespace App\Services\Admin;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use App\Repositories\AdminPortalRepository;
use App\Services\BaseService;
use App\Services\CategoryHierarchyLock;
use App\Services\Media\MediaKeyGenerator;
use App\Services\Media\MediaUrlResolver;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class AdminPortalService extends BaseService
{
    public function __construct(
        private readonly AdminPortalRepository $repository,
        private readonly AdminMediaService $media,
        private readonly MediaKeyGenerator $mediaKeys,
        private readonly MediaUrlResolver $mediaUrls,
        private readonly CategoryHierarchyLock $categoryHierarchyLock,
    ) {}

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function dashboard(User $actor, array $filters): array
    {
        return $this->repository->dashboard($actor, $filters);
    }

    /** @param array<string, mixed> $filters */
    public function customers(User $actor, array $filters): LengthAwarePaginator
    {
        return $this->repository->customers($actor, $filters);
    }

    public function customer(User $actor, int $id): ?User
    {
        return $this->repository->customer($actor, $id);
    }

    /**
     * @param array<string, mixed> $layout
     * @param array<string, mixed> $mediaChanges
     * @return array<string, mixed>|null
     */
    public function saveBrandStorefrontDraft(User $actor, int $brandId, array $layout, array $mediaChanges): ?array
    {
        foreach (['desktop_banner_upload_token', 'mobile_banner_upload_token', 'supporting_image_upload_token'] as $field) {
            if (isset($mediaChanges[$field])) {
                $this->media->assertConsumableTokens($actor, [(string) $mediaChanges[$field]]);
            }
        }

        return $this->mediaMutation(function (array &$promotions) use ($actor, $brandId, $layout, $mediaChanges): ?array {
            $brand = Brand::query()->whereKey($brandId)->lockForUpdate()->first();
            if ($brand === null) {
                return null;
            }

            $base = $brand->storefront_draft ?? $brand->storefront_published ?? [];
            $assets = $base['assets'] ?? [];
            foreach ([
                'desktop_banner' => 'brandBanner',
                'mobile_banner' => 'brandMobileBanner',
                'supporting_image' => 'brandSupportingImage',
            ] as $key => $generator) {
                $tokenField = $key.'_upload_token';
                $removeField = 'remove_'.$key;
                if (isset($mediaChanges[$tokenField])) {
                    $assets[$key] = $this->media->promoteOwned(
                        $actor,
                        (string) $mediaChanges[$tokenField],
                        fn ($upload): string => $this->mediaKeys->{$generator}($brand->id, $upload->extension),
                        $promotions,
                    );
                } elseif ($mediaChanges[$removeField] ?? false) {
                    $assets[$key] = null;
                }
            }
            $draft = [...$layout, 'assets' => $assets];
            $brand->storefront_draft = $draft;
            $brand->save();

            return $draft;
        });
    }

    /** @param array<string, mixed> $filters */
    public function products(array $filters): LengthAwarePaginator
    {
        return $this->repository->products($filters);
    }

    public function product(int $id): ?Product
    {
        return $this->repository->product($id);
    }

    /** @param array<string, mixed> $data */
    public function createProduct(User $actor, array $data): Product
    {
        $this->validateProductVariants($data);

        return $this->withCategoryHierarchyLock(fn (): Product => $this->saveProductWithMedia($actor, null, $data));
    }

    /** @param array<string, mixed> $data */
    public function updateProduct(User $actor, int $id, array $data): ?Product
    {
        $product = $this->repository->product($id);
        if ($product === null) {
            return null;
        }
        $this->validateProductVariants($data, $product);

        if (array_key_exists('category_id', $data)) {
            return $this->withCategoryHierarchyLock(fn (): Product => $this->saveProductWithMedia($actor, $product, $data));
        }

        return $this->saveProductWithMedia($actor, $product, $data);
    }

    /** @param array<string, mixed> $filters */
    public function categories(array $filters): LengthAwarePaginator
    {
        return $this->repository->categories($filters);
    }

    /** @param array<string, mixed> $filters */
    public function trashedCategories(array $filters): LengthAwarePaginator
    {
        $query = Category::onlyTrashed()->with('deletedFromParent:id,name,slug,deleted_at');
        if (filled($filters['search'] ?? null)) {
            $term = '%'.trim((string) $filters['search']).'%';
            $query->where(fn ($query) => $query->where('name', 'like', $term)->orWhere('slug', 'like', $term));
        }

        return $query->orderByDesc('deleted_at')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 100));
    }

    public function category(int $id): ?Category
    {
        return $this->repository->category($id);
    }

    /** @param array<string, mixed> $data */
    public function createCategory(User $actor, array $data): Category
    {
        $existingIds = $data['attach_existing_child_ids'] ?? [];
        $newChildren = $data['new_children'] ?? [];
        unset($data['attach_existing_child_ids'], $data['new_children']);

        try {
            return $this->withCategoryHierarchyLock(function () use ($actor, $data, $existingIds, $newChildren): Category {
                if ($existingIds === [] && $newChildren === []) {
                    return $this->saveCategoryWithMedia($actor, null, $data);
                }

                return $this->createCategoryWithChildren($actor, $data, $existingIds, $newChildren);
            });
        } catch (QueryException $exception) {
            $message = $exception->getMessage();
            if (in_array((int) ($exception->errorInfo[1] ?? 0), [19, 1062], true)
                && (str_contains($message, 'categories.slug') || str_contains($message, 'categories_slug_unique'))) {
                throw ValidationException::withMessages(['slug' => ['Slug danh mục đã tồn tại.']]);
            }

            throw $exception;
        }
    }

    /** @param array<string, mixed> $data */
    public function updateCategory(User $actor, int $id, array $data): ?Category
    {
        return $this->withCategoryHierarchyLock(function () use ($actor, $id, $data): ?Category {
            $category = $this->repository->category($id);
            if ($category === null) {
                return null;
            }

            return $this->saveCategoryWithMedia($actor, $category, $data);
        });
    }

    /**
     * Soft-delete a Category after promoting its direct children.
     *
     * @return bool|null True when deleted, false when a direct Product blocks deletion, null when missing.
     */
    public function deleteCategory(int $id): ?bool
    {
        return $this->withCategoryHierarchyLock(fn (): ?bool => DB::transaction(function () use ($id): ?bool {
            $category = Category::query()->lockForUpdate()->find($id);
            if ($category === null) {
                return null;
            }

            if (Product::query()->where('category_id', $id)->lockForUpdate()->first(['id']) !== null) {
                return false;
            }

            $category->forceFill([
                'deleted_from_parent_id' => $category->parent_id,
                'delete_snapshot_captured' => true,
            ])->save();

            $children = Category::query()->where('parent_id', $id)->orderBy('id')->lockForUpdate()->get();
            foreach ($children as $child) {
                $child->parent_id = $category->parent_id;
                $child->save();
            }

            $category->delete();

            return true;
        }));
    }

    public function restoreCategory(int $id): ?Category
    {
        return $this->withCategoryHierarchyLock(fn (): ?Category => DB::transaction(function () use ($id): ?Category {
            $category = Category::onlyTrashed()->lockForUpdate()->find($id);
            if ($category === null) {
                return null;
            }
            if (! $category->delete_snapshot_captured) {
                throw new ConflictHttpException('Danh mục thiếu thông tin cha lúc xóa. Cần chọn vị trí khôi phục trong quy trình riêng.');
            }

            $parentId = $category->deleted_from_parent_id;
            if ($parentId !== null && Category::query()->lockForUpdate()->find($parentId, ['id']) === null) {
                throw new ConflictHttpException('Danh mục cha ban đầu không còn khả dụng để khôi phục.');
            }

            try {
                $this->assertCategoryHierarchyWithinThreeLevels($category, ['parent_id' => $parentId], false);
            } catch (ValidationException $exception) {
                throw new ConflictHttpException('Không thể khôi phục danh mục vì quan hệ cây không hợp lệ hoặc vượt quá 3 cấp.', $exception);
            }

            $category->parent_id = $parentId;
            $category->restore();

            return $this->repository->category($id) ?? $category->refresh();
        }));
    }

    /** @param array<string, mixed> $filters */
    public function brands(array $filters): LengthAwarePaginator
    {
        return $this->repository->brands($filters);
    }

    public function brand(int $id): ?Brand
    {
        return $this->repository->brand($id);
    }

    /** @param array<string, mixed> $data */
    public function createBrand(User $actor, array $data): Brand
    {
        return $this->saveBrandWithMedia($actor, null, $data);
    }

    /** @param array<string, mixed> $data */
    public function updateBrand(User $actor, int $id, array $data): ?Brand
    {
        $brand = $this->repository->brand($id);

        return $brand === null ? null : $this->saveBrandWithMedia($actor, $brand, $data);
    }

    /** @param array<string, mixed> $filters */
    public function inventory(User $actor, array $filters): LengthAwarePaginator
    {
        return $this->repository->inventory($actor, $filters);
    }

    public function inventoryTransactions(User $actor, int $id, int $perPage): ?LengthAwarePaginator
    {
        return $this->repository->inventoryTransactions($actor, $id, $perPage);
    }

    /** @param array<string, mixed> $data */
    public function adjustInventory(User $actor, int $id, array $data): mixed
    {
        return $this->repository->adjustInventory($actor, $id, $data);
    }

    /** @param array<string, mixed> $filters */
    public function branches(User $actor, array $filters): LengthAwarePaginator
    {
        return $this->repository->branches($actor, $filters);
    }

    public function branch(User $actor, int $id): ?Branch
    {
        return $this->repository->branch($actor, $id);
    }

    /** @param array<string, mixed> $data */
    public function updateBranch(User $actor, int $id, array $data): ?Branch
    {
        $branch = $this->repository->branch($actor, $id);

        return $branch === null ? null : $this->repository->updateBranch($branch, $data);
    }

    /** @param array<string, mixed> $filters */
    public function staff(User $actor, array $filters): LengthAwarePaginator
    {
        return $this->repository->staff($actor, $filters);
    }

    public function staffMember(User $actor, int $id): ?User
    {
        return $this->repository->staffMember($actor, $id);
    }

    /** @param array<string, mixed> $data */
    public function createStaff(User $actor, array $data): User
    {
        $this->authorizeStaffData($actor, $data);

        return $this->saveStaffWithMedia($actor, null, $data);
    }

    /** @param array<string, mixed> $data */
    public function updateStaff(User $actor, int $id, array $data): ?User
    {
        $staff = $this->repository->staffMember($actor, $id);
        if ($staff === null) {
            return null;
        }
        $effective = [
            'role' => $data['role'] ?? $staff->role->value,
            'branch_id' => array_key_exists('branch_id', $data) ? $data['branch_id'] : $staff->branch_id,
        ];
        $this->authorizeStaffData($actor, $effective);

        return $this->saveStaffWithMedia($actor, $staff, $data);
    }

    /** @param array<string, mixed> $filters */
    public function reviews(User $actor, array $filters): LengthAwarePaginator
    {
        return $this->repository->reviews($actor, $filters);
    }

    public function review(User $actor, int $id): ?Review
    {
        return $this->repository->review($actor, $id);
    }

    /** @param array<string, mixed> $data */
    public function moderateReview(User $actor, int $id, array $data): ?Review
    {
        $review = $this->repository->review($actor, $id);

        return $review === null ? null : $this->repository->moderateReview($review, $actor, $data);
    }

    /** @param array<string, mixed> $data */
    private function authorizeStaffData(User $actor, array &$data): void
    {
        $role = UserRole::from((string) $data['role']);
        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;

        if ($actor->role === UserRole::BranchManager) {
            if (! in_array($role, [UserRole::Cashier, UserRole::SalesStaff, UserRole::Technician], true)) {
                throw ValidationException::withMessages(['role' => ['Quản lý chi nhánh chỉ có thể quản lý nhân viên thông thường']]);
            }
            if ($branchId !== null && $branchId !== $actor->branch_id) {
                throw ValidationException::withMessages(['branch_id' => ['Quản lý chi nhánh chỉ có thể quản lý nhân viên trong chi nhánh của mình']]);
            }
            $data['branch_id'] = $actor->branch_id;
            $branchId = $actor->branch_id;
        }

        if ($role === UserRole::SuperAdmin) {
            $data['branch_id'] = null;
        } elseif ($branchId === null) {
            throw ValidationException::withMessages(['branch_id' => ['Nhân viên phải được gán vào một chi nhánh']]);
        }
    }

    /** @param array<string, mixed> $data */
    private function saveProductWithMedia(User $actor, ?Product $product, array $data): Product
    {
        $images = $data['images'] ?? null;
        $tokens = [];

        if (is_array($images)) {
            foreach ($images as $index => $image) {
                if (isset($image['upload_token'])) {
                    $tokens[] = (string) $image['upload_token'];
                } else {
                    $this->media->assertLegacyReference($image['image_url'] ?? null, "images.{$index}.image_url");
                }
            }
        }

        $this->media->assertConsumableTokens($actor, $tokens);
        $oldReferences = is_array($images) && $product !== null
            ? $product->images->pluck('image_url')->all()
            : [];

        return $this->mediaMutation(
            function (array &$promotions) use ($actor, $product, $data, $images): Product {
                if (isset($data['category_id'])
                    && Category::query()->whereKey($data['category_id'])->lockForUpdate()->first(['id']) === null) {
                    throw ValidationException::withMessages(['category_id' => ['Danh mục không tồn tại hoặc đã bị xóa.']]);
                }

                $baseData = $data;
                unset($baseData['images']);
                $saved = $this->repository->saveProduct($product, $baseData);

                if (! is_array($images)) {
                    return $saved;
                }

                $resolved = [];

                foreach ($images as $index => $image) {
                    $variantId = $this->resolveProductImageVariantId($saved, $data, $image);

                    if (isset($image['upload_token'])) {
                        $token = (string) $image['upload_token'];
                        $image['image_url'] = $this->media->promoteOwned(
                            $actor,
                            $token,
                            fn ($upload): string => $variantId === null
                                ? $this->mediaKeys->productGallery($saved->id, $upload->extension)
                                : $this->mediaKeys->productVariant($saved->id, $variantId, $upload->extension),
                            $promotions,
                        );
                    } elseif (isset($image['id'])) {
                        $existingImage = $product?->images->firstWhere('id', (int) $image['id']);

                        if ($existingImage === null) {
                            throw ValidationException::withMessages([
                                "images.{$index}.id" => ['Ảnh không thuộc sản phẩm này.'],
                            ]);
                        }

                        $image['image_url'] = $existingImage->image_url;
                    }

                    if (isset($image['reuse_image_index'])) {
                        $reference = $resolved[(int) $image['reuse_image_index']] ?? null;
                        if ($reference === null) {
                            throw ValidationException::withMessages(['images' => ['Chỉ có thể dùng lại ảnh đã xử lý trước đó trong cùng lần lưu.']]);
                        }
                        $image['image_url'] = $reference['image_url'];
                    }
                    unset($image['id'], $image['upload_token'], $image['variant_index'], $image['reuse_image_index']);
                    $image['product_variant_id'] = $variantId;
                    $resolved[$index] = $image;
                }

                return $this->repository->saveProduct($saved, ['images' => $resolved]);
            },
            $oldReferences,
        );
    }

    /**
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $image
     */
    private function resolveProductImageVariantId(Product $product, array $requestData, array $image): ?int
    {
        if (isset($image['variant_index'])) {
            $variantIndex = (int) $image['variant_index'];
            $variantData = $requestData['variants'][$variantIndex] ?? null;

            if (! is_array($variantData)) {
                throw ValidationException::withMessages([
                    'images' => ['Ảnh biến thể tham chiếu biến thể không hợp lệ.'],
                ]);
            }

            if (isset($variantData['id'])) {
                return (int) $variantData['id'];
            }

            $variant = $product->variants->firstWhere('sku', $variantData['sku'] ?? null);

            if ($variant === null) {
                throw ValidationException::withMessages([
                    'images' => ['Ảnh biến thể tham chiếu biến thể không hợp lệ.'],
                ]);
            }

            return $variant->id;
        }

        if (isset($image['product_variant_id']) && ! $product->variants->contains('id', (int) $image['product_variant_id'])) {
            throw ValidationException::withMessages(['images' => ['Ảnh biến thể không thuộc sản phẩm này.']]);
        }

        return isset($image['product_variant_id']) ? (int) $image['product_variant_id'] : null;
    }

    /** @param array<string, mixed> $data */
    private function saveBrandWithMedia(User $actor, ?Brand $brand, array $data): Brand
    {
        $this->validateSingleMediaInput($actor, $data, 'logo_upload_token', 'logo_url');
        $this->validateSingleMediaInput($actor, $data, 'banner_upload_token', 'banner_image');
        $this->validateSingleMediaInput($actor, $data, 'mobile_banner_upload_token', 'mobile_banner_image');
        $this->validateSingleMediaInput($actor, $data, 'supporting_upload_token', 'supporting_image');
        $data = $this->normalizeCurrentReferences($brand, $data, [
            'logo_upload_token' => 'logo_url',
            'banner_upload_token' => 'banner_image',
            'mobile_banner_upload_token' => 'mobile_banner_image',
            'supporting_upload_token' => 'supporting_image',
        ]);
        $oldReferences = $brand === null ? [] : $this->changedOldReferences($brand, $data, [
            'logo_upload_token' => 'logo_url',
            'banner_upload_token' => 'banner_image',
            'mobile_banner_upload_token' => 'mobile_banner_image',
            'supporting_upload_token' => 'supporting_image',
        ]);

        return $this->mediaMutation(function (array &$promotions) use ($actor, $brand, $data): Brand {
            $baseData = $this->withoutTokenBackedFields($data, [
                'logo_upload_token' => 'logo_url',
                'banner_upload_token' => 'banner_image',
                'mobile_banner_upload_token' => 'mobile_banner_image',
                'supporting_upload_token' => 'supporting_image',
            ]);
            $saved = $this->repository->saveBrand($brand, $baseData);
            $updates = [];

            if (isset($data['logo_upload_token'])) {
                $updates['logo_url'] = $this->media->promoteOwned(
                    $actor,
                    (string) $data['logo_upload_token'],
                    fn ($upload): string => $this->mediaKeys->brandLogo($saved->id, $upload->extension),
                    $promotions,
                );
            }
            if (isset($data['banner_upload_token'])) {
                $updates['banner_image'] = $this->media->promoteOwned(
                    $actor,
                    (string) $data['banner_upload_token'],
                    fn ($upload): string => $this->mediaKeys->brandBanner($saved->id, $upload->extension),
                    $promotions,
                );
            }
            if (isset($data['mobile_banner_upload_token'])) {
                $updates['mobile_banner_image'] = $this->media->promoteOwned(
                    $actor,
                    (string) $data['mobile_banner_upload_token'],
                    fn ($upload): string => $this->mediaKeys->brandMobileBanner($saved->id, $upload->extension),
                    $promotions,
                );
            }
            if (isset($data['supporting_upload_token'])) {
                $updates['supporting_image'] = $this->media->promoteOwned(
                    $actor,
                    (string) $data['supporting_upload_token'],
                    fn ($upload): string => $this->mediaKeys->brandSupportingImage($saved->id, $upload->extension),
                    $promotions,
                );
            }

            return $updates === [] ? $saved : $this->repository->saveBrand($saved, $updates);
        }, $oldReferences);
    }

    /** @param array<string, mixed> $data */
    private function saveCategoryWithMedia(User $actor, ?Category $category, array $data): Category
    {
        $data = $this->prepareCategoryData($actor, $category, $data);
        $oldReferences = $category === null ? [] : $this->changedOldReferences($category, $data, [
            'image_upload_token' => 'image_url',
        ]);

        return $this->mediaMutation(
            fn (array &$promotions): Category => $this->persistCategoryWithinMutation($actor, $category, $data, $promotions),
            $oldReferences,
        );
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function prepareCategoryData(User $actor, ?Category $category, array $data): array
    {
        if (array_key_exists('status', $data)) {
            $data['is_active'] = $data['status'] === Category::STATUS_PUBLISHED;
        } elseif (array_key_exists('is_active', $data)) {
            $data['is_active'] = (bool) $data['is_active'];
            $data['status'] = $data['is_active'] ? Category::STATUS_PUBLISHED : Category::STATUS_HIDDEN;
        }

        $this->validateSingleMediaInput($actor, $data, 'image_upload_token', 'image_url');
        $data = $this->normalizeCurrentReferences($category, $data, [
            'image_upload_token' => 'image_url',
        ]);

        return $data;
    }

    /** @param array<string, mixed> $data @param array<int, array{upload_id: int, final_key: string}> $promotions */
    private function persistCategoryWithinMutation(User $actor, ?Category $category, array $data, array &$promotions): Category
    {
        $this->assertCategoryHierarchyWithinThreeLevels($category, $data);
        $baseData = $this->withoutTokenBackedFields($data, ['image_upload_token' => 'image_url']);
        $saved = $this->repository->saveCategory($category, $baseData);

        if (! isset($data['image_upload_token'])) {
            return $saved;
        }

        $key = $this->media->promoteOwned(
            $actor,
            (string) $data['image_upload_token'],
            fn ($upload): string => $this->mediaKeys->category($saved->id, $upload->extension),
            $promotions,
        );

        return $this->repository->saveCategory($saved, ['image_url' => $key]);
    }

    /** @param array<string, mixed> $data @param array<int, int> $existingIds @param array<int, array<string, mixed>> $newChildren */
    private function createCategoryWithChildren(User $actor, array $data, array $existingIds, array $newChildren): Category
    {
        $data = $this->prepareCategoryData($actor, null, $data);
        $newChildren = array_map(fn (array $child): array => $this->prepareCategoryData($actor, null, $child), $newChildren);
        $tokens = array_filter(array_merge(
            [$data['image_upload_token'] ?? null],
            array_column($newChildren, 'image_upload_token'),
        ));
        if (count($tokens) !== count(array_unique($tokens))) {
            throw ValidationException::withMessages(['new_children' => ['Mỗi ảnh chỉ được dùng cho một danh mục.']]);
        }

        return $this->mediaMutation(function (array &$promotions) use ($actor, $data, $existingIds, $newChildren): Category {
            $existing = Category::query()->whereIn('id', $existingIds)->get()->keyBy('id');
            if ($existing->count() !== count($existingIds)) {
                throw ValidationException::withMessages(['attach_existing_child_ids' => ['Danh mục con không tồn tại hoặc đã bị xóa.']]);
            }
            foreach ($existing as $child) {
                $ancestorId = $child->parent_id;
                $visited = [$child->id => true];
                while ($ancestorId !== null) {
                    if (isset($visited[$ancestorId]) || $existing->has($ancestorId)) {
                        throw ValidationException::withMessages(['attach_existing_child_ids' => ['Danh sách danh mục con có quan hệ cha con hoặc chu trình.']]);
                    }
                    $visited[$ancestorId] = true;
                    $ancestor = Category::query()->find($ancestorId, ['id', 'parent_id']);
                    if ($ancestor === null) {
                        throw ValidationException::withMessages(['attach_existing_child_ids' => ['Quan hệ cha của danh mục con không hợp lệ.']]);
                    }
                    $ancestorId = $ancestor->parent_id;
                }
            }

            $created = $this->persistCategoryWithinMutation($actor, null, $data, $promotions);
            foreach ($existing as $child) {
                $this->assertCategoryHierarchyWithinThreeLevels($child, ['parent_id' => $created->id]);
            }
            foreach ($newChildren as $childData) {
                $this->assertCategoryHierarchyWithinThreeLevels(null, ['parent_id' => $created->id]);
            }

            foreach ($existing as $child) {
                $this->repository->saveCategory($child, ['parent_id' => $created->id]);
            }
            foreach ($newChildren as $childData) {
                $childData['parent_id'] = $created->id;
                $this->persistCategoryWithinMutation($actor, null, $childData, $promotions);
            }

            return $this->repository->category($created->id) ?? $created->refresh();
        });
    }

    /** @param array<string, mixed> $data */
    private function assertCategoryHierarchyWithinThreeLevels(?Category $category, array $data, bool $includeTrashedChildren = true): void
    {
        $parentId = array_key_exists('parent_id', $data) ? $data['parent_id'] : $category?->parent_id;
        $parentDepth = 0;
        $seen = $category === null ? [] : [$category->id => true];

        while ($parentId !== null) {
            if (isset($seen[$parentId])) {
                throw ValidationException::withMessages(['parent_id' => ['Danh mục cha tạo thành quan hệ vòng.']]);
            }
            $seen[$parentId] = true;
            $parent = Category::query()->find((int) $parentId, ['id', 'parent_id']);
            if ($parent === null) {
                throw ValidationException::withMessages(['parent_id' => ['Danh mục cha không tồn tại hoặc đã bị xóa.']]);
            }
            $parentDepth++;
            $parentId = $parent->parent_id;
        }

        $subtreeHeight = 1;
        if ($category !== null) {
            $frontier = [$category->id];
            $visited = [$category->id => true];
            while ($frontier !== [] && $parentDepth + $subtreeHeight <= 3) {
                $children = ($includeTrashedChildren ? Category::withTrashed() : Category::query())
                    ->whereIn('parent_id', $frontier)->get(['id']);
                $frontier = [];
                foreach ($children as $child) {
                    if (isset($visited[$child->id])) {
                        throw ValidationException::withMessages(['parent_id' => ['Danh mục cha tạo thành quan hệ vòng.']]);
                    }
                    $visited[$child->id] = true;
                    $frontier[] = $child->id;
                }
                if ($frontier !== []) {
                    $subtreeHeight++;
                }
            }
        }

        if ($parentDepth + $subtreeHeight > 3) {
            throw ValidationException::withMessages(['parent_id' => ['Cây danh mục chỉ được tối đa 3 cấp.']]);
        }
    }

    /** @template T @param Closure(): T $callback @return T */
    private function withCategoryHierarchyLock(Closure $callback): mixed
    {
        return $this->categoryHierarchyLock->run($callback);
    }

    /** @param array<string, mixed> $data */
    private function saveCustomerWithMedia(User $actor, ?User $customer, array $data): User
    {
        $this->validateSingleMediaInput($actor, $data, 'avatar_upload_token', 'avatar');
        $data = $this->normalizeCurrentReferences($customer, $data, [
            'avatar_upload_token' => 'avatar',
        ]);
        $oldReferences = $customer === null ? [] : $this->changedOldReferences($customer, $data, [
            'avatar_upload_token' => 'avatar',
        ]);

        return $this->mediaMutation(function (array &$promotions) use ($actor, $customer, $data): User {
            $baseData = $this->withoutTokenBackedFields($data, ['avatar_upload_token' => 'avatar']);
            $saved = $this->repository->saveCustomer($actor, $customer, $baseData);

            if (! isset($data['avatar_upload_token'])) {
                return $saved;
            }

            $key = $this->media->promoteOwned(
                $actor,
                (string) $data['avatar_upload_token'],
                fn ($upload): string => $this->mediaKeys->avatar($saved->id, $upload->extension),
                $promotions,
            );

            return $this->repository->saveCustomer($actor, $saved, ['avatar' => $key]);
        }, $oldReferences);
    }

    /** @param array<string, mixed> $data */
    private function saveStaffWithMedia(User $actor, ?User $staff, array $data): User
    {
        $this->validateSingleMediaInput($actor, $data, 'avatar_upload_token', 'avatar');
        $data = $this->normalizeCurrentReferences($staff, $data, [
            'avatar_upload_token' => 'avatar',
        ]);
        $oldReferences = $staff === null ? [] : $this->changedOldReferences($staff, $data, [
            'avatar_upload_token' => 'avatar',
        ]);

        return $this->mediaMutation(function (array &$promotions) use ($actor, $staff, $data): User {
            $baseData = $this->withoutTokenBackedFields($data, ['avatar_upload_token' => 'avatar']);
            $saved = $this->repository->saveStaff($staff, $baseData);

            if (! isset($data['avatar_upload_token'])) {
                return $saved;
            }

            $key = $this->media->promoteOwned(
                $actor,
                (string) $data['avatar_upload_token'],
                fn ($upload): string => $this->mediaKeys->avatar($saved->id, $upload->extension),
                $promotions,
            );

            return $this->repository->saveStaff($saved, ['avatar' => $key]);
        }, $oldReferences);
    }

    /** @param array<string, mixed> $data */
    private function validateSingleMediaInput(User $actor, array $data, string $tokenField, string $legacyField): void
    {
        if (isset($data[$tokenField])) {
            $this->media->assertConsumableTokens($actor, [(string) $data[$tokenField]]);

            return;
        }

        if (array_key_exists($legacyField, $data)) {
            $this->media->assertLegacyReference($data[$legacyField], $legacyField);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $mapping
     * @return array<string, mixed>
     */
    private function withoutTokenBackedFields(array $data, array $mapping): array
    {
        foreach ($mapping as $tokenField => $valueField) {
            $hasToken = isset($data[$tokenField]);
            unset($data[$tokenField]);

            if ($hasToken) {
                unset($data[$valueField]);
            }
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $mapping
     * @return array<int, string|null>
     */
    private function changedOldReferences(object $entity, array $data, array $mapping): array
    {
        $references = [];

        foreach ($mapping as $tokenField => $valueField) {
            if (array_key_exists($tokenField, $data) || array_key_exists($valueField, $data)) {
                $references[] = $entity->{$valueField};
            }
        }

        return $references;
    }

    /**
     * Preserve a canonical key when the unchanged frontend sends back the URL
     * that the API previously resolved for that key.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $mapping
     * @return array<string, mixed>
     */
    private function normalizeCurrentReferences(?object $entity, array $data, array $mapping): array
    {
        if ($entity === null) {
            return $data;
        }

        foreach ($mapping as $tokenField => $valueField) {
            if (isset($data[$tokenField]) || ! isset($data[$valueField])) {
                continue;
            }

            $current = $entity->{$valueField};

            if (is_string($current)
                && (str_starts_with($current, 'public/') || str_starts_with($current, 'cloudinary:'))
                && $this->mediaUrls->resolvePublic($current) === $data[$valueField]) {
                $data[$valueField] = $current;
            }
        }

        return $data;
    }

    /**
     * @template T
     *
     * @param  Closure(array<int, array{upload_id: int, final_key: string}>): T  $callback
     * @param  array<int, string|null>  $oldReferences
     * @return T
     */
    private function mediaMutation(Closure $callback, array $oldReferences = []): mixed
    {
        $promotions = [];

        try {
            $result = DB::transaction(function () use ($callback, &$promotions) {
                return $callback($promotions);
            }, 1);
        } catch (Throwable $exception) {
            $this->media->compensateFailedPromotions($promotions);

            throw $exception;
        }

        $this->media->cleanupPromotedStaging($promotions);
        $this->media->cleanupReplaced($oldReferences);

        return $result;
    }

    /** @param array<string, mixed> $data */
    private function validateProductVariants(array $data, ?Product $product = null): void
    {
        if (! isset($data['variants']) || ! is_array($data['variants'])) {
            return;
        }
        $errors = [];
        foreach ($data['variants'] as $index => $variant) {
            $variantId = isset($variant['id']) ? (int) $variant['id'] : null;
            if ($variantId !== null && ($product === null || ! $product->variants->contains('id', $variantId))) {
                $errors["variants.{$index}.id"][] = 'Biến thể không thuộc sản phẩm';
            }
            $validator = Validator::make($variant, [
                'sku' => ['required', 'unique:product_variants,sku,'.($variantId ?? 'NULL')],
                'barcode' => ['nullable', 'unique:product_variants,barcode,'.($variantId ?? 'NULL')],
            ]);
            foreach ($validator->errors()->toArray() as $field => $messages) {
                $errors["variants.{$index}.{$field}"] = $messages;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
