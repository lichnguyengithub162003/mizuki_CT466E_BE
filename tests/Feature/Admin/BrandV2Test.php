<?php

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../../Support/PortalStaffSession.php';

uses(RefreshDatabase::class);

function brandV2Product(Brand $brand, string $slug, bool $deleted = false): Product
{
    $category = Category::query()->firstOrCreate(['slug' => 'brand-v2-category'], ['name' => 'Brand V2 category']);
    $product = Product::query()->create([
        'category_id' => $category->id, 'brand_id' => $brand->id,
        'name' => $slug, 'slug' => $slug, 'is_active' => true,
    ]);
    ProductVariant::query()->create([
        'product_id' => $product->id, 'name' => 'Mặc định', 'sku' => 'BRAND-V2-'.strtoupper($slug),
        'price' => 100_000, 'weight' => 50, 'sort_order' => 0, 'is_active' => true,
    ]);
    if ($deleted) {
        $product->delete();
    }

    return $product;
}

test('Brand list is paginated, searchable, filtered and scoped by staff role', function (): void {
    $first = Brand::query()->create(['name' => 'Hoa Lan', 'slug' => 'hoa-lan', 'origin_country' => 'VN']);
    Brand::query()->create(['name' => 'Camellia', 'slug' => 'camellia', 'status' => 'hidden']);
    brandV2Product($first, 'hoa-lan-product');

    $this->getJson('/api/v1/admin/brands')->assertUnauthorized();
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::Cashier]));
    $this->getJson('/api/v1/admin/brands')->assertForbidden();

    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager]));
    $this->getJson('/api/v1/admin/brands?search=hoa-lan&status=published&origin_country=VN&product_count_min=1&sort=product_count&direction=desc&per_page=1')
        ->assertOk()->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.id', $first->id)
        ->assertJsonPath('data.0.product_count', 1)
        ->assertJsonMissingPath('data.0.partner_name');
    $this->postJson('/api/v1/admin/brands', ['name' => 'Denied', 'slug' => 'denied'])->assertForbidden();
});

test('Brand origin choices are complete and Promotion selection uses real searchable records', function (): void {
    Brand::query()->create(['name' => 'Japan one', 'slug' => 'japan-one', 'origin_country' => 'JP']);
    Brand::query()->create(['name' => 'Japan two', 'slug' => 'japan-two', 'origin_country' => 'JP']);
    Brand::query()->create(['name' => 'Vietnam', 'slug' => 'vietnam-brand', 'origin_country' => 'VN']);
    Brand::query()->create(['name' => 'Unknown', 'slug' => 'unknown-brand', 'origin_country' => null]);
    $campaign = Promotion::query()->create([
        'name' => 'Mùa mới', 'code' => 'MOIMOI', 'discount_type' => 'percentage',
        'discount_value' => 10, 'minimum_order_amount' => 100_000,
        'applies_to' => 'order', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(),
        'is_active' => true, 'scope' => null,
    ]);
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager]));
    $this->getJson('/api/v1/admin/brands/origin-countries')->assertOk()->assertExactJson([
        'success' => true, 'data' => ['JP', 'VN'], 'message' => 'Lấy xuất xứ thương hiệu thành công!', 'meta' => [],
    ]);
    $this->getJson('/api/v1/admin/brands/promotion-options')->assertForbidden();
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));
    $this->getJson('/api/v1/admin/brands/promotion-options?search=MOIMOI')
        ->assertOk()->assertJsonPath('data.pagination.total', 1)
        ->assertJsonPath('data.items.0.id', $campaign->id);
});

test('Super Admin creates published by default and validates Brand profile fields', function (): void {
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));
    $this->postJson('/api/v1/admin/brands', [
        'name' => 'Mizuki Brand', 'slug' => 'mizuki-brand', 'origin_country' => 'JP',
        'official_website' => 'https://example.com', 'partner_relationship' => 'official_distributor',
    ])->assertCreated()->assertJsonPath('data.status', 'published')
        ->assertJsonPath('data.is_active', true);
    $this->postJson('/api/v1/admin/brands', ['name' => 'Duplicate', 'slug' => 'mizuki-brand'])->assertUnprocessable();
    $this->postJson('/api/v1/admin/brands', ['name' => 'Invalid', 'slug' => 'invalid-brand', 'official_website' => 'javascript:bad'])
        ->assertUnprocessable();
    $this->patchJson('/api/v1/admin/brands/1', ['status' => 'draft'])
        ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.status', 'draft');
});

test('Brand-only deletion preserves Products and restore does not mutate them', function (): void {
    $brand = Brand::query()->create(['name' => 'Brand only', 'slug' => 'brand-only']);
    $product = brandV2Product($brand, 'brand-only-product');
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));

    $this->getJson("/api/v1/admin/brands/{$brand->id}/delete-preview")
        ->assertOk()->assertJsonPath('data.products', 1);
    $this->deleteJson("/api/v1/admin/brands/{$brand->id}", ['mode' => 'brand_only'])
        ->assertOk()->assertJsonPath('data.deleted_product_count', 0);
    expect(Brand::query()->find($brand->id))->toBeNull()
        ->and(Product::query()->find($product->id))->not->toBeNull();
    $this->getJson('/api/v1/admin/brands/trash')->assertOk()->assertJsonPath('meta.pagination.total', 1);
    $this->postJson("/api/v1/admin/brands/{$brand->id}/restore")
        ->assertOk()->assertJsonPath('data.restored_product_count', 0);
    expect(Brand::query()->find($brand->id))->not->toBeNull()
        ->and(Product::query()->find($product->id))->not->toBeNull();
});

test('Cascade deletion snapshots only current Products and restores only that batch deliberately', function (): void {
    $brand = Brand::query()->create(['name' => 'Brand cascade', 'slug' => 'brand-cascade']);
    $current = brandV2Product($brand, 'current-product');
    $previous = brandV2Product($brand, 'previously-deleted', true);
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));

    $this->deleteJson("/api/v1/admin/brands/{$brand->id}", ['mode' => 'brand_and_products', 'confirm_name' => 'wrong'])
        ->assertUnprocessable();
    $this->deleteJson("/api/v1/admin/brands/{$brand->id}", ['mode' => 'brand_and_products', 'confirm_name' => $brand->name])
        ->assertOk()->assertJsonPath('data.deleted_product_count', 1);
    expect(Product::query()->find($current->id))->toBeNull()
        ->and(Product::query()->find($previous->id))->toBeNull();
    $this->postJson("/api/v1/admin/brands/{$brand->id}/restore", ['restore_products' => true])
        ->assertOk()->assertJsonPath('data.restored_product_count', 1);
    expect(Product::query()->find($current->id))->not->toBeNull()
        ->and(Product::query()->find($previous->id))->toBeNull();
    $this->postJson("/api/v1/admin/brands/{$brand->id}/restore")->assertNotFound();
});

test('Brand restore does not revive a Product whose Category was deleted afterward', function (): void {
    $brand = Brand::query()->create(['name' => 'Category guard', 'slug' => 'category-guard']);
    $product = brandV2Product($brand, 'category-guard-product');
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));

    $this->deleteJson("/api/v1/admin/brands/{$brand->id}", [
        'mode' => 'brand_and_products', 'confirm_name' => $brand->name,
    ])->assertOk();
    $product->category->delete();

    $this->postJson("/api/v1/admin/brands/{$brand->id}/restore", ['restore_products' => true])
        ->assertOk()->assertJsonPath('data.restored_product_count', 0);
    expect(Product::query()->find($product->id))->toBeNull();
});

test('Brand audit events are paginated and restricted to Super Admin', function (): void {
    $brand = Brand::query()->create(['name' => 'Audit Brand', 'slug' => 'audit-brand']);
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager]));
    $this->getJson("/api/v1/admin/brands/{$brand->id}/events")->assertForbidden();

    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));
    $this->patchJson("/api/v1/admin/brands/{$brand->id}", ['status' => 'hidden'])->assertOk();
    $this->getJson("/api/v1/admin/brands/{$brand->id}/events?per_page=1&action=updated")
        ->assertOk()->assertJsonPath('data.pagination.total', 1)
        ->assertJsonPath('data.items.0.action', 'updated')
        ->assertJsonPath('data.items.0.changes.fields.0', 'status');
});

test('Brand featured products are scoped, ordered and absent from public storefront while unavailable', function (): void {
    $brand = Brand::query()->create(['name' => 'Featured Brand', 'slug' => 'featured-brand']);
    $other = Brand::query()->create(['name' => 'Other Brand', 'slug' => 'other-brand']);
    $first = brandV2Product($brand, 'featured-first');
    $second = brandV2Product($brand, 'featured-second');
    $outsider = brandV2Product($other, 'featured-outsider');
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager]));
    $this->patchJson("/api/v1/admin/brands/{$brand->id}/featured-products/{$first->id}", ['featured' => true])->assertForbidden();

    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));
    $this->patchJson("/api/v1/admin/brands/{$brand->id}/featured-products/{$outsider->id}", ['featured' => true])->assertNotFound();
    $this->patchJson("/api/v1/admin/brands/{$brand->id}/featured-products/{$second->id}", ['featured' => true])
        ->assertOk()->assertJsonPath('data.brand_featured_sort_order', 1);
    $this->patchJson("/api/v1/admin/brands/{$brand->id}/featured-products/{$first->id}", ['featured' => true])
        ->assertOk()->assertJsonPath('data.brand_featured_sort_order', 2);
    $this->getJson('/api/v1/brands/featured-brand')->assertOk()
        ->assertJsonPath('data.featured_products.0.id', $second->id)
        ->assertJsonPath('data.featured_products.1.id', $first->id);

    $second->update(['is_active' => false]);
    $this->getJson('/api/v1/brands/featured-brand')->assertOk()
        ->assertJsonCount(1, 'data.featured_products')
        ->assertJsonPath('data.featured_products.0.id', $first->id);
    $this->patchJson("/api/v1/admin/brands/{$brand->id}/featured-products/{$first->id}", ['featured' => false])
        ->assertOk()->assertJsonPath('data.brand_featured_sort_order', null);
});

test('Storefront draft is private until published and rejects unsupported layout data', function (): void {
    $brand = Brand::query()->create(['name' => 'Storefront Brand', 'slug' => 'storefront-brand']);
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager]));
    $this->getJson("/api/v1/admin/brands/{$brand->id}/storefront")->assertForbidden();

    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));
    $draft = ['preset' => 'gallery', 'intro' => 'Giới thiệu mới', 'sections' => ['featured', 'story']];
    $this->putJson("/api/v1/admin/brands/{$brand->id}/storefront/draft", $draft)
        ->assertOk()->assertJsonPath('data.draft.preset', 'gallery');
    $this->getJson("/api/v1/admin/brands/{$brand->id}/storefront?config_only=1")
        ->assertOk()->assertJsonPath('data.draft.preset', 'gallery')
        ->assertJsonCount(0, 'data.featured_products')->assertJsonCount(0, 'data.promotions');
    $this->getJson('/api/v1/brands/storefront-brand')->assertOk()
        ->assertJsonPath('data.storefront', null)
        ->assertJsonPath('data.follower_count', 0);
    $this->putJson("/api/v1/admin/brands/{$brand->id}/storefront/draft", [
        'preset' => 'unsafe', 'sections' => ['featured', 'featured'],
    ])->assertUnprocessable();
    $this->postJson("/api/v1/admin/brands/{$brand->id}/storefront/publish")
        ->assertOk()->assertJsonPath('data.published.preset', 'gallery');
    $this->getJson('/api/v1/brands/storefront-brand')->assertOk()
        ->assertJsonPath('data.storefront.intro', 'Giới thiệu mới');
    $this->putJson("/api/v1/admin/brands/{$brand->id}/storefront/draft", [
        'preset' => 'editorial', 'intro' => 'Chưa xuất bản', 'sections' => ['story'],
    ])->assertOk();
    $this->deleteJson("/api/v1/admin/brands/{$brand->id}/storefront/draft")->assertOk();
    $this->getJson('/api/v1/brands/storefront-brand')->assertOk()
        ->assertJsonPath('data.storefront.intro', 'Giới thiệu mới');
});

test('Storefront media stays private through draft replacement and discard', function (): void {
    Storage::fake('public');
    Storage::fake('local');
    config()->set('media.public_disk', 'public');
    config()->set('media.private_disk', 'local');
    $brand = Brand::query()->create(['name' => 'Media Brand', 'slug' => 'media-brand']);
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    actingAsPortalUser($this, $admin);
    $upload = fn (): UploadedFile => UploadedFile::fake()->createWithContent(
        'banner.png',
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true),
    )->mimeType('image/png');
    $stage = fn (): string => (string) $this->post('/api/v1/admin/media/images', ['image' => $upload()], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.upload_token');
    $layout = ['preset' => 'editorial', 'intro' => 'Giới thiệu', 'sections' => ['story']];

    $first = $this->putJson("/api/v1/admin/brands/{$brand->id}/storefront/draft", [
        ...$layout, 'desktop_banner_upload_token' => $stage(),
    ])->assertOk()->json('data.draft.assets.desktop_banner');
    expect($first)->toBeString();
    $this->getJson('/api/v1/brands/media-brand')->assertOk()->assertJsonPath('data.storefront', null);
    $this->postJson("/api/v1/admin/brands/{$brand->id}/storefront/publish")->assertOk();
    $this->getJson('/api/v1/brands/media-brand')->assertOk()
        ->assertJsonPath('data.storefront.assets.desktop_banner', $first);

    $second = $this->putJson("/api/v1/admin/brands/{$brand->id}/storefront/draft", [
        ...$layout, 'desktop_banner_upload_token' => $stage(),
    ])->assertOk()->json('data.draft.assets.desktop_banner');
    expect($second)->not->toBe($first);
    $this->getJson('/api/v1/brands/media-brand')->assertOk()
        ->assertJsonPath('data.storefront.assets.desktop_banner', $first);
    $this->deleteJson("/api/v1/admin/brands/{$brand->id}/storefront/draft")->assertOk();
    $this->getJson('/api/v1/brands/media-brand')->assertOk()
        ->assertJsonPath('data.storefront.assets.desktop_banner', $first);

    $this->putJson("/api/v1/admin/brands/{$brand->id}/storefront/draft", [
        ...$layout, 'remove_desktop_banner' => true,
    ])->assertOk();
    $this->postJson("/api/v1/admin/brands/{$brand->id}/storefront/publish")->assertOk();
    $this->getJson('/api/v1/brands/media-brand')->assertOk()
        ->assertJsonPath('data.storefront.assets.desktop_banner', null);
});

test('Brand promotions are linked without replacing checkout eligibility', function (): void {
    $brand = Brand::query()->create(['name' => 'Voucher Brand', 'slug' => 'voucher-brand']);
    $campaign = Promotion::query()->create([
        'name' => 'Mùa mới', 'code' => 'MOIMOI', 'discount_type' => 'percentage',
        'discount_value' => 10, 'minimum_order_amount' => 100_000,
        'applies_to' => 'order', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(),
        'is_active' => true, 'scope' => null,
    ]);
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::BranchManager]));
    $this->getJson("/api/v1/admin/brands/{$brand->id}/promotions")->assertForbidden();
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));
    $this->putJson("/api/v1/admin/brands/{$brand->id}/promotions/{$campaign->id}", ['show_on_storefront' => true])
        ->assertOk();
    $this->getJson("/api/v1/admin/brands/{$brand->id}/promotions?search=MOIMOI&status=active")
        ->assertOk()->assertJsonPath('data.pagination.total', 1)
        ->assertJsonPath('data.items.0.status', 'active')
        ->assertJsonPath('data.items.0.show_on_storefront', true);
    $this->getJson('/api/v1/brands/voucher-brand')->assertOk()
        ->assertJsonPath('data.promotions.0.code', 'MOIMOI');
    $this->deleteJson("/api/v1/admin/brands/{$brand->id}/promotions/{$campaign->id}")->assertOk();
    $this->getJson('/api/v1/brands/voucher-brand')->assertOk()->assertJsonCount(0, 'data.promotions');
});
