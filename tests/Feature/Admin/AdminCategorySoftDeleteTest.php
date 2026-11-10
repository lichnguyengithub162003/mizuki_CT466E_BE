<?php

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Support/PortalStaffSession.php';

uses(RefreshDatabase::class);

function deletableCategory(string $slug, ?Category $parent = null, array $attributes = []): Category
{
    return Category::query()->create(array_merge([
        'name' => $slug,
        'slug' => $slug,
        'parent_id' => $parent?->id,
    ], $attributes));
}

function productInCategory(Category $category, string $slug, bool $active = true): Product
{
    $brand = Brand::query()->firstOrCreate(['slug' => 'delete-test-brand'], ['name' => 'Delete test brand']);

    return Product::query()->create([
        'category_id' => $category->id,
        'brand_id' => $brand->id,
        'name' => $slug,
        'slug' => $slug,
        'is_active' => $active,
    ]);
}

function deleteAsSuperAdmin(object $test, Category $category): mixed
{
    actingAsPortalUser($test, User::factory()->create(['role' => UserRole::SuperAdmin]));

    return $test->deleteJson("/api/v1/admin/categories/{$category->id}");
}

test('deletes a leaf softly and excludes it from admin listing', function (): void {
    $target = deletableCategory('delete-leaf');
    $other = deletableCategory('keep-other');

    deleteAsSuperAdmin($this, $target)
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.id', $target->id);

    $deleted = Category::withTrashed()->findOrFail($target->id);
    expect(Category::query()->find($target->id))->toBeNull()
        ->and($deleted->deleted_at)->not->toBeNull()
        ->and($deleted->deleted_from_parent_id)->toBeNull()
        ->and($deleted->delete_snapshot_captured)->toBeTrue()
        ->and(Category::query()->findOrFail($other->id)->parent_id)->toBeNull();

    $this->getJson('/api/v1/admin/categories?mode=flat')
        ->assertOk()
        ->assertJsonMissing(['id' => $target->id]);
});

test('direct active and inactive products block deletion without mutations', function (bool $active): void {
    $target = deletableCategory('blocked-parent');
    $child = deletableCategory('blocked-child', $target);
    $product = productInCategory($target, 'blocking-product', $active);

    deleteAsSuperAdmin($this, $target)
        ->assertStatus(409)
        ->assertJsonPath('success', false);

    expect($target->fresh()->deleted_at)->toBeNull()
        ->and($target->fresh()->delete_snapshot_captured)->toBeFalse()
        ->and($target->fresh()->deleted_from_parent_id)->toBeNull()
        ->and($child->fresh()->parent_id)->toBe($target->id)
        ->and($product->fresh()->category_id)->toBe($target->id);
})->with([true, false]);

test('soft deleted direct products do not block deletion', function (): void {
    $target = deletableCategory('previous-product-parent');
    $product = productInCategory($target, 'previous-product');
    $product->delete();

    deleteAsSuperAdmin($this, $target)->assertOk();

    expect(Category::withTrashed()->findOrFail($target->id)->trashed())->toBeTrue()
        ->and(Product::withTrashed()->findOrFail($product->id)->category_id)->toBe($target->id);
});

test('deleting a parent promotes children to the grandparent and preserves descendants and product assignments', function (): void {
    $root = deletableCategory('delete-root-parent');
    $target = deletableCategory('delete-middle', $root);
    $child = deletableCategory('promoted-child', $target, [
        'status' => Category::STATUS_DRAFT,
        'is_featured' => true,
        'image_url' => 'public/categories/child.jpg',
        'sort_order' => 7,
    ]);
    $grandchild = deletableCategory('preserved-grandchild', $child, [
        'status' => Category::STATUS_HIDDEN,
        'is_featured' => true,
    ]);
    $product = productInCategory($grandchild, 'descendant-product');
    $sibling = deletableCategory('untouched-sibling', $root);

    deleteAsSuperAdmin($this, $target)->assertOk();

    $promoted = $child->fresh();
    expect($promoted->parent_id)->toBe($root->id)
        ->and($promoted->status)->toBe(Category::STATUS_DRAFT)
        ->and($promoted->is_featured)->toBeTrue()
        ->and($promoted->image_url)->toBe('public/categories/child.jpg')
        ->and($promoted->sort_order)->toBe(7)
        ->and($grandchild->fresh()->parent_id)->toBe($child->id)
        ->and($grandchild->fresh()->status)->toBe(Category::STATUS_HIDDEN)
        ->and($grandchild->fresh()->is_featured)->toBeTrue()
        ->and($product->fresh()->category_id)->toBe($grandchild->id)
        ->and($sibling->fresh()->parent_id)->toBe($root->id)
        ->and(Category::withTrashed()->findOrFail($target->id)->trashed())->toBeTrue()
        ->and(Category::withTrashed()->findOrFail($target->id)->deleted_from_parent_id)->toBe($root->id)
        ->and(Category::withTrashed()->findOrFail($target->id)->delete_snapshot_captured)->toBeTrue();
});

test('deleting a root promotes direct children to roots without renumbering', function (): void {
    $root = deletableCategory('root-to-delete');
    $child = deletableCategory('root-promoted-child', $root, ['sort_order' => 12]);
    $grandchild = deletableCategory('root-preserved-grandchild', $child);
    $product = productInCategory($child, 'promoted-product');

    deleteAsSuperAdmin($this, $root)->assertOk();

    expect($child->fresh()->parent_id)->toBeNull()
        ->and($child->fresh()->sort_order)->toBe(12)
        ->and($grandchild->fresh()->parent_id)->toBe($child->id)
        ->and($product->fresh()->category_id)->toBe($child->id)
        ->and(Category::withTrashed()->findOrFail($root->id)->delete_snapshot_captured)->toBeTrue()
        ->and(Category::withTrashed()->findOrFail($root->id)->deleted_from_parent_id)->toBeNull();
});

test('deleting an ancestor does not rewrite an already deleted child snapshot', function (): void {
    $root = deletableCategory('snapshot-root');
    $parent = deletableCategory('snapshot-parent', $root);
    $deletedChild = deletableCategory('snapshot-deleted-child', $parent, [
        'status' => Category::STATUS_DRAFT,
        'is_featured' => true,
        'image_url' => 'public/categories/deleted-child.jpg',
    ]);
    $activeChild = deletableCategory('snapshot-active-child', $parent, ['sort_order' => 9]);
    $grandchild = deletableCategory('snapshot-grandchild', $activeChild);
    $product = productInCategory($grandchild, 'snapshot-descendant-product');

    deleteAsSuperAdmin($this, $deletedChild)->assertOk();
    $deletedAt = Category::withTrashed()->findOrFail($deletedChild->id)->deleted_at;
    deleteAsSuperAdmin($this, $parent)->assertOk();

    $stillDeleted = Category::withTrashed()->findOrFail($deletedChild->id);
    expect($stillDeleted->parent_id)->toBe($parent->id)
        ->and($stillDeleted->deleted_from_parent_id)->toBe($parent->id)
        ->and($stillDeleted->delete_snapshot_captured)->toBeTrue()
        ->and($stillDeleted->deleted_at->equalTo($deletedAt))->toBeTrue()
        ->and($stillDeleted->status)->toBe(Category::STATUS_DRAFT)
        ->and($stillDeleted->is_featured)->toBeTrue()
        ->and($stillDeleted->image_url)->toBe('public/categories/deleted-child.jpg')
        ->and($activeChild->fresh()->parent_id)->toBe($root->id)
        ->and($activeChild->fresh()->sort_order)->toBe(9)
        ->and($grandchild->fresh()->parent_id)->toBe($activeChild->id)
        ->and($product->fresh()->category_id)->toBe($grandchild->id);
});

test('a new deletion after explicit model restore replaces the previous parent snapshot', function (): void {
    $firstRoot = deletableCategory('first-snapshot-root');
    $secondRoot = deletableCategory('second-snapshot-root');
    $child = deletableCategory('repeat-snapshot-child', $firstRoot);

    deleteAsSuperAdmin($this, $child)->assertOk();
    $restored = Category::withTrashed()->findOrFail($child->id);
    expect($restored->deleted_from_parent_id)->toBe($firstRoot->id);
    $restored->restore();
    $restored->parent_id = $secondRoot->id;
    $restored->save();

    deleteAsSuperAdmin($this, $restored)->assertOk();

    expect(Category::withTrashed()->findOrFail($child->id)->deleted_from_parent_id)->toBe($secondRoot->id)
        ->and(Category::withTrashed()->findOrFail($child->id)->delete_snapshot_captured)->toBeTrue();
});

test('legacy deleted categories remain distinguishable from captured deleted roots', function (): void {
    $legacy = deletableCategory('legacy-deleted-root');
    $legacy->delete();
    $captured = deletableCategory('captured-deleted-root');
    deleteAsSuperAdmin($this, $captured)->assertOk();

    expect(Category::withTrashed()->findOrFail($legacy->id)->delete_snapshot_captured)->toBeFalse()
        ->and(Category::withTrashed()->findOrFail($legacy->id)->deleted_from_parent_id)->toBeNull()
        ->and(Category::withTrashed()->findOrFail($captured->id)->delete_snapshot_captured)->toBeTrue()
        ->and(Category::withTrashed()->findOrFail($captured->id)->deleted_from_parent_id)->toBeNull();
});

test('missing and already deleted categories consistently return 404', function (): void {
    $target = deletableCategory('already-deleted');
    deleteAsSuperAdmin($this, $target)->assertOk();

    $this->deleteJson("/api/v1/admin/categories/{$target->id}")
        ->assertNotFound()->assertJsonPath('success', false);
    $this->deleteJson('/api/v1/admin/categories/999999')
        ->assertNotFound()->assertJsonPath('success', false);
});

test('guest customer and other staff cannot delete categories', function (): void {
    $target = deletableCategory('authorization-target');
    $url = "/api/v1/admin/categories/{$target->id}";

    $this->deleteJson($url)->assertUnauthorized();
    foreach ([UserRole::Customer, UserRole::BranchManager, UserRole::Cashier, UserRole::SalesStaff, UserRole::Technician] as $role) {
        actingAsPortalUser($this, User::factory()->create(['role' => $role]));
        $this->deleteJson($url)->assertForbidden();
    }

    expect($target->fresh()->deleted_at)->toBeNull();
});

test('revoked and deleted staff sessions cannot delete categories', function (): void {
    $target = deletableCategory('session-target');
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    actingAsPortalUser($this, $admin);
    Auth::guard('web')->getSession()->put('staff_auth_generation', $admin->auth_generation + 1);
    $this->deleteJson("/api/v1/admin/categories/{$target->id}")->assertUnauthorized();

    actingAsPortalUser($this, $admin);
    $admin->delete();
    $this->deleteJson("/api/v1/admin/categories/{$target->id}")->assertUnauthorized();

    expect($target->fresh()->deleted_at)->toBeNull();
});

test('failed soft delete rolls back child promotion', function (): void {
    $root = deletableCategory('rollback-root');
    $target = deletableCategory('rollback-target', $root);
    $child = deletableCategory('rollback-child', $target);
    DB::statement("CREATE TRIGGER reject_category_delete BEFORE UPDATE OF deleted_at ON categories BEGIN SELECT RAISE(ABORT, 'simulated deletion failure'); END");

    deleteAsSuperAdmin($this, $target)
        ->assertStatus(500)
        ->assertJsonPath('success', false)
        ->assertDontSee('simulated deletion failure');

    expect($target->fresh()->deleted_at)->toBeNull()
        ->and($target->fresh()->delete_snapshot_captured)->toBeFalse()
        ->and($target->fresh()->deleted_from_parent_id)->toBeNull()
        ->and($child->fresh()->parent_id)->toBe($target->id);
});
