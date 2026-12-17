<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['technician_id', 'weekday', 'starts_at', 'ends_at'])]
class TechnicianWorkingHour extends Model
{
    protected function casts(): array
    {
        return ['weekday' => 'integer'];
    }
}
