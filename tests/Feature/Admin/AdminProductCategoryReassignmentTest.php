<?php

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\BranchInventory;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Admin\AdminPortalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../../Support/PortalStaffSession.php';

uses(RefreshDatabase::class);

function reassignmentCategory(string $slug): Category
{
    return Category::query()->create([
        'name' => $slug,
        'slug' => $slug,
        'sort_order' => 0,
    ]);
}

/** @return array{product: Product, branch: Branch, variant: ProductVariant, image: ProductImage, inventory: BranchInventory} */
function reassignmentProduct(Category $category): array
{
    $branch = Branch::query()->create([
        'code' => 'REASSIGN',
        'name' => 'Reassignment Branch',
        'phone' => '02923730101',
        'email' => 'reassignment@mizuki.test',
        'address' => 'Can Tho',
        'province_code' => '710',
        'ghn_district_id' => 1572,
        'ghn_ward_code' => '550113',
        'is_active' => true,
    ]);
    $brand = Brand::query()->create(['name' => 'Reassignment Brand', 'slug' => 'reassignment-brand', 'is_active' => true]);
    $product = Product::query()->create([
        'category_id' => $category->id,
        'brand_id' => $brand->id,
        'name' => 'Original Product',
        'slug' => 'original-product',
        'short_description' => 'Keep this description',
        'is_active' => true,
        'is_featured' => true,
    ]);
    $variant = ProductVariant::query()->create([
        'product_id' => $product->id,
        'name' => 'Default',
        'sku' => 'REASSIGN-SKU',
        'price' => 120_000,
        'sale_price' => 110_000,
        'weight' => 100,
        'sort_order' => 0,
        'is_active' => true,
    ]);
    $image = ProductImage::query()->create([
        'product_id' => $product->id,
        'image_url' => 'public/products/reassignment.jpg',
        'alt_text' => 'Original image',
        'sort_order' => 0,
        'is_primary' => true,
    ]);
    $inventory = BranchInventory::query()->create([
        'branch_id' => $branch->id,
        'product_variant_id' => $variant->id,
        'quantity' => 18,
        'reserved_quantity' => 1,
        'reorder_level' => 5,
    ]);

    return compact('product', 'branch', 'variant', 'image', 'inventory');
}

function coordinatedCreatePayload(Category $category, Brand $brand, string $slug): array
{
    return [
        'category_id' => $category->id,
        'brand_id' => $brand->id,
        'name' => $slug,
        'slug' => $slug,
        'variants' => [[
            'name' => 'Default',
            'sku' => strtoupper($slug).'-SKU',
            'price' => 100_000,
            'weight' => 100,
        ]],
    ];
}

test('authorized Product editors can reassign only the category through PATCH', function (UserRole $role): void {
    $original = reassignmentCategory('original-category');
    $target = reassignmentCategory('target-category');
    $fixture = reassignmentProduct($original);
    $product = $fixture['product'];
    $actor = User::factory()->create(['role' => $role, 'branch_id' => $role === UserRole::BranchManager ? $fixture['branch']->id : null]);
    actingAsPortalUser($this, $actor);

    $this->patchJson("/api/v1/admin/products/{$product->id}", ['category_id' => $target->id])
        ->assertOk()
        ->assertJsonPath('data.id', $product->id)
        ->assertJsonPath('data.category.id', $target->id)
        ->assertJsonPath('data.category.name', $target->name)
        ->assertJsonPath('data.name', 'Original Product')
        ->assertJsonPath('data.variants.0.sku', 'REASSIGN-SKU');

    $saved = $product->fresh();
    expect($saved->category_id)->toBe($target->id)
        ->and($saved->brand_id)->toBe($product->brand_id)
        ->and($saved->name)->toBe('Original Product')
        ->and($saved->slug)->toBe('original-product')
        ->and($saved->short_description)->toBe('Keep this description')
        ->and($saved->is_active)->toBeTrue()
        ->and($saved->is_featured)->toBeTrue()
        ->and($fixture['variant']->fresh()->sku)->toBe('REASSIGN-SKU')
        ->and($fixture['variant']->fresh()->price)->toBe(120_000)
        ->and($fixture['variant']->fresh()->sale_price)->toBe(110_000)
        ->and($fixture['image']->fresh()->image_url)->toBe('public/products/reassignment.jpg')
        ->and($fixture['inventory']->fresh()->quantity)->toBe(18);
})->with([UserRole::SuperAdmin, UserRole::BranchManager]);

test('omitting category_id from Product PATCH preserves the assignment', function (): void {
    $category = reassignmentCategory('original-category');
    $product = reassignmentProduct($category)['product'];
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));

    $this->patchJson("/api/v1/admin/products/{$product->id}", ['name' => 'Renamed Product'])
        ->assertOk()
        ->assertJsonPath('data.category.id', $category->id)
        ->assertJsonPath('data.name', 'Renamed Product');

    expect($product->fresh()->category_id)->toBe($category->id);
});

test('Product PATCH rejects invalid category targets without changing any Product fields', function (string $targetKind): void {
    $original = reassignmentCategory('original-category');
    $fixture = reassignmentProduct($original);
    $product = $fixture['product'];
    $target = match ($targetKind) {
        'missing' => 999_999,
        'malformed' => 'not-an-id',
        'null' => null,
        'deleted' => (function (): int {
            $category = reassignmentCategory('deleted-category');
            $category->delete();

            return $category->id;
        })(),
    };
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));

    $this->patchJson("/api/v1/admin/products/{$product->id}", [
        'category_id' => $target,
        'name' => 'Must not persist',
    ])->assertUnprocessable()->assertJsonPath('success', false)->assertJsonStructure(['data' => ['errors' => ['category_id']]]);

    expect($product->fresh()->category_id)->toBe($original->id)
        ->and($product->fresh()->name)->toBe('Original Product')
        ->and($fixture['variant']->fresh()->price)->toBe(120_000)
        ->and($fixture['image']->fresh()->image_url)->toBe('public/products/reassignment.jpg');
})->with(['missing', 'malformed', 'null', 'deleted']);

test('roles without Product mutation permission cannot reassign a category', function (UserRole $role): void {
    $original = reassignmentCategory('original-category');
    $target = reassignmentCategory('target-category');
    $fixture = reassignmentProduct($original);
    $product = $fixture['product'];
    $actor = User::factory()->create(['role' => $role, 'branch_id' => $fixture['branch']->id]);
    actingAsPortalUser($this, $actor);

    $this->patchJson("/api/v1/admin/products/{$product->id}", ['category_id' => $target->id])
        ->assertForbidden();

    expect($product->fresh()->category_id)->toBe($original->id);
})->with([UserRole::Cashier, UserRole::SalesStaff, UserRole::Technician]);

test('a committed reassignment makes Category deletion detect the direct Product', function (): void {
    $original = reassignmentCategory('original-category');
    $target = reassignmentCategory('target-category');
    $product = reassignmentProduct($original)['product'];
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));

    $this->patchJson("/api/v1/admin/products/{$product->id}", ['category_id' => $target->id])
        ->assertOk();
    $this->deleteJson("/api/v1/admin/categories/{$target->id}")
        ->assertStatus(409)->assertJsonPath('success', false);

    expect($product->fresh()->category_id)->toBe($target->id)
        ->and($target->fresh()->deleted_at)->toBeNull();
});

test('a deleted destination rejects PATCH without leaking database errors or changing Product data', function (): void {
    $original = reassignmentCategory('original-category');
    $target = reassignmentCategory('target-category');
    $fixture = reassignmentProduct($original);
    $product = $fixture['product'];
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));

    $this->deleteJson("/api/v1/admin/categories/{$target->id}")->assertOk();
    $this->patchJson("/api/v1/admin/products/{$product->id}", [
        'category_id' => $target->id,
        'name' => 'Must not persist',
    ])->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonStructure(['data' => ['errors' => ['category_id']]])
        ->assertDontSee('SQLSTATE');

    expect($product->fresh()->category_id)->toBe($original->id)
        ->and($product->fresh()->name)->toBe('Original Product')
        ->and($fixture['variant']->fresh()->sku)->toBe('REASSIGN-SKU')
        ->and($fixture['image']->fresh()->image_url)->toBe('public/products/reassignment.jpg')
        ->and($fixture['inventory']->fresh()->quantity)->toBe(18);
});

test('service rechecks destination inside the mutation even after request validation could have passed', function (): void {
    $original = reassignmentCategory('original-category');
    $target = reassignmentCategory('target-category');
    $product = reassignmentProduct($original)['product'];
    $actor = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $target->delete();

    expect(fn () => app(AdminPortalService::class)->updateProduct($actor, $product->id, [
        'category_id' => $target->id,
        'name' => 'Must not persist',
    ]))->toThrow(ValidationException::class);

    expect($product->fresh()->category_id)->toBe($original->id)
        ->and($product->fresh()->name)->toBe('Original Product');
});

test('a committed Product create blocks deletion of its direct Category', function (): void {
    $category = reassignmentCategory('create-target');
    $brand = Brand::query()->create(['name' => 'Create brand', 'slug' => 'create-brand']);
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));

    $id = $this->postJson('/api/v1/admin/products', coordinatedCreatePayload($category, $brand, 'created-product'))
        ->assertCreated()
        ->assertJsonPath('data.category.id', $category->id)
        ->assertJsonPath('data.variants.0.sku', 'CREATED-PRODUCT-SKU')
        ->json('data.id');
    $this->deleteJson("/api/v1/admin/categories/{$category->id}")
        ->assertStatus(409)->assertJsonPath('success', false);

    expect(Product::query()->findOrFail($id)->category_id)->toBe($category->id)
        ->and($category->fresh()->deleted_at)->toBeNull();
});

test('Product create rejects a deleted Category without persisting related records', function (): void {
    $category = reassignmentCategory('deleted-create-target');
    $brand = Brand::query()->create(['name' => 'Create brand', 'slug' => 'create-brand']);
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));
    $this->deleteJson("/api/v1/admin/categories/{$category->id}")->assertOk();

    $this->postJson('/api/v1/admin/products', coordinatedCreatePayload($category, $brand, 'rejected-product'))
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonStructure(['data' => ['errors' => ['category_id']]])
        ->assertDontSee('SQLSTATE');

    expect(Product::query()->count())->toBe(0)
        ->and(ProductVariant::query()->count())->toBe(0)
        ->and(ProductImage::query()->count())->toBe(0);
});

test('Product create rechecks a destination deleted after request validation could have passed', function (): void {
    $category = reassignmentCategory('stale-create-target');
    $brand = Brand::query()->create(['name' => 'Create brand', 'slug' => 'create-brand']);
    $actor = User::factory()->create(['role' => UserRole::SuperAdmin]);
    $validatedData = coordinatedCreatePayload($category, $brand, 'stale-product');
    $category->delete();

    expect(fn () => app(AdminPortalService::class)->createProduct($actor, $validatedData))
        ->toThrow(ValidationException::class);

    expect(Product::query()->count())->toBe(0)
        ->and(ProductVariant::query()->count())->toBe(0)
        ->and(ProductImage::query()->count())->toBe(0);
});

test('Product create still promotes a staged image with its variant', function (): void {
    Storage::fake('public');
    Storage::fake('local');
    config()->set('media.public_driver', 'local');
    config()->set('media.public_disk', 'public');
    config()->set('media.private_disk', 'local');
    $category = reassignmentCategory('media-create-target');
    $brand = Brand::query()->create(['name' => 'Create brand', 'slug' => 'create-brand']);
    actingAsPortalUser($this, User::factory()->create(['role' => UserRole::SuperAdmin]));
    $image = UploadedFile::fake()->createWithContent(
        'product.png',
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true),
    )->mimeType('image/png');
    $token = $this->post('/api/v1/admin/media/images', ['image' => $image], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.upload_token');

    $payload = coordinatedCreatePayload($category, $brand, 'media-created-product');
    $payload['images'] = [['upload_token' => $token, 'sort_order' => 0, 'is_primary' => true]];
    $id = $this->postJson('/api/v1/admin/products', $payload)
        ->assertCreated()->assertJsonPath('data.variant_count', 1)->json('data.id');

    $saved = Product::query()->with(['images', 'variants'])->findOrFail($id);
    $key = $saved->images->firstOrFail()->image_url;
    expect($saved->variants)->toHaveCount(1)
        ->and($key)->toStartWith("public/products/{$id}/gallery/");
    Storage::disk('public')->assertExists($key);
});
