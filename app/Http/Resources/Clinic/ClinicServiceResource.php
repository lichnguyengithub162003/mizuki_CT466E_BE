<?php

namespace App\Http\Resources\Clinic;

use App\Http\Resources\Concerns\SerializesMedia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClinicServiceResource extends JsonResource
{
    use SerializesMedia;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'category' => $this->category,
            'short_description' => $this->short_description,
            'description' => $this->description,
            'image_url' => is_string($this->image_url) && (str_starts_with($this->image_url, 'public/') || str_starts_with($this->image_url, 'cloudinary:'))
                ? $this->mediaUrl($this->image_url) : $this->image_url,
            'image_provenance' => $this->image_provenance === null ? null : ['kind' => $this->image_provenance['kind'] ?? null, 'note' => $this->image_provenance['note'] ?? null],
            'duration_minutes' => $this->duration_minutes,
            'price' => $this->price,
            'is_available' => (bool) $this->getAttribute('booking_is_available'),
            'capacity' => max(1, (int) $this->getAttribute('booking_capacity')),
        ];
    }
}
