<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Models\Brand;
use App\Models\Order;

final class OrderBrandAttention
{
    /** @return array{affected_item_ids: list<int>, requires_review: bool, customer_notice: string, admin_notice: string}|null */
    public function forOrder(Order $order): ?array
    {
        if (! in_array($order->status, [
            OrderStatus::Pending, OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Shipping,
        ], true)) {
            return null;
        }

        $brandIds = $order->items->pluck('brand_id')->filter()->unique()->values();
        if ($brandIds->isEmpty()) {
            return null;
        }

        $brands = Brand::withTrashed()->whereIn('id', $brandIds)->get()->keyBy('id');
        $affected = $order->items
            ->filter(function ($item) use ($brands): bool {
                if ($item->brand_id === null) {
                    return false;
                }

                $brand = $brands->get($item->brand_id);

                return $brand === null || $brand->trashed() || $brand->status !== Brand::STATUS_PUBLISHED;
            })
            ->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();

        if ($affected === []) {
            return null;
        }

        $shipping = $order->status === OrderStatus::Shipping;

        return [
            'affected_item_ids' => $affected,
            'requires_review' => ! $shipping,
            'customer_notice' => $shipping
                ? 'Thương hiệu của một phần đơn hàng đã tạm ngừng hoạt động. Đơn đang vận chuyển không bị tự động hủy; vui lòng liên hệ hỗ trợ nếu cần.'
                : 'Thương hiệu của một phần đơn hàng đã tạm ngừng hoạt động. Đơn đang được xem xét; khoản đã thanh toán đủ điều kiện sẽ được hoàn nếu việc hủy được phê duyệt.',
            'admin_notice' => $shipping
                ? 'Thương hiệu ngừng hoạt động khi đơn đang vận chuyển. Giữ nguyên vận đơn và rà soát các dòng hàng bị ảnh hưởng.'
                : 'Rà soát các dòng hàng thuộc thương hiệu ngừng hoạt động theo quy trình Orders/Refund hiện có; không tự hủy hoặc hoàn tiền.',
        ];
    }
}
