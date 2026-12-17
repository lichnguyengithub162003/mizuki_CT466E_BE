<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\Catalog\ProductListResource;
use App\Http\Resources\Concerns\SerializesMedia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    use SerializesMedia;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $image = $this->relationLoaded('images') ? $this->images->first() : null;

        return [
            'id' => $this->id,
            'representative_variant_id' => $this->representative_variant_id,
            'presentation' => $this->when($this->relationLoaded('activeCampaigns') && $this->brand !== null && $this->category !== null && $this->variants->contains(fn ($variant) => $variant->is_active && $variant->price > 0), function () use ($request): array {
                $product = clone $this->resource;
                $product->setRelation('variants', $this->variants->where('is_active', true)->values());
                $product->minimum_price = $product->variants->min(fn ($variant) => $variant->sale_price ?? $variant->price) ?? 0;

                return (new ProductListResource($product))->toArray($request);
            }),
            'code' => $this->code ?? 'PR'.$this->id,
            'status' => $this->status ?? ($this->is_active ? 'published' : 'unpublished'),
            'deleted_at' => $this->deleted_at?->toISOString(),
            'name' => $this->name,
            'slug' => $this->slug,
            'short_description' => $this->short_description,
            'description' => $this->description,
            'ingredients' => $this->ingredients,
            'usage_instructions' => $this->usage_instructions,
            'specifications' => $this->specifications,
            'origin_country' => $this->origin_country,
            'is_active' => (bool) $this->is_active,
            'is_featured' => (bool) $this->is_featured,
            'brand_featured_sort_order' => $this->brand_featured_sort_order,
            'image_url' => $this->mediaUrl($image?->image_url),
            'source' => $this->source,
            'external_id' => $this->external_id,
            'source_url' => $this->source_url,
            'source_variant_groups' => $this->source_variant_groups,
            'brand' => $this->whenLoaded('brand', fn () => $this->brand === null ? null : ['id' => $this->brand->id, 'name' => $this->brand->name, 'slug' => $this->brand->slug]),
            'category' => $this->whenLoaded('category', fn () => $this->category === null ? null : ['id' => $this->category->id, 'name' => $this->category->name, 'slug' => $this->category->slug]),
            'variant_count' => (int) ($this->variants_count ?? ($this->relationLoaded('variants') ? $this->variants->count() : 0)),
            'images' => $this->whenLoaded('images', fn () => $this->images->map(fn ($item): array => [
                'id' => $item->id,
                'product_variant_id' => $item->product_variant_id,
                'image_url' => $this->mediaUrl($item->image_url),
                'alt_text' => $item->alt_text,
                'sort_order' => $item->sort_order,
                'is_primary' => (bool) $item->is_primary,
            ])->values()->all()),
            'variants' => $this->whenLoaded('variants', fn () => $this->variants->map(fn ($variant): array => [
                'id' => $variant->id,
                'name' => $variant->name,
                'sku' => $variant->sku,
                'barcode' => $variant->barcode,
                'attributes' => $variant->attributes,
                'price' => $variant->price,
                'sale_price' => $variant->sale_price,
                'effective_price' => $variant->sale_price ?? $variant->price,
                'weight' => $variant->weight,
                'sort_order' => $variant->sort_order,
                'is_active' => (bool) $variant->is_active,
                'inventory' => $variant->relationLoaded('inventories') ? $variant->inventories->map(fn ($inventory): array => [
                    'id' => $inventory->id,
                    'branch' => ['id' => $inventory->branch->id, 'name' => $inventory->branch->name],
                    'quantity' => $inventory->quantity,
                    'reserved_quantity' => $inventory->reserved_quantity,
                    'available_quantity' => $inventory->quantity - $inventory->reserved_quantity,
                ])->values()->all() : [],
            ])->values()->all()),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
