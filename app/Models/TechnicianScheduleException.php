<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['date', 'mode', 'intervals', 'reason'])]
class TechnicianScheduleException extends Model
{
    protected function casts(): array
    {
        return ['intervals' => 'array'];
    }
}
