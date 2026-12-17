<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

#[Fillable(['name', 'brand_id', 'preset', 'badge', 'placement', 'priority', 'starts_at', 'ends_at', 'is_active'])]
class ProductCampaign extends Model
{
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'is_active' => 'boolean', 'priority' => 'integer'];
    }

    protected function startsAt(): Attribute
    {
        return Attribute::make(set: fn ($value) => $this->campaignTime($value));
    }

    protected function endsAt(): Attribute
    {
        return Attribute::make(set: fn ($value) => $this->campaignTime($value));
    }

    private function campaignTime($value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->setTimezone(config('app.timezone'))->format($this->getDateFormat());
    }
}
