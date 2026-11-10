<?php

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Support/PortalStaffSession.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));
});

function adminProductListingCategory(string $slug, ?int $parentId = null, string $status = Category::STATUS_PUBLISHED): Category
{
    return Category::query()->create(['name' => $slug, 'slug' => $slug, 'parent_id' => $parentId, 'status' => $status]);
}

function adminProductListingProduct(Category $category, Brand $brand, string $slug, bool $active = true): Product
{
    return Product::query()->create([
        'category_id' => $category->id, 'brand_id' => $brand->id,
        'name' => $slug, 'slug' => $slug, 'is_active' => $active,
    ]);
}

function adminProductListingIds(array $data): array
{
    return collect($data)->pluck('id')->sort()->values()->all();
}

test('direct and tree scopes include the selected category and only nondeleted descendants', function (): void {
    $brand = Brand::query()->create(['name' => 'Listing brand', 'slug' => 'listing-brand']);
    $root = adminProductListingCategory('listing-root');
    $child = adminProductListingCategory('listing-hidden-child', $root->id, Category::STATUS_HIDDEN);
    $leaf = adminProductListingCategory('listing-draft-leaf', $child->id, Category::STATUS_DRAFT);
    $sibling = adminProductListingCategory('listing-sibling', $root->id);
    $other = adminProductListingCategory('listing-other');
    $deletedBranch = adminProductListingCategory('listing-deleted-branch', $root->id);
    $orphanedLeaf = adminProductListingCategory('listing-orphaned-leaf', $deletedBranch->id);
    $deletedBranch->delete();

    $direct = adminProductListingProduct($root, $brand, 'listing-direct');
    $childProduct = adminProductListingProduct($child, $brand, 'listing-child-product');
    $leafProduct = adminProductListingProduct($leaf, $brand, 'listing-leaf-product');
    $siblingProduct = adminProductListingProduct($sibling, $brand, 'listing-sibling-product');
    adminProductListingProduct($other, $brand, 'listing-other-product');
    adminProductListingProduct($orphanedLeaf, $brand, 'listing-orphaned-product');
    $deletedProduct = adminProductListingProduct($leaf, $brand, 'listing-deleted-product');
    $deletedProduct->delete();

    $this->getJson("/api/v1/admin/products?category_id={$root->id}")
        ->assertOk()->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.id', $direct->id)
        ->assertJsonPath('data.0.category.id', $root->id)
        ->assertJsonPath('data.0.category.name', $root->name)
        ->assertJsonPath('data.0.brand.id', $brand->id)
        ->assertJsonPath('data.0.brand.name', $brand->name);
    $this->getJson("/api/v1/admin/products?category_id={$root->id}&category_scope=direct")
        ->assertOk()->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.id', $direct->id);
    $rootTree = $this->getJson("/api/v1/admin/products?category_id={$root->id}&category_scope=tree")
        ->assertOk()->assertJsonPath('meta.pagination.total', 4);
    expect(adminProductListingIds($rootTree->json('data')))->toBe(adminProductListingIds([
        ['id' => $direct->id], ['id' => $childProduct->id],
        ['id' => $leafProduct->id], ['id' => $siblingProduct->id],
    ]));

    $childTree = $this->getJson("/api/v1/admin/products?category_id={$child->id}&category_scope=tree")
        ->assertOk()->assertJsonPath('meta.pagination.total', 2);
    expect(adminProductListingIds($childTree->json('data')))->toBe(adminProductListingIds([
        ['id' => $childProduct->id], ['id' => $leafProduct->id],
    ]));
    $this->getJson("/api/v1/admin/products?category_id={$leaf->id}&category_scope=tree")
        ->assertOk()->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.id', $leafProduct->id);
});

test('tree requires a valid nondeleted category and invalid scopes fail validation', function (): void {
    $deleted = adminProductListingCategory('invalid-target');
    $deleted->delete();

    foreach ([
        '/api/v1/admin/products?category_scope=tree',
        '/api/v1/admin/products?category_scope=all',
        '/api/v1/admin/products?category_id=999999',
        "/api/v1/admin/products?category_id={$deleted->id}",
        '/api/v1/admin/products?category_id=',
    ] as $url) {
        $this->getJson($url)->assertUnprocessable();
    }
});

test('scope composes with name search brand active filter and pagination', function (): void {
    $root = adminProductListingCategory('filter-root');
    $child = adminProductListingCategory('filter-child', $root->id);
    $brand = Brand::query()->create(['name' => 'Filter brand', 'slug' => 'filter-brand']);
    $otherBrand = Brand::query()->create(['name' => 'Other brand', 'slug' => 'other-brand']);
    $first = adminProductListingProduct($root, $brand, 'Serum Alpha');
    $second = adminProductListingProduct($child, $brand, 'Serum Beta');
    adminProductListingProduct($child, $brand, 'Serum Inactive', false);
    adminProductListingProduct($child, $otherBrand, 'Serum Other Brand');
    adminProductListingProduct($child, $brand, 'Cream Gamma');

    $query = "/api/v1/admin/products?category_id={$root->id}&category_scope=tree&search=%20Serum%20&brand_id={$brand->id}&is_active=1&sort=name&per_page=1";
    $firstPage = $this->getJson($query.'&page=1')->assertOk()
        ->assertJsonPath('meta.pagination.total', 2)
        ->assertJsonPath('meta.pagination.per_page', 1)
        ->assertJsonPath('meta.pagination.last_page', 2)
        ->assertJsonPath('data.0.id', $first->id);
    $secondPage = $this->getJson($query.'&page=2')->assertOk()
        ->assertJsonPath('meta.pagination.current_page', 2)
        ->assertJsonPath('data.0.id', $second->id);
    expect(count($firstPage->json('data')))->toBe(1)
        ->and(count($secondPage->json('data')))->toBe(1);
});

test('newest and name sorts use stable id tie breaks', function (): void {
    $category = adminProductListingCategory('sort-category');
    $brand = Brand::query()->create(['name' => 'Sort brand', 'slug' => 'sort-brand']);
    $first = adminProductListingProduct($category, $brand, 'Same name');
    $second = adminProductListingProduct($category, $brand, 'Same name two');
    $third = adminProductListingProduct($category, $brand, 'Alphabetically first');
    $first->update(['name' => 'Equal']);
    $second->update(['name' => 'Equal']);
    DB::table('products')->whereIn('id', [$first->id, $second->id, $third->id])
        ->update(['created_at' => '2026-01-01 00:00:00']);

    $newest = $this->getJson("/api/v1/admin/products?category_id={$category->id}&sort=newest")
        ->assertOk()->json('data');
    expect(collect($newest)->pluck('id')->all())->toBe([$third->id, $second->id, $first->id]);
    $default = $this->getJson("/api/v1/admin/products?category_id={$category->id}")->assertOk()->json('data');
    expect(collect($default)->pluck('id')->all())->toBe([$third->id, $second->id, $first->id]);
    $byName = $this->getJson("/api/v1/admin/products?category_id={$category->id}&sort=name")
        ->assertOk()->json('data');
    expect(collect($byName)->pluck('id')->all())->toBe([$third->id, $first->id, $second->id]);
});

test('listing preserves response fields with nullable image and trashed relations', function (): void {
    $category = adminProductListingCategory('nullable-category');
    $brand = Brand::query()->create(['name' => 'Nullable brand', 'slug' => 'nullable-brand']);
    $product = adminProductListingProduct($category, $brand, 'Nullable product');
    ProductVariant::query()->create([
        'product_id' => $product->id, 'name' => 'Default', 'sku' => 'NULLABLE-SKU',
        'price' => 100000, 'weight' => 100, 'is_active' => true,
    ]);
    $category->delete();
    $brand->delete();

    $this->getJson('/api/v1/admin/products')->assertOk()
        ->assertJsonPath('data.0.id', $product->id)
        ->assertJsonPath('data.0.name', $product->name)
        ->assertJsonPath('data.0.slug', $product->slug)
        ->assertJsonPath('data.0.image_url', null)
        ->assertJsonPath('data.0.primary_image_thumb_url', null)
        ->assertJsonPath('data.0.category', null)
        ->assertJsonPath('data.0.brand', null)
        ->assertJsonPath('data.0.is_active', true)
        ->assertJsonPath('data.0.is_featured', false)
        ->assertJsonPath('data.0.variant_count', 1)
        ->assertJsonStructure(['data' => [['created_at', 'updated_at']]])
        ->assertJsonMissingPath('data.0.variants');
});

test('only valid super admins and branch managers can list products', function (): void {
    Auth::forgetGuards();
    $this->getJson('/api/v1/admin/products')->assertUnauthorized();
    foreach ([UserRole::SuperAdmin, UserRole::BranchManager] as $role) {
        actingAsPortalUser($this, User::factory()->create(['role' => $role]));
        $this->getJson('/api/v1/admin/products')->assertOk();
    }
    foreach ([UserRole::Cashier, UserRole::SalesStaff, UserRole::Technician, UserRole::Customer] as $role) {
        actingAsPortalUser($this, User::factory()->create(['role' => $role]));
        $this->getJson('/api/v1/admin/products')->assertForbidden();
    }
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));
    Auth::guard('web')->getSession()->put('staff_auth_generation', -1);
    $this->getJson('/api/v1/admin/products')->assertUnauthorized();
});
