<?php

namespace App\Services\Admin;

use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentType;
use App\Models\EquipmentUnit;
use App\Models\EquipmentUnitEvent;
use App\Models\User;
use App\Services\ClinicBookingCapacityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EquipmentIncidentService
{
    public const NOTIFICATION = 'clinic_equipment_incident';

    public function __construct(private readonly ClinicBookingCapacityService $capacity) {}

    /** Caller holds the Branch lock. Allocate in-progress, confirmed, then pending commitments. */
    public function evaluate(int $branchId, ?EquipmentUnit $replacement = null): array
    {
        $now = now();
        $appointments = $this->capacity->occupancy($branchId, $now, lock: true)
            ->sortBy(fn ($appointment) => [
                match ($appointment->status->value) {
                    'in_progress' => 0, 'confirmed' => 1, default => 2,
                },
                $appointment->starts_at->getTimestamp(),
                $appointment->id,
            ]);
        $pools = EquipmentUnit::query()->where('branch_id', $branchId)
            ->with(['events' => fn ($rows) => $rows->where('kind', 'maintenance')->where('ends_at', '>', $now)->lockForUpdate()])
            ->orderBy('id')->lockForUpdate()->get()->groupBy('equipment_type_id');

        if ($replacement !== null) {
            foreach ($pools as $pool) {
                foreach ($pool as $index => $unit) {
                    if ($unit->id === $replacement->id) {
                        $pool[$index] = $replacement;
                    }
                }
            }
        }
        $legacy = BranchEquipmentCapacity::query()->where('branch_id', $branchId)
            ->orderBy('equipment_type_id')->lockForUpdate()->get()->keyBy('equipment_type_id');
        $types = EquipmentType::query()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $accepted = collect();
        $impacted = [];
        $unknown = [];
        $shortages = [];
        foreach ($appointments as $appointment) {
            if ($appointment->equipment_snapshot_captured_at === null) {
                $unknown[] = $appointment->id;

                continue;
            }
            $start = $appointment->starts_at->greaterThan($now) ? $appointment->starts_at : $now;
            $checks = $appointment->equipmentRequirements->mapWithKeys(function ($requirement) use ($pools, $legacy, $types, $accepted, $appointment, $start): array {
                $units = $pools->get($requirement->equipment_type_id);

                if (! ($types->get($requirement->equipment_type_id)?->is_active ?? false)) {
                    return [$requirement->equipment_type_id => false];
                }
                $free = $units === null
                    ? max(0, ($legacy->get($requirement->equipment_type_id)?->managed_at !== null ? 0 : ($legacy->get($requirement->equipment_type_id)?->quantity ?? 0))
                        - $this->capacity->peak($accepted, $start, $appointment->ends_at, $requirement->equipment_type_id))
                    : $this->capacity->remainingUnitPool($units, $accepted, $requirement->equipment_type_id, $start, $appointment->ends_at);

                return [$requirement->equipment_type_id => $free >= $requirement->quantity];
            });
            $shortages[$appointment->id] = $checks->filter(fn ($fits) => ! $fits)->keys()->all();
            if ($shortages[$appointment->id] === []) {
                $accepted->push($appointment);
            } else {
                $impacted[$appointment->id] = $appointment;
            }
        }

        return ['accepted' => $accepted, 'impacted' => $impacted, 'unknown' => $unknown, 'shortages' => $shortages];
    }

    public function reconcile(EquipmentUnit $changedUnit, EquipmentUnitEvent $event): void
    {
        $now = now();
        $evaluation = $this->evaluate($changedUnit->branch_id);
        $impacted = array_filter($evaluation['impacted'], fn ($appointment) => in_array($changedUnit->equipment_type_id, $evaluation['shortages'][$appointment->id], true));
        $existing = DB::table('appointment_equipment_incidents')->where('kind', 'equipment')->whereNull('resolved_at')
            ->whereIn('appointment_id', fn ($query) => $query->select('id')->from('appointments')->where('branch_id', $changedUnit->branch_id))
            ->lockForUpdate()->get()->keyBy('appointment_id');
        // Recovery changes capacity; an authorized manager still confirms the commitment is resolved.
        // Reading the customer notification must never close the operational incident.
        foreach ($impacted as $appointment) {
            if ($existing->has($appointment->id)) {
                continue;
            }
            $notificationId = $appointment->user_id === null ? null : (string) Str::uuid();
            $incidentId = DB::table('appointment_equipment_incidents')->insertGetId([
                'appointment_id' => $appointment->id, 'equipment_unit_event_id' => $event->id,
                'notification_id' => $notificationId, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($notificationId !== null) {
                DB::table('notifications')->insert([
                    'id' => $notificationId, 'type' => self::NOTIFICATION,
                    'notifiable_type' => (new User)->getMorphClass(),
                    'notifiable_id' => $appointment->user_id,
                    'data' => json_encode([
                        'incident_id' => $incidentId, 'appointment_id' => $appointment->id,
                        'appointment_number' => $appointment->appointment_number,
                        'service' => $appointment->service_name, 'branch' => $changedUnit->branch?->name,
                        'starts_at' => $appointment->starts_at->toIso8601String(),
                        'status' => $appointment->status->value,
                        'message' => 'Lịch hẹn có thể bị ảnh hưởng vì thiết bị tạm thời không đủ. Vui lòng liên hệ chi nhánh để được hỗ trợ.',
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
}
