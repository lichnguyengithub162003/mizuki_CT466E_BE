<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\BranchInventory;
use App\Models\Brand;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PosSession;
use App\Models\PosSessionItem;
use App\Models\Product;
use App\Models\ProductCampaign;
use App\Models\ProductFavorite;
use App\Models\ProductImage;
use App\Models\ProductQuestion;
use App\Models\ProductVariant;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../../Support/PortalStaffSession.php';
uses(RefreshDatabase::class);
beforeEach(function () {
    $this->admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    actingAsPortalUser($this, $this->admin);
    $this->brand = Brand::create(['name' => 'Synthetic regroup brand', 'slug' => 'synthetic-regroup-brand', 'status' => 'published']);
    $this->category = Category::create(['name' => 'Synthetic regroup category', 'slug' => 'synthetic-regroup-category']);
});
function regroupProduct(object $test, array $attributes = []): Product
{
    return Product::create([...['name' => 'QA regroup', 'slug' => 'qa-regroup-'.strtolower((string) Str::ulid()), 'brand_id' => $test->brand->id, 'category_id' => $test->category->id, 'status' => 'published', 'is_featured' => false], ...$attributes]);
}
function regroupVariant(Product $product, string $size): ProductVariant
{
    return ProductVariant::create(['product_id' => $product->id, 'name' => $size, 'attributes' => ['size' => $size], 'sku' => 'QA-'.Str::ulid(), 'barcode' => 'BAR-'.Str::ulid(), 'price' => 100000, 'sale_price' => 90000, 'weight' => 50, 'is_active' => true]);
}
function regroupPlan(object $test, Product $source, ProductVariant $variant, ?Product $target = null, string $action = 'move', array $extra = []): array
{
    $intent = ['action' => $action, 'variant_id' => $variant->id, ...($target ? ['target_product_id' => $target->id] : []), ...$extra];
    $preview = $test->postJson('/api/v1/admin/products/'.$source->id.'/regroup/preview', $intent)->assertOk()->json('data');

    return [$intent, $preview];
}
function regroupRun(object $test, Product $source, array $intent, array $preview, ?string $key = null)
{
    return $test->postJson('/api/v1/admin/products/'.$source->id.'/regroup', [...$intent, 'preview_hash' => $preview['preview_hash'], 'idempotency_key' => $key ?? (string) Str::uuid()]);
}

test('merge preserves sellable identity stock carts complete order snapshots and old URL', function () {
    $source = regroupProduct($this);
    $target = regroupProduct($this);
    $variant = regroupVariant($source, 'S');
    regroupVariant($target, 'M');
    $image = ProductImage::create(['product_id' => $source->id, 'product_variant_id' => $variant->id, 'image_url' => 'https://example.test/s.png', 'is_primary' => true]);
    $customer = User::factory()->create();
    $branch = Branch::create(['code' => 'REGROUP-QA', 'name' => 'Synthetic branch', 'phone' => '02923888888', 'address' => 'QA', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    $stock = BranchInventory::create(['branch_id' => $branch->id, 'product_variant_id' => $variant->id, 'quantity' => 10, 'reserved_quantity' => 2, 'reorder_level' => 1]);
    $cart = Cart::create(['user_id' => $customer->id]);
    $item = CartItem::create(['cart_id' => $cart->id, 'product_variant_id' => $variant->id, 'quantity' => 2]);
    $order = Order::create(['order_number' => 'QA-ORDER-'.Str::ulid(), 'user_id' => $customer->id, 'branch_id' => $branch->id, 'payment_method' => PaymentMethod::Cash, 'status' => OrderStatus::Delivered, 'subtotal' => 180000, 'total_amount' => 180000]);
    $history = OrderItem::create(['order_id' => $order->id, 'product_id' => $source->id, 'product_variant_id' => $variant->id, 'product_slug' => $source->slug, 'product_name' => 'Historical product', 'variant_name' => 'Historical S', 'sku' => $variant->sku, 'unit_price' => 90000, 'quantity' => 2, 'line_total' => 180000]);
    $before = [$variant->refresh()->getAttributes(), $stock->refresh()->getAttributes(), $item->refresh()->getAttributes(), $history->refresh()->getAttributes(), $order->refresh()->getAttributes()];
    [$intent,$preview] = regroupPlan($this, $source, $variant, $target, 'merge', ['archive_source' => true]);
    expect($preview['allowed'])->toBeTrue();
    expect($preview['dependencies']['order_items'])->toBe(1);
    $key = (string) Str::uuid();
    $result = regroupRun($this, $source, $intent, $preview, $key)->assertOk()->assertJsonPath('data.source_archived', true)->json('data');
    expect($variant->fresh()->only(['id', 'sku', 'barcode', 'price', 'sale_price']))->toBe($variant->only(['id', 'sku', 'barcode', 'price', 'sale_price']));
    expect($variant->fresh()->product_id)->toBe($target->id);
    expect($stock->fresh()->getAttributes())->toBe($before[1]);
    expect($item->fresh()->getAttributes())->toBe($before[2]);
    expect($history->fresh()->getAttributes())->toBe($before[3]);
    expect($order->fresh()->getAttributes())->toBe($before[4]);
    expect($image->fresh()->product_id)->toBe($target->id);
    expect($image->fresh()->image_url)->toBe('https://example.test/s.png');
    expect($source->fresh()->trashed())->toBeTrue();
    regroupRun($this, $source, $intent, $preview, $key)->assertOk()->assertJsonPath('data.operation_id', $result['operation_id']);
    expect(DB::table('product_regroup_operations')->count())->toBe(1);
    $this->getJson('/api/v1/products/'.$source->slug)->assertOk()->assertJsonPath('data.product.id', $target->id)->assertJsonPath('data.default_variant_id', $variant->id);
    $this->getJson('/api/v1/products/'.$source->slug.'/reviews')->assertOk();
});

test('move retains a nonempty source and preserves the destination representative', function () {
    $source = regroupProduct($this);
    $target = regroupProduct($this);
    $moving = regroupVariant($source, 'S');
    $remaining = regroupVariant($source, 'L');
    $default = regroupVariant($target, 'M');
    $target->representative_variant_id = $default->id;
    $target->save();
    $source->representative_variant_id = $moving->id;
    $source->save();
    [$intent,$preview] = regroupPlan($this, $source, $moving, $target);
    regroupRun($this, $source, $intent, $preview)->assertOk()->assertJsonPath('data.source_archived', false);
    expect($source->fresh()->representative_variant_id)->toBe($remaining->id);
    expect($target->fresh()->representative_variant_id)->toBe($default->id);
    expect(Product::find($source->id))->not->toBeNull();
});

test('split creates a private independent product with shared canonical media and stable variant identity', function () {
    $source = regroupProduct($this);
    $moving = regroupVariant($source, 'S');
    regroupVariant($source, 'M');
    config()->set('media.cloudinary_url', 'cloudinary://key:secret@demo-cloud');
    $keys = [];
    foreach (['gallery', 'description'] as $role) {
        $keys[$role] = 'cloudinary:mizuki/products/'.$source->id.'/gallery/'.Str::uuid();
        ProductImage::create(['product_id' => $source->id, 'image_url' => $keys[$role], 'role' => $role, 'is_primary' => $role === 'gallery']);
    }
    [$intent,$preview] = regroupPlan($this, $source, $moving, null, 'split', ['name' => 'QA independent']);
    $id = regroupRun($this, $source, $intent, $preview)->assertOk()->json('data.product_id');
    $new = Product::findOrFail($id);
    expect($new->status)->toBe('draft');
    expect($new->code)->not->toBe($source->code);
    expect($moving->fresh()->id)->toBe($moving->id);
    expect($moving->fresh()->sku)->toBe($moving->sku);
    expect($moving->fresh()->product_id)->toBe($id);
    expect(ProductImage::where('product_id', $source->id)->count())->toBe(2);
    expect(ProductImage::where('product_id', $id)->where('role', 'description')->value('image_url'))->toBe($keys['description']);
    expect(ProductImage::where('product_id', $id)->where('product_variant_id', $moving->id)->value('image_url'))->toBe($keys['gallery']);
    $this->getJson('/api/v1/products/'.$new->slug)->assertNotFound();
});

test('representative affects canonical card and detail without rewriting prices or identity', function () {
    $source = regroupProduct($this);
    $first = regroupVariant($source, 'S');
    $chosen = regroupVariant($source, 'M');
    $chosen->update(['price' => 200000, 'sale_price' => null]);
    [$intent,$preview] = regroupPlan($this, $source, $chosen, null, 'representative');
    regroupRun($this, $source, $intent, $preview)->assertOk();
    $this->getJson('/api/v1/products')->assertOk()->assertJsonPath('data.0.default_variant.id', $chosen->id)->assertJsonPath('data.0.price', 200000);
    $this->getJson('/api/v1/products/'.$source->slug)->assertOk()->assertJsonPath('data.default_variant_id', $chosen->id)->assertJsonPath('data.variants.0.id', $chosen->id);
    expect($first->fresh()->sale_price)->toBe(90000);
    expect($chosen->fresh()->price)->toBe(200000);
});

test('preview is revalidated when stock or variants change and cannot be forged', function () {
    $source = regroupProduct($this);
    $target = regroupProduct($this);
    $moving = regroupVariant($source, 'S');
    regroupVariant($source, 'L');
    regroupVariant($target, 'M');
    [$intent,$preview] = regroupPlan($this, $source, $moving, $target);
    $moving->update(['price' => 110000]);
    regroupRun($this, $source, $intent, $preview)->assertConflict();
    $preview['preview_hash'] = str_repeat('0', 64);
    regroupRun($this, $source, $intent, $preview)->assertConflict();
    expect($moving->fresh()->product_id)->toBe($source->id);
});

test('ambiguous product relationships block restructuring instead of being silently reassigned', function (string $relation) {
    $source = regroupProduct($this);
    $target = regroupProduct($this);
    $moving = regroupVariant($source, 'S');
    regroupVariant($target, 'M');
    if ($relation === 'favorite') {
        ProductFavorite::create(['user_id' => User::factory()->create()->id, 'product_id' => $source->id]);
    }
    if ($relation === 'review') {
        Review::create(['user_id' => User::factory()->create()->id, 'product_id' => $source->id, 'product_variant_id' => $moving->id, 'rating' => 5, 'is_visible' => true]);
    }
    if ($relation === 'question') {
        ProductQuestion::create(['product_id' => $source->id, 'question' => 'QA question', 'sort_order' => 0]);
    }
    if ($relation === 'campaign') {
        $campaign = ProductCampaign::create(['name' => 'QA campaign', 'starts_at' => now(), 'ends_at' => now()->addDay(), 'preset' => 'featured']);
        $source->campaigns()->attach($campaign->id);
    }
    if ($relation === 'import') {
        $moving->source = 'synthetic-import';
        $moving->external_id = 'QA-external';
        $moving->save();
    }
    [$intent,$preview] = regroupPlan($this, $source, $moving, $target, 'merge', ['archive_source' => true]);
    expect($preview['allowed'])->toBeFalse();
    expect($preview['blockers'])->not->toBeEmpty();
    regroupRun($this, $source, $intent, $preview)->assertUnprocessable();
    expect($moving->fresh()->product_id)->toBe($source->id);
})->with(['favorite', 'review', 'question', 'campaign', 'import']);

test('duplicate combinations incompatible brands and unconfirmed archive are blocked', function () {
    $source = regroupProduct($this);
    $target = regroupProduct($this);
    $moving = regroupVariant($source, 'S');
    regroupVariant($target, 'S');
    [$intent,$preview] = regroupPlan($this, $source, $moving, $target, 'merge');
    expect($preview['allowed'])->toBeFalse();
    expect(count($preview['blockers']))->toBeGreaterThanOrEqual(2);
    regroupRun($this, $source, $intent, $preview)->assertUnprocessable();
    $target->brand_id = Brand::create(['name' => 'Different', 'slug' => 'different-qa'])->id;
    $target->save();
    [, $preview] = regroupPlan($this, $source, $moving, $target, 'merge', ['archive_source' => true]);
    expect(implode(' ', $preview['blockers']))->toContain('cùng thương hiệu');
});

test('unauthorized roles cannot preview or execute and another actor cannot reuse an idempotency key', function () {
    $source = regroupProduct($this);
    $v = regroupVariant($source, 'S');
    [$intent,$preview] = regroupPlan($this, $source, $v, null, 'representative');
    $key = (string) Str::uuid();
    regroupRun($this, $source, $intent, $preview, $key)->assertOk();
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager]));
    regroupRun($this, $source, $intent, $preview, $key)->assertConflict();
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::Cashier]));
    $this->postJson('/api/v1/admin/products/'.$source->id.'/regroup/preview', $intent)->assertForbidden();
    regroupRun($this, $source, $intent, $preview)->assertForbidden();
});

test('a failure after associations move rolls back every mutation and audit record', function () {
    $source = regroupProduct($this);
    $target = regroupProduct($this);
    $moving = regroupVariant($source, 'S');
    regroupVariant($target, 'M');
    $image = ProductImage::create(['product_id' => $source->id, 'product_variant_id' => $moving->id, 'image_url' => 'https://example.test/rollback.png']);
    [$intent,$preview] = regroupPlan($this, $source, $moving, $target, 'merge', ['archive_source' => true]);
    DB::listen(function ($query) {
        if (str_contains(strtolower($query->sql), 'insert into "product_regroup_operations"')) {
            throw new RuntimeException('Synthetic QA failure');
        }
    });
    regroupRun($this, $source, $intent, $preview)->assertServerError();
    expect($source->fresh()->trashed())->toBeFalse();
    expect($moving->fresh()->product_id)->toBe($source->id);
    expect($image->fresh()->product_id)->toBe($source->id);
    expect(DB::table('product_regroup_aliases')->count())->toBe(0);
    expect(DB::table('product_management_events')->count())->toBe(0);
    expect(DB::table('product_regroup_operations')->count())->toBe(0);
});

test('new dependencies after preview are revalidated instead of trusting an old confirmation', function () {
    $source = regroupProduct($this);
    $target = regroupProduct($this);
    $moving = regroupVariant($source, 'S');
    regroupVariant($target, 'M');
    [$intent,$preview] = regroupPlan($this, $source, $moving, $target, 'merge', ['archive_source' => true]);
    ProductFavorite::create(['user_id' => User::factory()->create()->id, 'product_id' => $source->id]);
    regroupRun($this, $source, $intent, $preview)->assertUnprocessable();
    expect($moving->fresh()->product_id)->toBe($source->id);
    expect($source->fresh()->trashed())->toBeFalse();
});

test('open POS and brand restoration snapshots block ambiguous restructuring', function (string $kind) {
    $source = regroupProduct($this);
    $target = regroupProduct($this);
    $moving = regroupVariant($source, 'S');
    regroupVariant($target, 'M');
    if ($kind === 'brand_snapshot') {
        $batch = DB::table('brand_deletion_batches')->insertGetId(['brand_id' => $source->brand_id, 'actor_id' => $this->admin->id, 'mode' => 'brand_and_products', 'affected_product_count' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('brand_deletion_products')->insert(['batch_id' => $batch, 'product_id' => $source->id, 'deleted_at' => now()->subDay()]);
    } else {
        $branch = Branch::create(['code' => 'POS-QA', 'name' => 'Synthetic POS branch', 'phone' => '02923888888', 'address' => 'QA', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
        $session = PosSession::create(['code' => 'QA-POS', 'cashier_id' => $this->admin->id, 'branch_id' => $branch->id, 'status' => 'open', 'expires_at' => now()->addHour()]);
        PosSessionItem::create(['pos_session_id' => $session->id, 'product_variant_id' => $moving->id, 'product_name' => $source->name, 'variant_name' => $moving->name, 'sku' => $moving->sku, 'unit_price' => $moving->price, 'quantity' => 1]);
    }
    [$intent,$preview] = regroupPlan($this, $source, $moving, $target, 'merge', ['archive_source' => true]);
    expect($preview['allowed'])->toBeFalse();
    regroupRun($this, $source, $intent, $preview)->assertUnprocessable();
    expect($moving->fresh()->product_id)->toBe($source->id);
})->with(['brand_snapshot', 'open_pos']);
