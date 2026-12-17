<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'category',
    'name',
    'slug',
    'short_description',
    'description',
    'image_url',
    'image_provenance',
    'equipment_review',
    'duration_minutes',
    'price',
    'is_active',
    'sort_order',
    'admin_managed_at',
])]
class Service extends Model
{
    use SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'image_provenance' => 'array',
            'equipment_review' => 'array',
            'duration_minutes' => 'integer',
            'price' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'admin_managed_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<BranchService, $this>
     */
    /** Explicit unresolved/partial review must never be mistaken for a zero-equipment procedure. */
    public function bookingConfigurationComplete(): bool
    {
        return $this->equipment_review === null || (in_array($this->equipment_review['classification'] ?? null, ['zero', 'required'], true)
            && ($this->equipment_review['completeness'] ?? null) !== 'partial'
            && (($this->equipment_review['classification'] ?? null) !== 'required' || $this->equipmentRequirements->isNotEmpty()));
    }

    public function scopeBookableConfiguration(Builder $query): void
    {
        $query->where(fn ($rows) => $rows->whereNull('services.equipment_review')->orWhere(fn ($reviewed) => $reviewed
            ->where(fn ($classification) => $classification->where('services.equipment_review->classification', 'zero')
                ->orWhere(fn ($required) => $required->where('services.equipment_review->classification', 'required')->whereHas('equipmentRequirements')))
            ->where(fn ($complete) => $complete->whereNull('services.equipment_review->completeness')
                ->orWhere('services.equipment_review->completeness', '!=', 'partial'))));
    }

    public function branchServices(): HasMany
    {
        return $this->hasMany(BranchService::class);
    }

    public function equipmentRequirements(): HasMany
    {
        return $this->hasMany(ServiceEquipmentRequirement::class)->orderBy('equipment_type_id');
    }

    /**
     * @return BelongsToMany<Branch, $this>
     */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'branch_services')
            ->withPivot(['is_available', 'capacity'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<Appointment, $this>
     */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    /**
     * @return HasMany<Review, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }
}
