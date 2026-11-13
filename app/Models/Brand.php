<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'name',
    'slug',
    'logo_url',
    'banner_image',
    'mobile_banner_image',
    'supporting_image',
    'description',
    'follower_count',
    'is_active',
    'status',
    'origin_country',
    'official_website',
    'established_year',
    'partner_name',
    'partner_relationship',
    'partnership_started_at',
    'joined_at',
    'seo_title',
    'seo_description',
    'availability_changed_at',
    'storefront_published',
    'storefront_draft',
])]
class Brand extends Model
{
    use SoftDeletes;

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_HIDDEN = 'hidden';

    public const STATUS_DRAFT = 'draft';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'follower_count' => 'integer',
            'is_active' => 'boolean',
            'established_year' => 'integer',
            'partnership_started_at' => 'date',
            'joined_at' => 'date',
            'availability_changed_at' => 'datetime',
            'storefront_published' => 'array',
            'storefront_draft' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $brand): void {
            if ($brand->isDirty('status')) {
                $brand->is_active = $brand->status === self::STATUS_PUBLISHED;
            } elseif ($brand->isDirty('is_active')) {
                $brand->status = $brand->is_active ? self::STATUS_PUBLISHED : self::STATUS_HIDDEN;
            } elseif (! $brand->exists) {
                $brand->status = self::STATUS_PUBLISHED;
                $brand->is_active = true;
            }

            if ($brand->isDirty('status') || ! $brand->exists) {
                $brand->availability_changed_at = $brand->status === self::STATUS_PUBLISHED ? null : now();
            }
        });
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @return HasMany<Product, $this> */
    public function featuredProducts(): HasMany
    {
        return $this->hasMany(Product::class)
            ->whereNotNull('brand_featured_sort_order')
            ->where('is_active', true)
            ->whereHas('variants', fn ($query) => $query->where('is_active', true))
            ->whereHas('category', fn ($query) => $query->where('status', 'published'))
            ->orderBy('brand_featured_sort_order')
            ->orderBy('id');
    }

    /** @return BelongsToMany<Promotion, $this> */
    public function promotions(): BelongsToMany
    {
        return $this->belongsToMany(Promotion::class, 'brand_promotions')
            ->withPivot('show_on_storefront')->withTimestamps();
    }

    /**
     * @return HasMany<BrandFollow, $this>
     */
    public function follows(): HasMany
    {
        return $this->hasMany(BrandFollow::class);
    }
}
