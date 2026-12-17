<?php

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppointmentEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'action' => $this->action, 'metadata' => $this->metadata ?? [],
            'actor' => $this->actor === null ? null : ['id' => $this->actor->id, 'name' => $this->actor->name],
            'occurred_at' => $this->occurred_at->setTimezone(config('app.timezone'))->toIso8601String()];
    }
}
