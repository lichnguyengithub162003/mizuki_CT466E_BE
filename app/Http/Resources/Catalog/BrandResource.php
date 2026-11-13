<?php

namespace App\Http\Resources\Catalog;

use App\Http\Resources\Concerns\SerializesMedia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BrandResource extends JsonResource
{
    use SerializesMedia;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $logoUrl = $this->brandLogoUrl($this->logo_url, $this->slug, $this->name);
        $bannerUrl = $this->mediaUrl($this->banner_image);
        $storefront = $this->storefront_published;
        if ($storefront !== null && isset($storefront['assets'])) {
            foreach ($storefront['assets'] as $key => $reference) {
                $storefront['assets'][$key] = $this->mediaUrl($reference);
            }
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'logo_url' => $logoUrl,
            'logo' => $logoUrl,
            'banner_image' => $bannerUrl,
            'logo_rendition_url' => $this->brandLogoUrl($this->logo_url, $this->slug, $this->name, 'brand_logo'),
            'banner_rendition_url' => $this->mediaUrl($this->banner_image, 'brand_banner'),
            'mobile_banner_image' => $this->mediaUrl($this->mobile_banner_image),
            'supporting_image' => $this->mediaUrl($this->supporting_image),
            'description' => $this->description,
            'follower_count' => (int) $this->follower_count,
            'storefront' => $storefront,
            'featured_products' => $this->whenLoaded('featuredProducts', fn () => $this->featuredProducts
                ->map(fn ($product): array => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'image_url' => $this->mediaUrl($product->images->first()?->image_url, 'thumb'),
                ])->values()->all()),
            'promotions' => $this->whenLoaded('promotions', fn () => $this->promotions
                ->map(fn ($promotion): array => [
                    'id' => $promotion->id,
                    'name' => $promotion->name,
                    'code' => $promotion->code,
                    'discount_type' => $promotion->discount_type,
                    'discount_value' => $promotion->discount_value,
                    'ends_at' => $promotion->ends_at?->toISOString(),
                ])->values()->all()),
        ];
    }
}
