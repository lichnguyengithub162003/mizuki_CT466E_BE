<?php

namespace App\Services\Admin;

use App\Enums\OrderStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BrandLifecycleService
{
    /** @return array{products: int, pending_orders: int, shipping_orders: int} */
    public function deletePreview(int $id): ?array
    {
        if (! Brand::query()->whereKey($id)->exists()) {
            return null;
        }

        $orders = OrderItem::query()->where('brand_id', $id)
            ->whereHas('order', fn ($query) => $query->whereIn('status', [
                OrderStatus::Pending->value, OrderStatus::Confirmed->value,
                OrderStatus::Processing->value, OrderStatus::Shipping->value,
            ]))->with('order:id,status')->get()->pluck('order')->filter()->unique('id');

        return [
            'products' => Product::query()->where('brand_id', $id)->count(),
            'pending_orders' => $orders->filter(fn ($order) => $order->status !== OrderStatus::Shipping)->count(),
            'shipping_orders' => $orders->filter(fn ($order) => $order->status === OrderStatus::Shipping)->count(),
        ];
    }

    /** @return LengthAwarePaginator<int, Brand> */
    public function trash(array $filters): LengthAwarePaginator
    {
        return Brand::onlyTrashed()->withCount('products')
            ->addSelect(['deletion_mode' => DB::table('brand_deletion_batches')->select('mode')
                ->whereColumn('brand_deletion_batches.brand_id', 'brands.id')->orderByDesc('id')->limit(1)])
            ->addSelect(['deleted_product_count' => DB::table('brand_deletion_batches')->select('affected_product_count')
                ->whereColumn('brand_deletion_batches.brand_id', 'brands.id')->orderByDesc('id')->limit(1)])
            ->when(filled($filters['search'] ?? null), function ($query) use ($filters): void {
                $term = '%'.trim((string) $filters['search']).'%';
                $query->where(fn ($query) => $query->where('name', 'like', $term)->orWhere('slug', 'like', $term));
            })->orderByDesc('deleted_at')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 20));
    }

    /** @return array{id: int, deleted_product_count: int}|null */
    public function delete(User $actor, int $id, string $mode, ?string $confirmName): ?array
    {
        return DB::transaction(function () use ($actor, $id, $mode, $confirmName): ?array {
            $brand = Brand::query()->lockForUpdate()->find($id);
            if ($brand === null) {
                return null;
            }
            if ($mode === 'brand_and_products' && $confirmName !== $brand->name) {
                throw ValidationException::withMessages(['confirm_name' => ['Tên thương hiệu xác nhận không khớp.']]);
            }

            $products = Product::query()->where('brand_id', $id)->orderBy('id')->lockForUpdate()->get();
            $batchId = DB::table('brand_deletion_batches')->insertGetId([
                'brand_id' => $id, 'actor_id' => $actor->id, 'mode' => $mode,
                'affected_product_count' => $products->count(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $deleted = 0;
            if ($mode === 'brand_and_products') {
                foreach ($products as $product) {
                    $product->delete();
                    DB::table('brand_deletion_products')->insert([
                        'batch_id' => $batchId, 'product_id' => $product->id,
                        'deleted_at' => $product->deleted_at,
                    ]);
                    $deleted++;
                }
            }

            if ($brand->availability_changed_at === null) {
                $brand->availability_changed_at = now();
                $brand->save();
            }
            $brand->delete();
            $this->record($brand, $actor, 'deleted', ['mode' => $mode, 'deleted_product_count' => $deleted]);

            return ['id' => $id, 'deleted_product_count' => $deleted];
        });
    }

    /** @return array{brand: Brand, restored_product_count: int}|null */
    public function restore(User $actor, int $id, bool $restoreProducts): ?array
    {
        return DB::transaction(function () use ($actor, $id, $restoreProducts): ?array {
            $brand = Brand::onlyTrashed()->lockForUpdate()->find($id);
            if ($brand === null) {
                return null;
            }

            $batch = DB::table('brand_deletion_batches')->where('brand_id', $id)->orderByDesc('id')->first();
            $restored = 0;
            if ($restoreProducts && $batch?->mode === 'brand_and_products') {
                $snapshots = DB::table('brand_deletion_products')->where('batch_id', $batch->id)->orderBy('product_id')->get();
                foreach ($snapshots as $snapshot) {
                    $product = Product::onlyTrashed()->where('brand_id', $id)->lockForUpdate()->find($snapshot->product_id);
                    if ($product === null || $product->deleted_at?->toDateTimeString() !== $snapshot->deleted_at
                        || ! Category::query()->whereKey($product->category_id)->exists()) {
                        continue;
                    }
                    $product->restore();
                    $restored++;
                }
            }

            $brand->restore();
            if ($brand->status === Brand::STATUS_PUBLISHED) {
                $brand->availability_changed_at = null;
                $brand->save();
            }
            $this->record($brand, $actor, 'restored', ['restored_product_count' => $restored]);

            return ['brand' => $brand->refresh()->loadCount('products'), 'restored_product_count' => $restored];
        });
    }

    /** @param array<string, mixed> $changes */
    public function record(Brand $brand, User $actor, string $action, array $changes = []): void
    {
        DB::table('brand_events')->insert([
            'brand_id' => $brand->id, 'actor_id' => $actor->id, 'action' => $action,
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
