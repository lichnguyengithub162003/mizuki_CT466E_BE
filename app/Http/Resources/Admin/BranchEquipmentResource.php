<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BranchEquipmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['branch_id' => $this->branch_id, 'equipment_type_id' => $this->equipment_type_id,
            'quantity' => $this->quantity, 'managed' => $this->managed_at !== null, 'equipment_type' => new EquipmentTypeResource($this->equipmentType)];
    }
}
