<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\Concerns\SerializesMedia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ServiceResource extends JsonResource
{
    use SerializesMedia;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'category' => $this->category,
            'short_description' => $this->short_description,
            'description' => $this->description,
            'image_url' => $this->mediaUrl($this->image_url),
            'image_provenance' => $this->image_provenance,
            'equipment_review' => $this->equipment_review,
            'price' => $this->price,
            'duration_minutes' => $this->duration_minutes,
            'is_active' => $this->is_active,
            'sort_order' => $this->sort_order,
            'deleted_at' => $this->deleted_at?->toISOString(),
            'admin_managed_at' => $this->admin_managed_at?->toISOString(),
            'equipment_requirements' => $this->equipmentRequirements->map(fn ($requirement) => [
                'equipment_type_id' => $requirement->equipment_type_id,
                'quantity' => $requirement->quantity,
                'equipment_type' => new EquipmentTypeResource($requirement->equipmentType),
            ])->values()->all(),
            'branches' => $this->branches->map(fn ($branch) => [
                'id' => $branch->id, 'name' => $branch->name, 'code' => $branch->code,
                'is_available' => (bool) $branch->pivot->is_available,
                'capacity' => (int) $branch->pivot->capacity,
                ...($this->branch_readiness === null ? [] : ['readiness' => $this->branch_readiness->get($branch->id)]),
                ...($this->equipment_ready_by_branch === null ? [] : [
                    'equipment_ready_now' => $this->equipment_ready_by_branch->get($branch->id),
                ]),
            ])->values()->all(),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
