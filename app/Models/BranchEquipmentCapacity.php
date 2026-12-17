<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['branch_id', 'equipment_type_id', 'quantity', 'managed_at'])]
class BranchEquipmentCapacity extends Model
{
    protected function casts(): array
    {
        return ['quantity' => 'integer', 'managed_at' => 'datetime'];
    }

    public function equipmentType(): BelongsTo
    {
        return $this->belongsTo(EquipmentType::class);
    }
}
