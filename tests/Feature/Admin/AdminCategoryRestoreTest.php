<?php

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Support/PortalStaffSession.php';

uses(RefreshDatabase::class);

function restoreFixture(string $slug, ?Category $parent = null, array $attributes = []): Category
{
    return Category::query()->create(array_merge([
        'name' => $slug,
        'slug' => str($slug)->slug()->toString(),
        'parent_id' => $parent?->id,
    ], $attributes));
}

function restoreAdmin(object $test): User
{
    $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
    actingAsPortalUser($test, $admin);

    return $admin;
}

function restoreUrl(Category $category): string
{
    return "/api/v1/admin/categories/{$category->id}/restore";
}

test('trash lists only deleted categories with stable pagination and parent context', function (): void {
    $parent = restoreFixture('Trash Parent');
    $first = restoreFixture('Trash First', $parent);
    $second = restoreFixture('Trash Second', $parent);
    $active = restoreFixture('Active Category');
    restoreAdmin($this);
    $this->deleteJson("/api/v1/admin/categories/{$first->id}")->assertOk();
    $this->deleteJson("/api/v1/admin/categories/{$second->id}")->assertOk();
    Category::withTrashed()->whereKey([$first->id, $second->id])
        ->update(['deleted_at' => '2026-01-01 00:00:00']);

    $this->getJson('/api/v1/admin/categories/trash?per_page=1&page=1')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 2)
        ->assertJsonPath('meta.pagination.last_page', 2)
        ->assertJsonPath('data.0.id', $second->id)
        ->assertJsonPath('data.0.deleted_from_parent_id', $parent->id)
        ->assertJsonPath('data.0.delete_snapshot_captured', true)
        ->assertJsonPath('data.0.original_parent.id', $parent->id)
        ->assertJsonPath('data.0.status', Category::STATUS_PUBLISHED)
        ->assertJsonPath('data.0.is_featured', false);
    $this->getJson('/api/v1/admin/categories/trash?per_page=1&page=2')
        ->assertOk()->assertJsonPath('data.0.id', $first->id);
    $this->getJson('/api/v1/admin/categories/trash?search=trash-first')
        ->assertOk()->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.id', $first->id);
    $this->getJson('/api/v1/admin/categories/trash?search=Trash%20Second')
        ->assertOk()->assertJsonPath('data.0.id', $second->id);
    $this->getJson('/api/v1/admin/categories/trash?per_page=101')->assertUnprocessable();

    $listedIds = array_column($this->getJson('/api/v1/admin/categories?mode=flat')
        ->assertOk()->json('data'), 'id');
    expect($listedIds)->toContain($parent->id, $active->id)
        ->not->toContain($first->id, $second->id);
    expect($this->getJson('/api/v1/admin/categories?mode=flat')->json('data.0'))
        ->not->toHaveKey('deleted_at');
});

test('legacy trash entry exposes unknown parent context without inventing it', function (): void {
    $legacy = restoreFixture('Legacy Trash');
    $legacy->delete();
    restoreAdmin($this);

    $this->getJson('/api/v1/admin/categories/trash')
        ->assertOk()
        ->assertJsonPath('data.0.id', $legacy->id)
        ->assertJsonPath('data.0.delete_snapshot_captured', false)
        ->assertJsonPath('data.0.deleted_from_parent_id', null)
        ->assertJsonMissingPath('data.0.original_parent');
});

test('restores a deleted root and preserves its lifecycle and media metadata', function (): void {
    $root = restoreFixture('Restore Root', null, [
        'status' => Category::STATUS_DRAFT,
        'is_featured' => true,
        'image_url' => 'public/categories/restore-root.jpg',
    ]);
    restoreAdmin($this);
    $this->deleteJson("/api/v1/admin/categories/{$root->id}")->assertOk();

    $this->postJson(restoreUrl($root))
        ->assertOk()
        ->assertJsonPath('data.id', $root->id)
        ->assertJsonPath('data.parent_id', null)
        ->assertJsonPath('data.slug', 'restore-root')
        ->assertJsonPath('data.status', Category::STATUS_DRAFT)
        ->assertJsonPath('data.is_featured', true);

    $saved = $root->fresh();
    expect($saved->trashed())->toBeFalse()
        ->and($saved->image_url)->toBe('public/categories/restore-root.jpg')
        ->and($saved->is_active)->toBeFalse()
        ->and($saved->delete_snapshot_captured)->toBeTrue();
    $this->postJson(restoreUrl($root))->assertNotFound();
});

test('restores a child to its valid original parent without moving promoted children back', function (): void {
    $root = restoreFixture('Restore Ancestor');
    $target = restoreFixture('Restore Parent', $root);
    $child = restoreFixture('Promoted Child', $target);
    restoreAdmin($this);
    $this->deleteJson("/api/v1/admin/categories/{$target->id}")->assertOk();

    $this->postJson(restoreUrl($target))
        ->assertOk()->assertJsonPath('data.parent_id', $root->id);

    expect($target->fresh()->parent_id)->toBe($root->id)
        ->and($child->fresh()->parent_id)->toBe($root->id);
});

test('restoring a parent leaves already deleted children deleted', function (): void {
    $root = restoreFixture('Deleted Child Root');
    $parent = restoreFixture('Deleted Child Parent', $root);
    $child = restoreFixture('Deleted Child', $parent);
    restoreAdmin($this);
    $this->deleteJson("/api/v1/admin/categories/{$child->id}")->assertOk();
    $this->deleteJson("/api/v1/admin/categories/{$parent->id}")->assertOk();

    $this->postJson(restoreUrl($parent))->assertOk();

    expect(Category::withTrashed()->findOrFail($child->id)->trashed())->toBeTrue()
        ->and(Category::withTrashed()->findOrFail($child->id)->parent_id)->toBe($parent->id)
        ->and($parent->fresh()->parent_id)->toBe($root->id);
});

test('missing or deleted original parent blocks restore without changing the target', function (bool $missing): void {
    $root = restoreFixture('Unavailable Parent');
    $child = restoreFixture('Unavailable Child', $root);
    restoreAdmin($this);
    $this->deleteJson("/api/v1/admin/categories/{$child->id}")->assertOk();
    if ($missing) {
        $root->forceDelete();
    } else {
        $this->deleteJson("/api/v1/admin/categories/{$root->id}")->assertOk();
    }

    $this->postJson(restoreUrl($child))->assertStatus(409)
        ->assertJsonPath('success', false);

    expect(Category::withTrashed()->findOrFail($child->id)->trashed())->toBeTrue()
        ->and(Category::withTrashed()->findOrFail($child->id)->deleted_from_parent_id)->toBe($root->id);
})->with([false, true]);

test('legacy deleted categories require a later explicit recovery destination', function (): void {
    $legacy = restoreFixture('Legacy Restore');
    $legacy->delete();
    restoreAdmin($this);

    $this->postJson(restoreUrl($legacy))->assertStatus(409)
        ->assertJsonPath('success', false);

    expect(Category::withTrashed()->findOrFail($legacy->id)->trashed())->toBeTrue();
});

test('restore rejects a move that would create level four', function (): void {
    $firstRoot = restoreFixture('Depth First Root');
    $parent = restoreFixture('Depth Parent', $firstRoot);
    $target = restoreFixture('Depth Target', $parent);
    $secondRoot = restoreFixture('Depth Second Root');
    $secondLevel = restoreFixture('Depth Second Level', $secondRoot);
    restoreAdmin($this);
    $this->deleteJson("/api/v1/admin/categories/{$target->id}")->assertOk();
    DB::table('categories')->where('id', $parent->id)->update(['parent_id' => $secondLevel->id]);

    $this->postJson(restoreUrl($target))->assertStatus(409);

    expect(Category::withTrashed()->findOrFail($target->id)->trashed())->toBeTrue();
});

test('restore rejects a cycle in the current parent chain', function (): void {
    $root = restoreFixture('Cycle Restore Root');
    $target = restoreFixture('Cycle Restore Target', $root);
    restoreAdmin($this);
    $this->deleteJson("/api/v1/admin/categories/{$target->id}")->assertOk();
    DB::table('categories')->where('id', $root->id)->update(['parent_id' => $target->id]);

    $this->postJson(restoreUrl($target))->assertStatus(409);

    expect(Category::withTrashed()->findOrFail($target->id)->trashed())->toBeTrue();
});

test('missing and active Category IDs return 404 for restore', function (): void {
    $active = restoreFixture('Active Restore Target');
    restoreAdmin($this);

    $this->postJson(restoreUrl($active))->assertNotFound();
    $this->postJson('/api/v1/admin/categories/999999/restore')->assertNotFound();
});

test('guest customer and other staff cannot access Trash or Restore', function (): void {
    $target = restoreFixture('Permission Restore Target');
    $target->delete();
    $url = restoreUrl($target);

    $this->getJson('/api/v1/admin/categories/trash')->assertUnauthorized();
    $this->postJson($url)->assertUnauthorized();
    foreach ([UserRole::Customer, UserRole::BranchManager, UserRole::Cashier, UserRole::SalesStaff, UserRole::Technician] as $role) {
        actingAsPortalUser($this, User::factory()->create(['role' => $role]));
        $this->getJson('/api/v1/admin/categories/trash')->assertForbidden();
        $this->postJson($url)->assertForbidden();
    }

    expect(Category::withTrashed()->findOrFail($target->id)->trashed())->toBeTrue();
});

test('revoked staff session cannot access Trash or Restore', function (): void {
    $target = restoreFixture('Revoked Restore Target');
    $target->delete();
    $admin = restoreAdmin($this);
    Auth::guard('web')->getSession()->put('staff_auth_generation', $admin->auth_generation + 1);

    $this->getJson('/api/v1/admin/categories/trash')->assertUnauthorized();
    $this->postJson(restoreUrl($target))->assertUnauthorized();
});

test('restore failure rolls back the Category state and returns a safe error', function (): void {
    $root = restoreFixture('Rollback Restore Root');
    $target = restoreFixture('Rollback Restore Target', $root);
    restoreAdmin($this);
    $this->deleteJson("/api/v1/admin/categories/{$target->id}")->assertOk();
    DB::statement("CREATE TRIGGER reject_category_restore BEFORE UPDATE OF deleted_at ON categories WHEN NEW.deleted_at IS NULL BEGIN SELECT RAISE(ABORT, 'simulated restore failure'); END");

    $this->postJson(restoreUrl($target))
        ->assertStatus(500)
        ->assertJsonPath('success', false)
        ->assertDontSee('simulated restore failure');

    $saved = Category::withTrashed()->findOrFail($target->id);
    expect($saved->trashed())->toBeTrue()
        ->and($saved->parent_id)->toBe($root->id)
        ->and($saved->deleted_from_parent_id)->toBe($root->id);
});
