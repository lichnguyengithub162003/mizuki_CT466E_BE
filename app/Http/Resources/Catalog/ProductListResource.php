<?php

namespace App\Http\Resources\Catalog;

use App\Http\Resources\Concerns\SerializesMedia;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductAvailabilityResolver;
use App\Services\Import\ProductImageImportService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductListResource extends JsonResource
{
    use SerializesMedia;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $defaultVariant = $this->variants->firstWhere('id', $this->representative_variant_id) ?? $this->variants
            ->sortBy(fn (ProductVariant $variant): int => $this->effectivePrice($variant))
            ->first();
        $price = $defaultVariant === null ? (int) $this->minimum_price : $this->effectivePrice($defaultVariant);
        $originalPrice = $defaultVariant?->price ?? $price;
        $availability = app(ProductAvailabilityResolver::class)->resolve($this->resource);
        $discountAmount = max(0, $originalPrice - $price);
        $realImages = $this->images->reject(
            fn ($image): bool => $image->image_url === ProductImageImportService::FALLBACK_URL,
        );
        $primaryImageReference = ($realImages->firstWhere('is_primary', true) ?? $realImages->first())?->image_url
            ?? ProductImageImportService::FALLBACK_URL;
        if ($this->representative_variant_id) {
            $primaryImageReference = $realImages->firstWhere('product_variant_id', $this->representative_variant_id)?->image_url ?? $primaryImageReference;
        }
        $primaryImage = $this->mediaUrl($primaryImageReference);
        $rating = $this->resource->effectiveRating();
        $reviewCount = $this->resource->effectiveReviewCount();

        $campaign = $this->relationLoaded('activeCampaigns') ? $this->activeCampaigns->first() : null;

        $presentations = $this->relationLoaded('presentationCampaigns') ? $this->presentationCampaigns : collect($campaign === null ? [] : [$campaign]);

        return [
            'campaigns' => $presentations->map(fn ($row): array => ['id' => $row->id, 'preset' => $row->preset, 'badge' => $row->badge, 'starts_at' => $row->starts_at->toIso8601String(), 'ends_at' => $row->ends_at->toIso8601String()])->values()->all(),
            'campaign' => $campaign === null ? null : ['id' => $campaign->id, 'preset' => $campaign->preset, 'badge' => $campaign->badge, 'ends_at' => $campaign->ends_at->toIso8601String()],
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'category' => [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'parent_id' => $this->category->parent_id,
            ],
            'brand' => [
                'id' => $this->brand->id,
                'name' => $this->brand->name,
            ],
            'primary_image' => $primaryImage,
            'primary_image_url' => $primaryImage,
            'primary_image_card_url' => $this->mediaUrl($primaryImageReference, 'card'),
            'primary_image_thumb_url' => $this->mediaUrl($primaryImageReference, 'thumb'),
            'price' => $price,
            'original_price' => $originalPrice,
            'minimum_price' => (int) $this->minimum_price,
            'has_discount' => $discountAmount > 0,
            'discount' => [
                'amount' => $discountAmount,
                'percentage' => $originalPrice > 0
                    ? (int) round(($discountAmount / $originalPrice) * 100)
                    : 0,
            ],
            'rating' => round($rating, 1),
            'review_count' => $reviewCount,
            'default_variant' => $defaultVariant === null ? null : [
                'id' => $defaultVariant->id,
                'name' => $defaultVariant->name,
                'sku' => $defaultVariant->sku,
                'attributes' => $defaultVariant->attributes ?? [],
                'price' => $defaultVariant->price,
                'sale_price' => $defaultVariant->sale_price,
                'effective_price' => $price,
            ],
            'availability' => $availability,
        ];
    }

    private function effectivePrice(ProductVariant $variant): int
    {
        return $variant->sale_price !== null && $variant->sale_price < $variant->price
            ? $variant->sale_price
            : $variant->price;
    }
}
