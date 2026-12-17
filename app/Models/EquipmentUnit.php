<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name', 'manufacturer', 'model', 'serial_number', 'acquired_on', 'commissioned_on',
    'warranty_until', 'next_maintenance_on', 'expected_life_months', 'notes',
])]
class EquipmentUnit extends Model
{
    public const STATUSES = ['active', 'faulty', 'maintenance', 'inactive', 'retired'];

    public function equipmentType(): BelongsTo
    {
        return $this->belongsTo(EquipmentType::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(EquipmentUnitEvent::class);
    }
}
