<?php

namespace App\Repositories;

use App\Enums\UserRole;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class AdminServiceRepository
{
    public function scopedQuery(User $actor): Builder
    {
        $query = Service::query();
        if ($actor->role !== UserRole::SuperAdmin) {
            $query->whereHas('branches', fn (Builder $branch) => $branch->whereKey($actor->branch_id ?? 0));
        }

        return $query->with(['equipmentRequirements.equipmentType', 'branches' => function ($branch) use ($actor): void {
            if ($actor->role !== UserRole::SuperAdmin) {
                $branch->whereKey($actor->branch_id ?? 0);
            }
            $branch->orderBy('branches.id');
        }]);
    }

    public function paginate(User $actor, array $filters): LengthAwarePaginator
    {
        $query = $this->scopedQuery($actor);
        if ($filters['trash'] ?? false) {
            $query->onlyTrashed();
        }
        if (($filters['search'] ?? '') !== '') {
            $keyword = $filters['search'];
            $query->where(fn (Builder $nested) => $nested->where('name', 'like', "%{$keyword}%")->orWhere('slug', 'like', "%{$keyword}%"));
        }
        foreach (['category', 'is_active'] as $field) {
            if (array_key_exists($field, $filters)) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['branch_id'])) {
            // A manager cannot use a second branch filter to infer shared-service membership.
            if ($actor->role !== UserRole::SuperAdmin && (int) $filters['branch_id'] !== $actor->branch_id) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereHas('branches', fn (Builder $branch) => $branch->whereKey($filters['branch_id']));
            }
        }

        return $query->orderBy($filters['sort_by'] ?? 'sort_order', $filters['sort_direction'] ?? 'asc')
            ->orderBy('id', $filters['sort_direction'] ?? 'asc')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }
}
