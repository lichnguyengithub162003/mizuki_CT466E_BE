<?php

namespace App\Services\Admin;

use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\CategoryHierarchyLock;
use App\Services\Media\MediaUrlResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ProductRegroupService
{
    private function intent(array $data): array
    {
        return ['action' => $data['action'], 'variant_id' => (int) $data['variant_id'],
            'target_product_id' => in_array($data['action'], ['merge', 'move'], true) ? (int) $data['target_product_id'] : null,
            'name' => $data['action'] === 'split' ? trim($data['name']) : null,
            'archive_source' => (bool) ($data['archive_source'] ?? false)];
    }

    public function preview(User $actor, int $sourceId, array $data): array
    {
        return $this->plan($actor, $sourceId, $this->intent($data), false);
    }

    private function rows(string $table, string $column, array $ids, bool $lock): array
    {
        $query = DB::table($table)->whereIn($column, $ids)->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->get()->map(fn ($row) => (array) $row)->all();
    }

    private function combination(?array $attributes): string
    {
        $attributes ??= [];
        ksort($attributes);
        $attributes = array_map(fn ($value) => is_scalar($value) ? trim((string) $value) : $value, $attributes);

        return json_encode($attributes, JSON_THROW_ON_ERROR);
    }

    private function plan(User $actor, int $sourceId, array $intent, bool $lock): array
    {
        $ids = array_values(array_unique(array_filter([$sourceId, $intent['target_product_id']])));
        sort($ids);
        $query = Product::whereIn('id', $ids)->orderBy('id');
        $products = ($lock ? $query->lockForUpdate() : $query)->get()->keyBy('id');
        $source = $products->get($sourceId);
        abort_if($source === null, 404);
        $target = $intent['target_product_id'] ? $products->get($intent['target_product_id']) : null;
        if ($intent['target_product_id']) {
            abort_if($target === null, 404);
        }
        $variantsQuery = ProductVariant::whereIn('product_id', $ids)->orderBy('id');
        $variants = ($lock ? $variantsQuery->lockForUpdate() : $variantsQuery)->get();
        $moving = $variants->firstWhere('id', $intent['variant_id']);
        abort_unless($moving && $moving->product_id === $sourceId, 404);
        $sourceVariants = $variants->where('product_id', $sourceId);
        $targetVariants = $target ? $variants->where('product_id', $target->id) : collect();
        $images = $this->rows('product_images', 'product_id', $ids, $lock);
        $dependencies = [];
        foreach (['branch_inventories', 'cart_items', 'order_items', 'pos_session_items'] as $table) {
            $dependencies[$table] = $this->rows($table, 'product_variant_id', [$moving->id], $lock);
        }
        $dependencies['pos_sessions'] = $this->rows('pos_sessions', 'id', array_column($dependencies['pos_session_items'], 'pos_session_id'), $lock);
        $dependencies['variant_reviews'] = $this->rows('reviews', 'product_variant_id', [$moving->id], $lock);
        foreach (['reviews', 'product_favorites', 'product_questions', 'product_campaign_items', 'brand_deletion_products'] as $table) {
            // The campaign pivot has no id column.
            if ($table === 'product_campaign_items') {
                $q = DB::table($table)->where('product_id', $sourceId)->orderBy('product_campaign_id');
                $dependencies[$table] = ($lock ? $q->lockForUpdate() : $q)->get()->map(fn ($row) => (array) $row)->all();
            } else {
                $dependencies[$table] = $this->rows($table, 'product_id', [$sourceId], $lock);
            }
        }
        $promotions = DB::table('promotions')->orderBy('id');
        $promotionRows = ($lock ? $promotions->lockForUpdate() : $promotions)->get();
        $scopedPromotions = $promotionRows->filter(function ($promotion): bool {
            foreach (['scope', 'rules'] as $field) {
                $scope = json_decode($promotion->$field ?? '{}', true) ?? [];
                if ($scope !== [] && array_diff(array_keys($scope), ['user_ids']) !== []) {
                    return true;
                }
            }

            return false;
        })->map(fn ($row) => (array) $row)->values()->all();
        $dependencies['retained_urls'] = $this->rows('product_regroup_aliases', 'source_product_id', [$sourceId], $lock);
        $dependencies['scoped_promotions'] = $scopedPromotions;
        $blockers = [];
        $representative = $intent['action'] === 'representative';
        $willArchive = ! $representative && $sourceVariants->count() === 1;
        if ($representative) {
            if (! $moving->is_active || $moving->price <= 0) {
                $blockers[] = 'Biến thể đại diện phải đang bán và có giá hợp lệ.';
            }
        } else {
            if ($intent['action'] === 'split' && $sourceVariants->count() < 2) {
                $blockers[] = 'Sản phẩm nguồn đã là sản phẩm đơn; không cần tách thêm.';
            }
            if ($intent['action'] === 'merge' && $sourceVariants->count() !== 1) {
                $blockers[] = 'Chuyển thành biến thể chỉ áp dụng cho sản phẩm đơn.';
            }
            if ($willArchive && $dependencies['retained_urls'] !== []) {
                $blockers[] = 'Nguồn đã có URL giữ cho nhóm trước; không thay đổi đích URL một cách ngầm định.';
            }
            if ($willArchive && ! $intent['archive_source']) {
                $blockers[] = 'Nguồn sẽ không còn biến thể. Cần xác nhận lưu trữ container nguồn.';
            }
            if ($target && $target->id === $sourceId) {
                $blockers[] = 'Sản phẩm đích phải khác sản phẩm nguồn.';
            }
            if (! $source->brand()->exists() || ! $source->category()->exists()) {
                $blockers[] = 'Nguồn cần thương hiệu và danh mục hợp lệ.';
            }
            if ($target && ($source->brand_id !== $target->brand_id || $source->category_id !== $target->category_id)) {
                $blockers[] = 'Chỉ chuyển giữa các sản phẩm cùng thương hiệu và danh mục chính.';
            }
            if ($target && (! $target->brand()->exists() || ! $target->category()->exists())) {
                $blockers[] = 'Đích có thương hiệu hoặc danh mục không còn hợp lệ.';
            }
            if ($target && $targetVariants->contains(fn ($v) => $this->combination($v->attributes) === $this->combination($moving->attributes))) {
                $blockers[] = 'Đích đã có tổ hợp thuộc tính này. Hãy chỉnh thuộc tính biến thể trước khi chuyển.';
            }
            if ($target?->is_active && $moving->is_active && $moving->price <= 0) {
                $blockers[] = 'Không thể đưa biến thể chưa có giá vào sản phẩm đang hiển thị.';
            }
            foreach ([$source, $target] as $product) {
                if ($product && ($product->external_id || $product->source_variant_groups || $product->source || $product->source_url)) {
                    $blockers[] = 'Sản phẩm có liên kết nhập liệu; chưa có contract bảo toàn mapping khi chuyển nhóm.';
                }
            }
            if ($moving->source || $moving->external_id) {
                $blockers[] = 'Biến thể có mapping nhập liệu chưa hỗ trợ chuyển nhóm an toàn.';
            }
            foreach (['variant_reviews' => 'đánh giá của biến thể', 'reviews' => 'đánh giá', 'product_favorites' => 'yêu thích', 'product_questions' => 'hỏi đáp', 'product_campaign_items' => 'chiến dịch', 'brand_deletion_products' => 'snapshot vòng đời thương hiệu'] as $table => $label) {
                if ($dependencies[$table] !== []) {
                    $blockers[] = 'Nguồn có '.$label.' gắn cấp sản phẩm; không tự chuyển quan hệ này.';
                }
            }
            if ($source->external_review_count > 0 || $source->external_rating > 0) {
                $blockers[] = 'Nguồn có thống kê đánh giá ngoài hệ thống chưa thể phân bổ.';
            }
            if ($source->is_featured || $source->brand_featured_sort_order !== null) {
                $blockers[] = 'Nguồn đang được chọn nổi bật; hãy xử lý vị trí này trước khi chuyển.';
            }
            if ($scopedPromotions !== []) {
                $blockers[] = 'Có voucher có điều kiện scope/rules chưa xác minh được tác động khi đổi Product; không tự thay đổi ưu đãi.';
            }
            if (collect($dependencies['pos_sessions'])->contains('status', 'open')) {
                $blockers[] = 'Biến thể đang nằm trong phiên POS mở. Cần xử lý phiên này trước khi chuyển nhóm.';
            }
            foreach ($dependencies['pos_session_items'] as $item) {
                if (empty($item['product_name']) || empty($item['variant_name']) || empty($item['sku'])) {
                    $blockers[] = 'Có dòng POS legacy thiếu snapshot danh tính; chưa thể chuyển an toàn.';
                    break;
                }
            }
            foreach ($dependencies['order_items'] as $item) {
                if (empty($item['product_name']) || empty($item['variant_name']) || empty($item['sku']) || empty($item['product_id'])) {
                    $blockers[] = 'Có dòng đơn hàng legacy thiếu snapshot danh tính; chưa thể chuyển an toàn.';
                    break;
                }
            }
            if ($source->representative_variant_id && ! $sourceVariants->contains('id', $source->representative_variant_id)) {
                $blockers[] = 'Đại diện nguồn không thuộc nhóm hiện tại. Cần kiểm tra dữ liệu.';
            }
        }
        $label = fn (Product $p) => ['id' => $p->id, 'code' => $p->code ?? 'PR'.$p->id, 'name' => $p->name, 'slug' => $p->slug, 'status' => $p->status ?? ($p->is_active ? 'published' : 'unpublished'), 'image_url' => app(MediaUrlResolver::class)->resolvePublic(collect($images)->firstWhere('product_id', $p->id)['image_url'] ?? null)];
        $variantLabel = fn ($v) => ['id' => $v->id, 'name' => $v->name, 'sku' => $v->sku, 'barcode' => $v->barcode, 'price' => $v->price, 'sale_price' => $v->sale_price, 'attributes' => $v->attributes ?? []];
        $remaining = $sourceVariants->reject(fn ($v) => $v->id === $moving->id);
        $plan = ['source' => $label($source), 'destination' => $target ? $label($target) : ($intent['action'] === 'split' ? ['id' => null, 'name' => $intent['name'], 'status' => 'draft'] : $label($source)),
            'variant' => $variantLabel($moving), 'resulting_variants' => ($representative ? $sourceVariants : $targetVariants->push($moving))->unique('id')->map($variantLabel)->values()->all(),
            'source_disposition' => $representative ? 'unchanged' : ($willArchive ? 'archived' : ($source->is_active && ! $remaining->contains('is_active', true) ? 'unpublished' : 'retained')),
            'dependencies' => array_map('count', $dependencies), 'blockers' => array_values(array_unique($blockers)), 'allowed' => $blockers === [],
            'preserved' => ['Variant ID, SKU, barcode, giá và tồn kho', 'Cart references và snapshot đơn hàng', 'Cloudinary canonical keys; không xóa asset'],
            'state_version' => hash('sha256', json_encode([$products->map->getAttributes()->all(), $variants->map->getAttributes()->all(), $images, $dependencies], JSON_THROW_ON_ERROR))];
        $plan['preview_hash'] = hash_hmac('sha256', json_encode([$actor->id, $sourceId, $intent, $plan], JSON_THROW_ON_ERROR), config('app.key'));

        return $plan;
    }

    public function execute(User $actor, int $sourceId, array $data): array
    {
        $intent = $this->intent($data);
        $intentHash = hash('sha256', json_encode([$sourceId, $intent], JSON_THROW_ON_ERROR));

        return app(CategoryHierarchyLock::class)->run(fn () => DB::transaction(function () use ($actor, $sourceId, $data, $intent, $intentHash): array {
            $existing = DB::table('product_regroup_operations')->where('id', $data['idempotency_key'])->lockForUpdate()->first();
            if ($existing) {
                abort_unless((int) $existing->actor_id === (int) $actor->id && hash_equals($existing->intent_hash, $intentHash), 409, 'Khóa thao tác đã dùng cho yêu cầu khác.');

                return json_decode($existing->result, true, 512, JSON_THROW_ON_ERROR);
            }
            $plan = $this->plan($actor, $sourceId, $intent, true);
            if (! $plan['allowed']) {
                throw ValidationException::withMessages(['operation' => $plan['blockers']]);
            }
            abort_unless(hash_equals($plan['preview_hash'], $data['preview_hash']), 409, 'Dữ liệu đã thay đổi sau preview. Vui lòng kiểm tra lại.');
            $source = Product::findOrFail($sourceId);
            $variant = ProductVariant::findOrFail($intent['variant_id']);
            if ($intent['action'] === 'representative') {
                $source->representative_variant_id = $variant->id;
                $source->save();
                $target = $source;
            } else {
                if ($intent['action'] === 'split') {
                    $target = $source->replicate(['code', 'slug', 'source', 'external_id', 'source_url', 'source_variant_groups', 'external_rating', 'external_review_count', 'brand_featured_sort_order', 'representative_variant_id']);
                    $target->code = null;
                    $target->name = $intent['name'];
                    $target->slug = Str::slug($target->name).'-'.strtolower((string) Str::ulid());
                    $target->status = 'draft';
                    $target->is_active = false;
                    $target->is_featured = false;
                    $target->save();
                    foreach (ProductImage::where('product_id', $source->id)->whereNull('product_variant_id')->get() as $image) {
                        $copy = $image->replicate();
                        $copy->product_id = $target->id;
                        $copy->save();
                    }
                } else {
                    $target = Product::findOrFail($intent['target_product_id']);
                }
                // Move associations only; never upload, overwrite or delete a provider object.
                $specific = ProductImage::where('product_id', $source->id)->where('product_variant_id', $variant->id)->get();
                if ($specific->isEmpty()) {
                    foreach ($source->images()->whereNull('product_variant_id')->get() as $image) {
                        $copy = $image->replicate();
                        $copy->product_id = $target->id;
                        $copy->product_variant_id = $variant->id;
                        $copy->is_primary = false;
                        $copy->save();
                    }
                } else {
                    foreach ($specific as $image) {
                        $image->product_id = $target->id;
                        $image->save();
                    }
                }
                $variant->product_id = $target->id;
                $variant->save();
                if ($intent['action'] === 'split') {
                    $target->representative_variant_id = $variant->is_active && $variant->price > 0 ? $variant->id : null;
                }
                $target->save();
                $remaining = $source->variants()->orderBy('sort_order')->orderBy('id')->get();
                if ($source->representative_variant_id === $variant->id) {
                    $source->representative_variant_id = $remaining->first(fn ($v) => $v->is_active && $v->price > 0)?->id;
                }
                if ($remaining->isEmpty()) {
                    $source->representative_variant_id = null;
                    $source->status = 'unpublished';
                    $source->is_active = false;
                    $source->save();
                    $source->delete();
                    DB::table('product_regroup_aliases')->insert(['source_product_id' => $source->id, 'slug' => $source->slug, 'product_variant_id' => $variant->id]);
                } else {
                    if ($source->is_active && ! $remaining->contains('is_active', true)) {
                        $source->status = 'unpublished';
                        $source->is_active = false;
                    }
                    $source->save();
                }
            }
            $result = ['operation_id' => $data['idempotency_key'], 'product_id' => $target->id, 'source_product_id' => $source->id, 'variant_id' => $variant->id, 'source_archived' => $source->trashed()];
            foreach (array_unique([$source->id, $target->id]) as $id) {
                DB::table('product_management_events')->insert(['product_id' => $id, 'actor_id' => $actor->id, 'action' => 'regroup_'.$intent['action'], 'changes' => json_encode($result), 'created_at' => now()]);
            }
            DB::table('product_regroup_operations')->insert(['id' => $data['idempotency_key'], 'actor_id' => $actor->id, 'intent_hash' => $intentHash, 'result' => json_encode($result), 'created_at' => now()]);

            return $result;
        }, 3));
    }
}
