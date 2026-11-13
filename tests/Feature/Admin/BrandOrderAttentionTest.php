<?php

use App\Enums\OrderStatus;
use App\Models\Brand;
use App\Models\Order;
use App\Models\OrderItem;
use App\Support\OrderBrandAttention;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function orderForBrandAttention(OrderStatus $status, Brand $affected, Brand $healthy): Order
{
    $order = new Order(['status' => $status]);
    $order->setRelation('items', new Collection([
        (new OrderItem)->forceFill(['id' => 101, 'brand_id' => $affected->id]),
        (new OrderItem)->forceFill(['id' => 102, 'brand_id' => $healthy->id]),
    ]));

    return $order;
}

test('only affected Brand snapshots require review in active mixed-brand orders', function (): void {
    $affected = Brand::query()->create(['name' => 'Hidden', 'slug' => 'hidden-brand', 'status' => 'hidden']);
    $healthy = Brand::query()->create(['name' => 'Healthy', 'slug' => 'healthy-brand']);
    $attention = app(OrderBrandAttention::class)->forOrder(orderForBrandAttention(OrderStatus::Processing, $affected, $healthy));

    expect($attention)->not->toBeNull()
        ->and($attention['affected_item_ids'])->toBe([101])
        ->and($attention['requires_review'])->toBeTrue()
        ->and($attention['customer_notice'])->toContain('đang được xem xét');
});

test('shipping order gets a notice without automatic review status or cancellation', function (): void {
    $affected = Brand::query()->create(['name' => 'Hidden', 'slug' => 'shipping-hidden-brand']);
    $healthy = Brand::query()->create(['name' => 'Healthy', 'slug' => 'shipping-healthy-brand']);
    $affected->delete();
    $attention = app(OrderBrandAttention::class)->forOrder(orderForBrandAttention(OrderStatus::Shipping, $affected, $healthy));

    expect($attention['affected_item_ids'])->toBe([101])
        ->and($attention['requires_review'])->toBeFalse()
        ->and($attention['customer_notice'])->toContain('không bị tự động hủy');
});

test('completed and healthy Brand orders remain untouched', function (): void {
    $first = Brand::query()->create(['name' => 'First', 'slug' => 'first-brand']);
    $second = Brand::query()->create(['name' => 'Second', 'slug' => 'second-brand']);
    $service = app(OrderBrandAttention::class);

    expect($service->forOrder(orderForBrandAttention(OrderStatus::Pending, $first, $second)))->toBeNull();
    $first->update(['status' => 'hidden']);
    expect($service->forOrder(orderForBrandAttention(OrderStatus::Delivered, $first, $second)))->toBeNull();
});
