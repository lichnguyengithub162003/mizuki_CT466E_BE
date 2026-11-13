<?php

namespace App\Http\Resources\Admin;

use App\Enums\UserRole;
use App\Http\Resources\Concerns\SerializesMedia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BrandResource extends JsonResource
{
    use SerializesMedia;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $logoUrl = $this->brandLogoUrl($this->logo_url, $this->slug, $this->name);
        $bannerUrl = $this->mediaUrl($this->banner_image);

        return [
            'id' => $this->id, 'name' => $this->name, 'slug' => $this->slug,
            'logo_url' => $logoUrl, 'image_url' => $logoUrl,
            'banner_image' => $bannerUrl, 'description' => $this->description,
            'logo_rendition_url' => $this->brandLogoUrl($this->logo_url, $this->slug, $this->name, 'brand_logo'),
            'banner_rendition_url' => $this->mediaUrl($this->banner_image, 'brand_banner'),
            'mobile_banner_image' => $this->mediaUrl($this->mobile_banner_image),
            'supporting_image' => $this->mediaUrl($this->supporting_image),
            'follower_count' => (int) $this->follower_count, 'is_active' => (bool) $this->is_active,
            'product_count' => (int) ($this->products_count ?? 0),
            'status' => $this->status,
            'origin_country' => $this->origin_country,
            'official_website' => $this->official_website,
            'established_year' => $this->established_year,
            'joined_at' => $this->joined_at,
            'seo_title' => $this->seo_title,
            'seo_description' => $this->seo_description,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'deleted_at' => $this->when($this->trashed(), fn () => $this->deleted_at),
            'deletion_mode' => $this->when($this->trashed(), fn () => $this->deletion_mode),
            'deleted_product_count' => $this->when($this->trashed(), fn () => $this->deleted_product_count),
            ...($request->user()?->role === UserRole::SuperAdmin ? [
                'partner_name' => $this->partner_name,
                'partner_relationship' => $this->partner_relationship,
                'partnership_started_at' => $this->partnership_started_at,
            ] : []),
        ];
    }
}
