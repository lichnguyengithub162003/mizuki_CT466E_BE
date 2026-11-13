<?php

namespace App\Repositories;

use App\Models\Cart;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @extends BaseRepository<Cart>
 */
class CartRepository extends BaseRepository
{
    public function __construct(Cart $model)
    {
        parent::__construct($model);
    }

    public function getOrCreateForUser(int $userId): Cart
    {
        /** @var Cart $cart */
        $cart = $this->query()->firstOrCreate(['user_id' => $userId]);

        return $cart;
    }

    public function lockForCheckout(int $userId): Cart
    {
        $this->query()->firstOrCreate(['user_id' => $userId]);

        /** @var Cart $cart */
        $cart = $this->query()
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->firstOrFail();
        $cart->items()->lockForUpdate()->get();

        return $cart;
    }

    public function clearAfterCheckout(Cart $cart): void
    {
        $cart->items()->delete();
        $this->query()->whereKey($cart->id)->update(['promotion_id' => null]);
    }

    public function updateBranch(Cart $cart, int $branchId): Cart
    {
        $cart->fill(['branch_id' => $branchId])->save();

        return $cart->refresh();
    }

    public function updatePromotion(Cart $cart, ?int $promotionId): Cart
    {
        $this->query()
            ->whereKey($cart->id)
            ->update(['promotion_id' => $promotionId]);

        return $cart->refresh();
    }

    public function loadDetails(Cart $cart): Cart
    {
        return $cart->load([
            'branch:id,name,address,ghn_district_id,ghn_ward_code,is_active',
            'promotion:id,code,name,discount_type,discount_value,max_discount_amount,minimum_order_amount',
            'items' => fn (Builder|HasMany $itemQuery): Builder|HasMany => $itemQuery->orderBy('id'),
            'items.productVariant.product' => fn ($query) => $query->withTrashed()
                ->select('id', 'brand_id', 'name', 'slug', 'is_active', 'availability_changed_at', 'deleted_at', 'updated_at'),
            'items.productVariant.product.brand' => fn ($query) => $query->withTrashed()
                ->select('id', 'name', 'slug', 'status', 'is_active', 'availability_changed_at', 'deleted_at'),
            'items.productVariant.product.images' => fn (Builder|HasMany $imageQuery): Builder|HasMany => $imageQuery
                ->where('is_primary', true)
                ->orderBy('sort_order'),
            'items.productVariant.inventories' => fn (Builder|HasMany $inventoryQuery): Builder|HasMany => $inventoryQuery
                ->whereHas('branch', fn (Builder $branchQuery): Builder => $branchQuery->where('is_active', true)),
        ]);
    }
}
