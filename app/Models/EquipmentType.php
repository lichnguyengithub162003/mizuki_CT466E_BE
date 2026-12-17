<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'image_provenance', 'code', 'name', 'is_active', 'english_name', 'technology_family', 'image_url', 'overview',
    'operating_principle', 'technical_characteristics', 'operating_guidance', 'safety_precautions',
    'recommended_operator_count', 'maintenance_guidance', 'reference_sources',
])]
class EquipmentType extends Model
{
    use SoftDeletes;

    public function units(): HasMany
    {
        return $this->hasMany(EquipmentUnit::class);
    }

    public function serviceRequirements(): HasMany
    {
        return $this->hasMany(ServiceEquipmentRequirement::class);
    }

    protected function casts(): array
    {
        return ['image_provenance' => 'array', 'is_active' => 'boolean', 'reference_sources' => 'array', 'recommended_operator_count' => 'integer'];
    }
}
