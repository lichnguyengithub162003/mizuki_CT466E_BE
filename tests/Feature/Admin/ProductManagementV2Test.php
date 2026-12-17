<?php

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\BranchInventory;
use App\Models\Brand;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductCampaign;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use App\Repositories\AdminPortalRepository;
use App\Support\ProductContentSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Support/PortalStaffSession.php';
uses(RefreshDatabase::class);
beforeEach(function (): void {
    $this->admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    actingAsPortalUser($this, $this->admin);
});
test('incomplete draft remains private and cannot bypass publication checks', function (): void {
    $row = $this->postJson('/api/v1/admin/products', ['name' => 'QA Draft', 'status' => 'draft'])->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.is_active', false)->json('data');
    expect($row['code'])->toStartWith('PR');
    $this->postJson('/api/v1/admin/products/'.$row['id'].'/lifecycle', ['action' => 'publish'])->assertUnprocessable()->assertJsonStructure(['data' => ['errors' => ['brand_id', 'category_id', 'variants', 'images']]]);
    expect(Product::findOrFail($row['id'])->is_active)->toBeFalse();
    $this->getJson('/api/v1/products/'.$row['slug'])->assertNotFound();
});
test('archive restore retains product and sellable variant identities without publishing', function (): void {
    $row = $this->postJson('/api/v1/admin/products', ['name' => 'QA Archive', 'status' => 'draft', 'variants' => [['name' => 'Default', 'price' => 10000, 'weight' => 0]]])->assertCreated()->json('data');
    $sku = $row['variants'][0]['sku'];
    $this->postJson('/api/v1/admin/products/'.$row['id'].'/lifecycle', ['action' => 'archive'])->assertOk();
    $this->getJson('/api/v1/admin/products?trash=1')->assertOk()->assertJsonPath('data.0.id', $row['id']);
    $this->postJson('/api/v1/admin/products/'.$row['id'].'/lifecycle', ['action' => 'restore'])->assertOk()->assertJsonPath('data.status', 'unpublished')->assertJsonPath('data.is_active', false);
    expect(ProductVariant::findOrFail($row['variants'][0]['id'])->sku)->toBe($sku);
});
test('sku and barcode search returns parent without duplicates and price sorting is numeric', function (): void {
    $brand = Brand::create(['name' => 'QA Brand', 'slug' => 'qa-product-brand']);
    $cat = Category::create(['name' => 'QA Category', 'slug' => 'qa-product-category']);
    foreach ([200, 10] as $i => $price) {
        $p = Product::create(['name' => 'QA '.$i, 'slug' => 'qa-'.$i, 'brand_id' => $brand->id, 'category_id' => $cat->id]);
        ProductVariant::create(['product_id' => $p->id, 'name' => 'One', 'sku' => 'QA-SKU-'.$i, 'barcode' => 'QA-BAR-'.$i, 'price' => $price, 'weight' => 0]);
    }
    $this->getJson('/api/v1/admin/products?search=QA-SKU-0')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/admin/products?search=QA-BAR-1')->assertOk()->assertJsonPath('data.0.min_price', 10);
    $this->getJson('/api/v1/admin/products?sort=price_asc&per_page=1')->assertOk()->assertJsonPath('data.0.min_price', 10);
});
test('restricted roles cannot call lifecycle or bulk endpoints', function (): void {
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::Cashier]));
    $this->postJson('/api/v1/admin/products/1/lifecycle', ['action' => 'archive'])->assertForbidden();
    $this->postJson('/api/v1/admin/products/bulk', ['ids' => [1], 'action' => 'archive'])->assertForbidden();
});

test('content sanitizer preserves supported dimensions but removes executable or base64 content', function (): void {
    $safe = app(ProductContentSanitizer::class)->sanitize('<p class="ql-align-center" onclick="bad()">Text</p><img src="https://res.cloudinary.com/demo/image/upload/sample.jpg" width="50%" data-align="right" onerror="bad()"><img src="data:image/png;base64,AAAA"><script>bad()</script>');
    expect($safe)->toContain('width="50%"', 'data-align="right"', 'ql-align-center')->not->toContain('onerror', 'onclick', 'base64', '<script');
});
test('duplicate draft generates new sellable IDs and SKU without copying inventory or barcode', function (): void {
    $row = $this->postJson('/api/v1/admin/products', ['name' => 'QA Copy', 'status' => 'draft', 'variants' => [['name' => 'Default', 'price' => 10000, 'weight' => 1, 'barcode' => 'QA-REAL-REFERENCE']]])->assertCreated()->json('data');
    $id = $this->postJson('/api/v1/admin/products/'.$row['id'].'/duplicate')->assertOk()->json('data.product_id');
    $copy = Product::with('variants')->findOrFail($id);
    expect($copy->status)->toBe('draft')->and($copy->is_active)->toBeFalse()->and($copy->code)->not->toBe($row['code']);
    expect($copy->variants->first()->sku)->not->toBe($row['variants'][0]['sku']);
    expect($copy->variants->first()->barcode)->toBeNull();
    expect($copy->variants->first()->inventories()->count())->toBe(0);
});
test('campaign presentation is scheduled and deterministic without changing prices', function (): void {
    $brand = Brand::create(['name' => 'Campaign brand', 'slug' => 'campaign-brand']);
    $cat = Category::create(['name' => 'Campaign cat', 'slug' => 'campaign-cat']);
    $p = Product::create(['name' => 'Campaign product', 'slug' => 'campaign-product', 'brand_id' => $brand->id, 'category_id' => $cat->id]);
    $v = ProductVariant::create(['product_id' => $p->id, 'name' => 'One', 'sku' => 'CMP-ONE', 'price' => 120000, 'weight' => 1]);
    foreach ([1, 5] as $priority) {
        $c = ProductCampaign::create(['name' => 'Campaign '.$priority, 'preset' => 'sponsored', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'is_active' => true, 'priority' => $priority]);
        $p->campaigns()->attach($c->id);
    }
    expect($p->activeCampaigns()->first()->priority)->toBe(5);
    expect($v->fresh()->price)->toBe(120000);
    $top = $p->activeCampaigns()->first();
    $top->is_active = false;
    $top->save();
    expect($p->activeCampaigns()->first()->priority)->toBe(1);
    ProductCampaign::query()->update(['ends_at' => now()->subMinute()]);
    expect($p->activeCampaigns()->count())->toBe(0);
});
test('only super admin can mutate campaign presentation', function (): void {
    $p = $this->postJson('/api/v1/admin/products', ['name' => 'QA campaign draft', 'status' => 'draft'])->assertCreated()->json('data.id');
    $manager = User::factory()->create(['role' => UserRole::BranchManager]);
    actingAsPortalUser($this, $manager);
    $this->postJson('/api/v1/admin/products/'.$p.'/campaigns', ['name' => 'Test', 'preset' => 'featured', 'starts_at' => now()->toISOString(), 'ends_at' => now()->addHour()->toISOString()])->assertForbidden();
});

test('owned content upload promotes separately from gallery and cannot be claimed by another staff account', function (): void {
    Storage::fake('public');
    Storage::fake('local');
    config()->set(['media.public_driver' => 'local', 'media.public_disk' => 'public', 'media.private_disk' => 'local']);
    $id = $this->postJson('/api/v1/admin/products', ['name' => 'Content owner', 'status' => 'draft'])->assertCreated()->json('data.id');
    $file = UploadedFile::fake()->createWithContent('content.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='))->mimeType('image/png');
    $token = $this->post('/api/v1/admin/media/images', ['image' => $file], ['Accept' => 'application/json'])->assertCreated()->json('data.upload_token');
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));
    $this->postJson('/api/v1/admin/products/'.$id.'/content-images', ['upload_token' => $token])->assertUnprocessable();
    actingAsPortalUser($this, $this->admin);
    $url = $this->postJson('/api/v1/admin/products/'.$id.'/content-images', ['upload_token' => $token])->assertOk()->assertJsonPath('data.role', 'description')->json('data.image_url');
    expect($url)->toStartWith('/storage/products/')->not->toStartWith('public/');
    expect(Product::findOrFail($id)->images()->count())->toBe(0);
    expect(ProductImage::where('product_id', $id)->where('role', 'description')->count())->toBe(1);
    $this->getJson('/api/v1/admin/products/'.$id)->assertOk()->assertJsonCount(0, 'data.images');
});

test('price range requires one active variant within both bounds and legacy code remains searchable', function (): void {
    $brand = Brand::create(['name' => 'Range Brand', 'slug' => 'range-brand']);
    $cat = Category::create(['name' => 'Range Category', 'slug' => 'range-category']);
    $product = Product::create(['name' => 'Outside range', 'slug' => 'outside-range', 'brand_id' => $brand->id, 'category_id' => $cat->id]);
    foreach ([100, 300] as $i => $price) {
        ProductVariant::create(['product_id' => $product->id, 'name' => 'Variant '.$i, 'sku' => 'RANGE-'.$i, 'price' => $price, 'weight' => 0]);
    }
    $this->getJson('/api/v1/admin/products?min_price=150&max_price=250')->assertOk()->assertJsonCount(0, 'data');
    ProductVariant::create(['product_id' => $product->id, 'name' => 'Inactive', 'sku' => 'RANGE-INACTIVE', 'price' => 200, 'weight' => 0, 'is_active' => false]);
    $this->getJson('/api/v1/admin/products?min_price=150&max_price=250')->assertOk()->assertJsonCount(0, 'data');
    ProductVariant::where('sku', 'RANGE-INACTIVE')->update(['is_active' => true]);
    $response = $this->getJson('/api/v1/admin/products?min_price=150&max_price=250')->assertOk();
    expect(array_column($response->json('data'), 'id'), 'active range must contain the product')->toBe([$product->id]);
    DB::table('products')->where('id', $product->id)->update(['code' => null]);
    $response = $this->getJson('/api/v1/admin/products?search=PR'.$product->id)->assertOk();
    expect(array_column($response->json('data'), 'id'), 'legacy code search must contain the product')->toBe([$product->id]);
});

test('shared gallery references use the same canonical key and list loads one representative per product', function (): void {
    $row = $this->postJson('/api/v1/admin/products', ['name' => 'Shared image draft', 'status' => 'draft', 'variants' => [['name' => 'One', 'price' => 100, 'weight' => 0]], 'images' => [['image_url' => 'https://example.com/owned-gallery.png', 'is_primary' => true], ['reuse_image_index' => 0, 'variant_index' => 0, 'is_primary' => true]]])->assertCreated()->json('data');
    $images = ProductImage::where('product_id', $row['id'])->get();
    expect($images)->toHaveCount(2);
    expect($images[0]->image_url)->toBe($images[1]->image_url);
    expect($images[1]->product_variant_id)->toBe($row['variants'][0]['id']);
    $second = $this->postJson('/api/v1/admin/products', ['name' => 'Second image draft', 'status' => 'draft', 'images' => [['image_url' => 'https://example.com/second.png', 'is_primary' => true]]])->assertCreated()->json('data.id');
    $items = app(AdminPortalRepository::class)->products(['per_page' => 100])->items();
    expect($items)->toHaveCount(2);
    foreach ($items as $item) {
        expect($item->images)->toHaveCount(1);
    }
    $this->getJson('/api/v1/admin/products/'.$row['id'])->assertOk()->assertJsonCount(2, 'data.images');
});

test('branch manager cannot attach a presentation campaign through bulk endpoint', function (): void {
    $id = $this->postJson('/api/v1/admin/products', ['name' => 'Bulk campaign draft', 'status' => 'draft'])->assertCreated()->json('data.id');
    $campaign = ProductCampaign::create(['name' => 'Restricted campaign', 'preset' => 'featured', 'starts_at' => now(), 'ends_at' => now()->addDay()]);
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager]));
    $this->postJson('/api/v1/admin/products/bulk', ['ids' => [$id], 'action' => 'campaign', 'campaign_id' => $campaign->id])->assertForbidden();
    expect(DB::table('product_campaign_items')->count())->toBe(0);
});

test('legacy duplicate attribute combinations remain editable but new duplicates are rejected', function (): void {
    $product = Product::create(['name' => 'Legacy options', 'slug' => 'legacy-options', 'status' => 'draft']);
    $variants = [];
    foreach (['LEGACY-A', 'LEGACY-B'] as $sku) {
        $variant = ProductVariant::create(['product_id' => $product->id, 'name' => $sku, 'sku' => $sku, 'price' => 10000, 'weight' => 0, 'attributes' => []]);
        $variants[] = ['id' => $variant->id, 'name' => $sku, 'sku' => $sku, 'price' => 10000, 'weight' => 0, 'attributes' => []];
    }
    $this->patchJson('/api/v1/admin/products/'.$product->id, ['name' => 'Updated legacy name', 'variants' => $variants])->assertOk();
    $variants[] = ['name' => 'New duplicate', 'price' => 10000, 'weight' => 0, 'attributes' => []];
    $this->patchJson('/api/v1/admin/products/'.$product->id, ['variants' => $variants])->assertUnprocessable()->assertJsonStructure(['data' => ['errors' => ['variants.2.attributes']]]);
    expect($product->fresh()->variants()->count())->toBe(2);
});

test('published variants retain customer cart identity across unpublish archive and restore', function (): void {
    $brand = Brand::create(['name' => 'Integration Brand', 'slug' => 'product-integration-brand', 'status' => 'published']);
    $category = Category::create(['name' => 'Integration Category', 'slug' => 'product-integration-category', 'status' => 'published']);
    $row = $this->postJson('/api/v1/admin/products', ['name' => 'Integration product', 'status' => 'published', 'brand_id' => $brand->id, 'category_id' => $category->id, 'description' => '<p>Authoritative content</p>', 'variants' => [['name' => 'Small', 'attributes' => ['size' => 'S'], 'price' => 100000, 'weight' => 10], ['name' => 'Large', 'attributes' => ['size' => 'L'], 'price' => 200000, 'weight' => 20]], 'images' => [['image_url' => 'https://example.test/product.png', 'is_primary' => true], ['reuse_image_index' => 0, 'variant_index' => 0, 'is_primary' => true]]])->assertCreated()->json('data');
    $branch = Branch::create(['code' => 'PVM-QA', 'name' => 'Isolated QA branch', 'phone' => '02923888888', 'address' => 'QA address', 'province_code' => 'CT', 'ghn_district_id' => 1442, 'ghn_ward_code' => '21012', 'is_active' => true]);
    foreach ($row['variants'] as $variant) {
        BranchInventory::create(['branch_id' => $branch->id, 'product_variant_id' => $variant['id'], 'quantity' => 10, 'reserved_quantity' => 0, 'reorder_level' => 1]);
    }
    $this->getJson('/api/v1/products/'.$row['slug'])->assertOk()->assertJsonPath('data.variants.0.id', $row['variants'][0]['id'])->assertJsonPath('data.variants.1.effective_price', 200000)->assertJsonPath('data.product.description', '<p>Authoritative content</p>');
    $customer = User::factory()->create(['role' => UserRole::Customer]);
    actingAsPortalUser($this, $customer);
    $cart = $this->postJson('/api/v1/customer/cart/items', ['product_variant_id' => $row['variants'][0]['id'], 'quantity' => 1])->assertOk()->assertJsonPath('data.items.0.variant.sku', $row['variants'][0]['sku'])->json('data');
    $itemId = $cart['items'][0]['id'];
    actingAsPortalUser($this, $this->admin);
    $this->postJson('/api/v1/admin/products/'.$row['id'].'/lifecycle', ['action' => 'unpublish'])->assertOk();
    $this->getJson('/api/v1/products/'.$row['slug'])->assertNotFound();
    actingAsPortalUser($this, $customer);
    $this->getJson('/api/v1/customer/cart')->assertOk()->assertJsonPath('data.items.0.id', $itemId)->assertJsonPath('data.items.0.is_available', false)->assertJsonPath('data.total_amount', 0);
    $this->postJson('/api/v1/customer/cart/items', ['product_variant_id' => $row['variants'][0]['id'], 'quantity' => 1])->assertUnprocessable();
    actingAsPortalUser($this, $this->admin);
    $this->postJson('/api/v1/admin/products/'.$row['id'].'/lifecycle', ['action' => 'archive'])->assertOk();
    $this->postJson('/api/v1/admin/products/'.$row['id'].'/lifecycle', ['action' => 'restore'])->assertOk()->assertJsonPath('data.status', 'unpublished');
    expect(ProductVariant::findOrFail($row['variants'][0]['id'])->sku)->toBe($row['variants'][0]['sku']);
    expect(CartItem::findOrFail($itemId)->product_variant_id)->toBe($row['variants'][0]['id']);
    actingAsPortalUser($this, $customer);
    $this->deleteJson('/api/v1/customer/cart/items/'.$itemId)->assertOk()->assertJsonCount(0, 'data.items');
});

test('authorized draft presentation reuses real catalog fields without public exposure and campaign filtering is server side', function (): void {
    $brand = Brand::create(['name' => 'Preview brand', 'slug' => 'preview-brand']);
    $category = Category::create(['name' => 'Preview category', 'slug' => 'preview-category']);
    $row = $this->postJson('/api/v1/admin/products', ['name' => 'Private preview', 'status' => 'draft', 'brand_id' => $brand->id, 'category_id' => $category->id, 'variants' => [['name' => 'One', 'price' => 123000, 'weight' => 0]], 'images' => [['image_url' => 'https://example.test/preview.png', 'is_primary' => true]]])->assertCreated()->json('data');
    $this->getJson('/api/v1/admin/products/'.$row['id'])->assertOk()->assertJsonPath('data.presentation.name', 'Private preview')->assertJsonPath('data.presentation.price', 123000)->assertJsonPath('data.presentation.review_count', 0)->assertJsonPath('data.presentation.availability.available', false);
    $this->getJson('/api/v1/products/'.$row['slug'])->assertNotFound();
    $campaign = $this->postJson('/api/v1/admin/products/'.$row['id'].'/campaigns', ['name' => 'Real scheduled campaign', 'preset' => 'sponsored', 'starts_at' => now()->subMinute()->toISOString(), 'ends_at' => now()->addDay()->toISOString(), 'is_active' => true, 'priority' => 5])->assertOk()->json('data.id');
    $this->postJson('/api/v1/admin/products', ['name' => 'Unassociated draft', 'status' => 'draft'])->assertCreated();
    $this->getJson('/api/v1/admin/products?campaign_id='.$campaign)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $row['id']);
    $this->getJson('/api/v1/admin/products/'.$row['id'])->assertOk()->assertJsonPath('data.presentation.campaign.id', $campaign)->assertJsonPath('data.presentation.price', 123000);
    $this->getJson('/api/v1/admin/products/'.$row['id'].'/campaigns')->assertOk()->assertJsonPath('data.0.id', $campaign);
    $this->getJson('/api/v1/admin/products/campaign-options')->assertOk()->assertJsonPath('data.0.id', $campaign);
    $this->patchJson('/api/v1/admin/product-campaigns/'.$campaign, ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    $this->getJson('/api/v1/admin/products/'.$row['id'].'/events')->assertOk()->assertJsonPath('data.0.action', 'campaign_associated');
});

test('campaign transport preserves instants across UTC input and the configured application timezone', function (): void {
    config()->set('app.timezone', 'Asia/Ho_Chi_Minh');
    $this->travelTo(Carbon::parse('2026-12-17 15:00:00', 'Asia/Ho_Chi_Minh'));
    $product = Product::create(['name' => 'Timezone draft', 'slug' => 'timezone-draft', 'status' => 'draft']);
    $campaignId = $this->postJson('/api/v1/admin/products/'.$product->id.'/campaigns', ['name' => 'One hour campaign', 'preset' => 'featured', 'is_active' => true, 'starts_at' => now()->subMinute()->toISOString(), 'ends_at' => now()->addHour()->toISOString()])->assertOk()->json('data.id');
    expect($product->activeCampaigns()->first()?->id)->toBe($campaignId);
    expect(ProductCampaign::findOrFail($campaignId)->ends_at->getTimestamp())->toBe(now()->addHour()->getTimestamp());
    $this->travel(61)->minutes();
    expect($product->activeCampaigns()->count())->toBe(0);
});

test('public card receives only approved campaign presentations in deterministic priority order', function (): void {
    $brand = Brand::create(['name' => 'Schedule brand', 'slug' => 'schedule-brand', 'status' => 'published']);
    $category = Category::create(['name' => 'Schedule category', 'slug' => 'schedule-category', 'status' => 'published']);
    $product = Product::create(['name' => 'Scheduled card product', 'slug' => 'scheduled-card-product', 'status' => 'published', 'category_id' => $category->id, 'brand_id' => $brand->id]);
    ProductVariant::create(['product_id' => $product->id, 'name' => 'One', 'sku' => 'SCHEDULE-ONE', 'price' => 150000, 'weight' => 1]);
    $ids = [];
    foreach ([[1, -60, true], [3, -60, true], [5, 30, true], [10, -60, false]] as [$priority,$minutes,$active]) {
        $campaign = ProductCampaign::create(['name' => 'Schedule '.$priority, 'preset' => 'featured', 'starts_at' => now()->addMinutes($minutes), 'ends_at' => now()->addHours(2), 'priority' => $priority, 'is_active' => $active]);
        $product->campaigns()->attach($campaign->id);
        $ids[$priority] = $campaign->id;
    }
    $this->getJson('/api/v1/products?keyword=Scheduled')->assertOk()->assertJsonPath('data.0.campaign.id', $ids[3])->assertJsonCount(3, 'data.0.campaigns')->assertJsonPath('data.0.campaigns.0.id', $ids[5])->assertJsonPath('data.0.campaigns.1.id', $ids[3])->assertJsonPath('data.0.campaigns.2.id', $ids[1])->assertJsonPath('data.0.price', 150000);
});

test('bulk publication reports each record truthfully and category movement keeps an audit trail', function (): void {
    $brand = Brand::create(['name' => 'Bulk brand', 'slug' => 'bulk-brand']);
    $category = Category::create(['name' => 'Bulk category', 'slug' => 'bulk-category']);
    $target = Category::create(['name' => 'Bulk target', 'slug' => 'bulk-target']);
    $valid = $this->postJson('/api/v1/admin/products', ['name' => 'Valid draft', 'status' => 'draft', 'category_id' => $category->id, 'brand_id' => $brand->id, 'variants' => [['name' => 'One', 'price' => 100000, 'weight' => 1]], 'images' => [['image_url' => 'https://example.test/bulk.png', 'is_primary' => true]]])->assertCreated()->json('data.id');
    $incomplete = $this->postJson('/api/v1/admin/products', ['name' => 'Incomplete draft', 'status' => 'draft'])->assertCreated()->json('data.id');
    $this->postJson('/api/v1/admin/products/bulk', ['ids' => [$valid, $incomplete], 'action' => 'publish'])->assertOk()->assertJsonPath('data.0.success', true)->assertJsonPath('data.1.success', false)->assertJsonStructure(['data' => [1 => ['errors' => ['brand_id', 'category_id', 'variants', 'images']]]]);
    $this->postJson('/api/v1/admin/products/bulk', ['ids' => [$valid], 'action' => 'category', 'category_id' => $target->id])->assertOk()->assertJsonPath('data.0.success', true);
    expect(Product::findOrFail($valid)->category_id)->toBe($target->id);
    expect(Product::findOrFail($incomplete)->status)->toBe('draft');
    $event = DB::table('product_management_events')->where('product_id', $valid)->orderByDesc('id')->first();
    expect(json_decode($event->changes, true)['fields'])->toContain('category_id');
});

test('every active generated variant requires a positive price before publication', function (): void {
    $brand = Brand::create(['name' => 'Price brand', 'slug' => 'price-brand']);
    $category = Category::create(['name' => 'Price category', 'slug' => 'price-category']);
    $this->postJson('/api/v1/admin/products', ['name' => 'Unpriced option', 'status' => 'published', 'brand_id' => $brand->id, 'category_id' => $category->id, 'variants' => [['name' => 'S', 'attributes' => ['Size' => 'S'], 'price' => 10000, 'weight' => 0], ['name' => 'M', 'attributes' => ['Size' => 'M'], 'price' => 0, 'weight' => 0]], 'images' => [['image_url' => 'https://example.test/price.png', 'is_primary' => true]]])->assertUnprocessable()->assertJsonStructure(['data' => ['errors' => ['variants.1.price']]]);
    expect(Product::where('name', 'Unpriced option')->count())->toBe(0);
});

test('new API products default to a private draft and legacy active flags cannot skip publication validation', function (): void {
    $row = $this->postJson('/api/v1/admin/products', ['name' => 'Default private draft', 'is_active' => true])->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.is_active', false)->json('data');
    $this->getJson('/api/v1/products/'.$row['slug'])->assertNotFound();
    $this->patchJson('/api/v1/admin/products/'.$row['id'], ['is_active' => true])->assertUnprocessable()->assertJsonStructure(['data' => ['errors' => ['brand_id', 'category_id', 'variants', 'images']]]);
    expect(Product::findOrFail($row['id'])->is_active)->toBeFalse();
});

test('publication cannot reference a trashed brand through a saved draft', function (): void {
    $brand = Brand::create(['name' => 'Trashed brand', 'slug' => 'trashed-product-brand']);
    $category = Category::create(['name' => 'Valid category', 'slug' => 'valid-product-category']);
    $id = $this->postJson('/api/v1/admin/products', ['name' => 'Stale brand draft', 'status' => 'draft', 'brand_id' => $brand->id, 'category_id' => $category->id, 'variants' => [['name' => 'One', 'price' => 100000, 'weight' => 1]], 'images' => [['image_url' => 'https://example.test/stale.png', 'is_primary' => true]]])->assertCreated()->json('data.id');
    $brand->delete();
    $this->postJson('/api/v1/admin/products/'.$id.'/lifecycle', ['action' => 'publish'])->assertUnprocessable()->assertJsonStructure(['data' => ['errors' => ['brand_id']]]);
    $this->patchJson('/api/v1/admin/products/'.$id, ['brand_id' => $brand->id])->assertUnprocessable();
    expect(Product::findOrFail($id)->status)->toBe('draft');
});
