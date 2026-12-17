<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\Concerns\SerializesMedia;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EquipmentTypeResource extends JsonResource
{
    use SerializesMedia;

    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'code' => $this->code, 'name' => $this->name,
            'english_name' => $this->english_name, 'technology_family' => $this->technology_family,
            'image_provenance' => $this->image_provenance,
            'image_url' => $this->mediaUrl($this->image_url),
            'overview' => $this->overview, 'operating_principle' => $this->operating_principle,
            'technical_characteristics' => $this->technical_characteristics,
            'operating_guidance' => $this->operating_guidance, 'safety_precautions' => $this->safety_precautions,
            'maintenance_guidance' => $this->maintenance_guidance,
            'recommended_operator_count' => $this->recommended_operator_count, 'reference_sources' => $this->reference_sources,
            'services' => $this->whenLoaded('serviceRequirements', fn () => $this->serviceRequirements->map(fn ($row) => [
                'id' => $row->service_id, 'name' => $row->service?->name, 'quantity' => $row->quantity,
                'image_provenance' => $this->image_provenance,
                'image_url' => $this->mediaUrl($row->service?->image_url), 'is_active' => $row->service?->is_active,
            ])->all()),
            'branch_distribution' => $this->whenHas('branch_distribution'),
            'units_count' => $this->whenCounted('units'),
            'operational_units_count' => $this->whenHas('operational_units_count'),
            'service_requirements_count' => $this->whenCounted('serviceRequirements'),
            'deleted_at' => $this->deleted_at, 'is_active' => $this->is_active, 'created_at' => $this->created_at, 'updated_at' => $this->updated_at];
    }
}
