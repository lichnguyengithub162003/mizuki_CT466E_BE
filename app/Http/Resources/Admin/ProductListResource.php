<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;

class ProductListResource extends ProductResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $payload = parent::toArray($request);
        $primaryImageReference = $this->relationLoaded('images')
            ? $this->images->first()?->image_url
            : null;

        unset($payload['description'], $payload['ingredients'], $payload['usage_instructions'], $payload['specifications'], $payload['images']);
        $payload['min_price'] = $this->min_price === null ? null : (int) $this->min_price;
        $payload['max_price'] = $this->max_price === null ? null : (int) $this->max_price;
        $payload['primary_image_thumb_url'] = $this->mediaUrl($primaryImageReference, 'thumb');

        return $payload;
    }
}
