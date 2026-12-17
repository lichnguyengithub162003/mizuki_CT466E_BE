<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['appointment_id', 'equipment_type_id', 'quantity'])]
class AppointmentEquipmentRequirement extends Model
{
    public function equipmentType(): BelongsTo
    {
        return $this->belongsTo(EquipmentType::class);
    }

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }
}
