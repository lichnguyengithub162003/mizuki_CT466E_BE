<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

#[Fillable([
    'code',
    'status',
    'source',
    'external_id',
    'source_url',
    'source_variant_groups',
    'category_id',
    'brand_id',
    'name',
    'slug',
    'short_description',
    'description',
    'ingredients',
    'usage_instructions',
    'specifications',
    'origin_country',
    'is_active',
    'is_featured',
    'external_rating',
    'external_review_count',
])]
class Product extends Model
{
    use SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'representative_variant_id' => 'integer',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'specifications' => 'array',
            'source_variant_groups' => 'array',
            'external_rating' => 'decimal:2',
            'external_review_count' => 'integer',
            'availability_changed_at' => 'datetime',
            'brand_featured_sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $product): void {
            if (! $product->exists && ! $product->code) {
                $product->code = 'PR'.strtoupper((string) Str::ulid());
            }
            if ($product->exists && $product->getOriginal('status') === 'draft' && ! $product->isDirty('status') && $product->isDirty('is_active') && $product->is_active) {
                throw ValidationException::withMessages(['status' => ['Bản nháp phải được xuất bản qua luồng kiểm tra dữ liệu.']]);
            }
            if ($product->isDirty('status') && $product->status !== null) {
                $product->is_active = $product->status === 'published';
            } elseif ($product->isDirty('is_active') && $product->status !== null) {
                $product->status = $product->is_active ? 'published' : 'unpublished';
            }
            if ($product->isDirty('is_active')) {
                $product->availability_changed_at = $product->is_active ? null : now();
            }
        });
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * @return HasMany<ProductVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /**
     * @return HasMany<ProductImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->where('role', 'gallery');
    }

    /**
     * @return HasMany<Review, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /**
     * @return HasMany<ProductQuestion, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(ProductQuestion::class);
    }

    /**
     * @return HasMany<ProductFavorite, $this>
     */
    public function favorites(): HasMany
    {
        return $this->hasMany(ProductFavorite::class);
    }

    public function effectiveReviewCount(): int
    {
        $internalReviewCount = (int) ($this->reviews_count ?? 0);

        return $internalReviewCount > 0
            ? $internalReviewCount
            : (int) ($this->external_review_count ?? 0);
    }

    public function effectiveRating(): float
    {
        return (int) ($this->reviews_count ?? 0) > 0
            ? (float) ($this->reviews_avg_rating ?? 0)
            : (float) ($this->external_rating ?? 0);
    }

    public static function effectiveReviewCountSql(string $reviewAlias): string
    {
        return "CASE WHEN COALESCE({$reviewAlias}.review_count, 0) > 0 "
            ."THEN {$reviewAlias}.review_count ELSE COALESCE(products.external_review_count, 0) END";
    }

    public static function effectiveRatingSql(string $reviewAlias): string
    {
        return "CASE WHEN COALESCE({$reviewAlias}.review_count, 0) > 0 "
            ."THEN COALESCE({$reviewAlias}.average_rating, 0) ELSE COALESCE(products.external_rating, 0) END";
    }

    public function campaigns(): BelongsToMany
    {
        return $this->belongsToMany(ProductCampaign::class, 'product_campaign_items')->orderByDesc('priority')->orderByDesc('product_campaigns.id');
    }

    public function presentationCampaigns(): BelongsToMany
    {
        return $this->campaigns()->where('product_campaigns.is_active', true)->where('placement', 'catalog')->where('ends_at', '>', now());
    }

    public function activeCampaigns(): BelongsToMany
    {
        return $this->campaigns()->where('product_campaigns.is_active', true)->where('placement', 'catalog')->where('starts_at', '<=', now())->where('ends_at', '>', now());
    }
}
