<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'actor_id', 'kind', 'previous_status', 'new_status', 'reason', 'starts_at',
    'ends_at', 'completed_at', 'expected_restoration_at', 'resolution_notes',
])]
class EquipmentUnitEvent extends Model
{
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'completed_at' => 'datetime',
            'expected_restoration_at' => 'datetime',
        ];
    }
}
