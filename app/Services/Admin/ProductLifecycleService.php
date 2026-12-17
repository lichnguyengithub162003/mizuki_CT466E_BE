<?php

namespace App\Services\Admin;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\CategoryHierarchyLock;
use App\Support\ProductContentSanitizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProductLifecycleService
{
    public function __construct(private AdminPortalService $portal) {}

    public function save(User $actor, ?int $id, array $data): Product
    {
        return app(CategoryHierarchyLock::class)->run(fn () => DB::transaction(function () use ($actor, $id, $data): Product {
            $product = $id ? Product::query()->lockForUpdate()->findOrFail($id) : null;
            if (array_key_exists('description', $data) && ($product === null || $data['description'] !== $product->description)) {
                $data['description'] = app(ProductContentSanitizer::class)->sanitize($data['description']);
            }
            $before = $product?->getAttributes() ?? [];
            $combinations = [];
            $unchangedLegacyVariant = static function (array $variant) use ($product): bool {
                $existing = isset($variant['id']) ? $product?->variants->firstWhere('id', $variant['id']) : null;

                return $existing !== null && ($existing->attributes ?? []) == ($variant['attributes'] ?? []);
            };
            foreach ($data['variants'] ?? [] as $index => $variant) {
                $attributes = $variant['attributes'] ?? [];
                ksort($attributes);
                $key = json_encode($attributes);
                if (isset($combinations[$key]) && (! $unchangedLegacyVariant($variant) || ! $unchangedLegacyVariant($combinations[$key]))) {
                    throw ValidationException::withMessages(['variants.'.$index.'.attributes' => ['Tổ hợp thuộc tính bị trùng.']]);
                }
                $combinations[$key] = $variant;
            }
            $status = $data['status'] ?? ($product?->status ?? null);
            if ($status === 'draft' && ($data['is_active'] ?? false) && ! isset($data['status'])) {
                $status = 'published';
            }
            if ($status === 'published') {
                $errors = [];
                if (empty($data['name'] ?? $product?->name)) {
                    $errors['name'] = ['Vui lòng nhập tên sản phẩm.'];
                }
                foreach (['brand_id', 'category_id'] as $field) {
                    $referenceId = $data[$field] ?? $product?->$field;
                    $reference = $field === 'brand_id' ? Brand::query() : Category::query();
                    if (empty($referenceId) || ! $reference->whereKey($referenceId)->exists()) {
                        $errors[$field] = ['Vui lòng chọn thông tin hợp lệ trước khi xuất bản.'];
                    }
                }
                $variants = $data['variants'] ?? $product?->variants()->get()->toArray() ?? [];
                if (! count(array_filter($variants, fn ($v) => ($v['is_active'] ?? true) && ($v['price'] ?? 0) > 0))) {
                    $errors['variants'] = ['Cần ít nhất một biến thể đang bán với giá lớn hơn 0.'];
                }
                foreach ($variants as $index => $variant) {
                    if (($variant['is_active'] ?? true) && ($variant['price'] ?? 0) <= 0) {
                        $errors['variants.'.$index.'.price'] = ['Nhập giá lớn hơn 0 cho biến thể đang bán.'];
                    }
                }
                $images = $data['images'] ?? $product?->images()->get()->toArray() ?? [];
                if (! count(array_filter($images, fn ($image) => empty($image['product_variant_id']) && ! isset($image['variant_index']) && (! empty($image['image_url']) || ! empty($image['upload_token']))))) {
                    $errors['images'] = ['Cần ảnh đại diện sản phẩm trước khi xuất bản.'];
                }
                if ($errors) {
                    throw ValidationException::withMessages($errors);
                }
            }
            if ($status !== null) {
                $data['status'] = $status;
                $data['is_active'] = $status === 'published';
            }
            $saved = $id ? $this->portal->updateProduct($actor, $id, $data) : $this->portal->createProduct($actor, $data);
            if ($saved->representative_variant_id && ! $saved->variants->contains(fn ($variant) => $variant->id === $saved->representative_variant_id && $variant->is_active && $variant->price > 0)) {
                $saved->representative_variant_id = $saved->variants->first(fn ($variant) => $variant->is_active && $variant->price > 0)?->id;
                $saved->save();
            }
            DB::table('product_management_events')->insert(['product_id' => $saved->id, 'actor_id' => $actor->id, 'action' => $id ? 'updated' : 'created', 'changes' => json_encode(['status' => $saved->status, 'fields' => array_values(array_diff(array_keys(array_diff_assoc($saved->getAttributes(), $before)), ['updated_at', 'created_at'])), 'variant_ids' => array_column($data['variants'] ?? [], 'id')]), 'created_at' => now()]);

            return $saved;
        }));
    }

    public function transition(User $actor, int $id, string $action): Product
    {
        // Publishing takes the hierarchy lock before any product row lock, just like save().
        if (in_array($action, ['publish', 'unpublish'], true)) {
            return $this->save($actor, $id, ['status' => $action === 'publish' ? 'published' : 'unpublished']);
        }

        return DB::transaction(function () use ($actor, $id, $action): Product {
            $product = Product::withTrashed()->lockForUpdate()->findOrFail($id);
            if ($action === 'restore') {
                abort_unless($product->trashed(), 409);
                $product->status = 'unpublished';
                $product->is_active = false;
                $product->restore();
            } elseif ($action === 'archive') {
                abort_if($product->trashed(), 409);
                $product->status = 'unpublished';
                $product->is_active = false;
                $product->save();
                $product->delete();
            } else {
                abort(422);
            }
            DB::table('product_management_events')->insert(['product_id' => $id, 'actor_id' => $actor->id, 'action' => $action, 'created_at' => now()]);

            return $product;
        });
    }
}
