<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\BranchEquipmentCapacity;
use App\Models\EquipmentType;
use App\Models\EquipmentUnit;
use App\Models\ServiceEquipmentRequirement;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClinicBookingCapacityService
{
    /** Current reads under the branch mutex for POST; read-only snapshot for GET. */
    public function occupancy(int $branchId, CarbonInterface $start, ?CarbonInterface $end = null, bool $lock = false)
    {
        if ($lock && DB::transactionLevel() < 1) {
            throw new \LogicException('Locked occupancy reads require the Clinic mutation transaction.');
        }
        $query = Appointment::query()->where('branch_id', $branchId)
            ->whereIn('status', ['pending', 'confirmed', 'in_progress'])->where('ends_at', '>', $start);
        if ($end !== null) {
            $query->where('starts_at', '<', $end);
        }
        $query->with(['equipmentRequirements' => function ($rows) use ($lock): void {
            if ($lock) {
                $rows->lockForUpdate();
            }
        }]);

        return ($lock ? $query->lockForUpdate() : $query)->get();
    }

    public function context(int $branchId, int $serviceId, CarbonInterface $start, CarbonInterface $end, bool $lock = false, bool $loadAppointments = true): array
    {
        if ($lock && DB::transactionLevel() < 1) {
            throw new \LogicException('Locked resource reads require the Clinic mutation transaction.');
        }
        $requirements = ServiceEquipmentRequirement::query()->where('service_id', $serviceId)->orderBy('equipment_type_id');
        $requirements = ($lock ? $requirements->lockForUpdate() : $requirements)->get();
        $ids = $requirements->pluck('equipment_type_id')->all();
        $types = EquipmentType::query()->whereIn('id', $ids)->orderBy('id');
        $types = ($lock ? $types->lockForUpdate() : $types)->get()->keyBy('id');
        $capacities = BranchEquipmentCapacity::query()->where('branch_id', $branchId)->whereIn('equipment_type_id', $ids)->orderBy('equipment_type_id');

        $units = EquipmentUnit::query()->where('branch_id', $branchId)->whereIn('equipment_type_id', $ids)
            ->orderBy('id')->with(['events' => fn ($rows) => $rows->where('kind', 'maintenance')
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->where(fn ($events) => $events->whereNull('completed_at')->orWhere('completed_at', '>', $start))]);
        // Mutations and booking share the Branch lock; locking reads also avoid stale MySQL snapshots.
        if ($lock) {
            $units->lockForUpdate();
            $units->with(['events' => fn ($rows) => $rows->where('kind', 'maintenance')
                ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->lockForUpdate()]);
        }

        return ['units' => $units->get()->groupBy('equipment_type_id'), 'service_id' => $serviceId, 'requirements' => $requirements, 'types' => $types,
            'capacities' => ($lock ? $capacities->lockForUpdate() : $capacities)->get()->keyBy('equipment_type_id'),
            'appointments' => $loadAppointments ? $this->occupancy($branchId, $start, $end, $lock) : collect()];
    }

    /** Operational readiness ignores reservations; slot availability is evaluated separately. */
    public function branchEquipmentReady(int $branchId, int $serviceId): bool
    {
        $now = now();
        $context = $this->context($branchId, $serviceId, $now, $now->copy()->addSecond(), loadAppointments: false);
        foreach ($context['requirements'] as $requirement) {
            $id = $requirement->equipment_type_id;
            if (! ($context['types']->get($id)?->is_active ?? false)) {
                return false;
            }
            $units = $context['units']->get($id);
            $available = $units === null ? ($context['capacities']->get($id)?->managed_at !== null ? 0 : ($context['capacities']->get($id)?->quantity ?? 0))
                : $this->remainingUnitPool($units, [], $id, $now, $now->copy()->addSecond());
            if ($available < $requirement->quantity) {
                return false;
            }
        }

        return true;
    }

    /** Peak occupancy, clipping intervals and grouping all deltas at the same instant. */
    public function peak(iterable $appointments, CarbonInterface $start, ?CarbonInterface $end = null, ?int $equipmentTypeId = null): int
    {
        $events = [];
        foreach ($appointments as $appointment) {
            $from = max($start->getTimestamp(), $appointment->starts_at->getTimestamp());
            $to = $end === null ? $appointment->ends_at->getTimestamp() : min($end->getTimestamp(), $appointment->ends_at->getTimestamp());
            if ($from >= $to) {
                continue;
            }
            $quantity = $equipmentTypeId === null ? 1 : (int) ($appointment->equipmentRequirements->firstWhere('equipment_type_id', $equipmentTypeId)?->quantity ?? 0);
            $events[$from] = ($events[$from] ?? 0) + $quantity;
            $events[$to] = ($events[$to] ?? 0) - $quantity;
        }
        ksort($events, SORT_NUMERIC);
        $used = $peak = 0;
        foreach ($events as $delta) {
            $used += $delta;
            $peak = max($peak, $used);
        }

        return $peak;
    }

    /** Number of complete additional resource sets for the entire requested interval. */
    public function remaining(array $context, int $serviceCapacity, CarbonInterface $start, CarbonInterface $end): int
    {
        $appointments = $context['appointments']->filter(fn ($appointment) => $appointment->starts_at->lessThan($end) && $appointment->ends_at->greaterThan($start));
        $remaining = max(0, $serviceCapacity - $this->peak($appointments->where('service_id', $context['service_id']), $start, $end));
        if ($context['requirements']->isEmpty()) {
            return $remaining;
        }
        // Legacy is unknown, not a known zero requirement. Never infer history from current Service.
        if ($appointments->contains(fn ($appointment) => $appointment->equipment_snapshot_captured_at === null)) {
            return 0;
        }
        foreach ($context['requirements'] as $requirement) {
            if ($requirement->quantity < 1) {
                return 0;
            }
            if (! ($context['types']->get($requirement->equipment_type_id)?->is_active ?? false)) {
                return 0;
            }
            $capacityRow = $context['capacities']->get($requirement->equipment_type_id);
            $capacity = $capacityRow?->managed_at !== null ? 0 : ($capacityRow?->quantity ?? 0);
            $units = $context['units']->get($requirement->equipment_type_id);
            $free = $units === null
                ? max(0, $capacity - $this->peak($appointments, $start, $end, $requirement->equipment_type_id))
                : $this->remainingUnitPool($units, $appointments, $requirement->equipment_type_id, $start, $end);
            $remaining = min($remaining, intdiv($free, $requirement->quantity));
        }

        return $remaining;
    }

    public function remainingUnitPool(iterable $units, iterable $appointments, int $typeId, CarbonInterface $start, CarbonInterface $end): int
    {
        $windows = [];
        $boundaries = [$start->getTimestamp(), $end->getTimestamp()];
        foreach ($units as $unit) {
            if ($unit->status !== 'active') {
                continue;
            }
            $windows[$unit->id] = [];
            foreach ($unit->events as $event) {
                $from = max($start->getTimestamp(), $event->starts_at->getTimestamp());
                $to = min($end->getTimestamp(), $event->ends_at->getTimestamp(),
                    $event->completed_at?->getTimestamp() ?? PHP_INT_MAX);
                if ($from < $to) {
                    $windows[$unit->id][] = [$from, $to];
                    $boundaries[] = $from;
                    $boundaries[] = $to;
                }
            }
        }
        $boundaries = array_values(array_unique($boundaries));
        sort($boundaries, SORT_NUMERIC);
        $free = count($windows);
        for ($i = 0, $last = count($boundaries) - 1; $i < $last && $free > 0; $i++) {
            $from = $boundaries[$i];
            $to = $boundaries[$i + 1];
            $available = count($windows);
            foreach ($windows as $outages) {
                foreach ($outages as [$blockedFrom, $blockedTo]) {
                    if ($blockedFrom < $to && $blockedTo > $from) {
                        $available--;
                        break;
                    }
                }
            }
            $used = $this->peak($appointments, CarbonImmutable::createFromTimestamp($from),
                CarbonImmutable::createFromTimestamp($to), $typeId);
            $free = max(0, min($free, $available - $used));
        }

        return $free;
    }

    public function assertAvailable(array $context, int $serviceCapacity, CarbonInterface $start, CarbonInterface $end): void
    {
        if ($this->remaining($context, $serviceCapacity, $start, $end) < 1) {
            throw ValidationException::withMessages(['start_time' => ['Khung giờ không còn đủ tài nguyên hoặc có lịch cũ chưa xác minh thiết bị. Vui lòng chọn khung giờ khác.']]);
        }
    }

    public function capture(Appointment $appointment, array $context): void
    {
        if (DB::transactionLevel() < 1 || $appointment->equipment_snapshot_captured_at !== null) {
            throw new \LogicException('Equipment snapshot requires a new appointment in its booking transaction.');
        }
        $appointment->equipmentRequirements()->createMany($context['requirements']->map(fn ($row) => [
            'equipment_type_id' => $row->equipment_type_id, 'quantity' => $row->quantity,
        ])->all());
        $appointment->forceFill(['equipment_snapshot_captured_at' => now()])->save();
        $appointment->load('equipmentRequirements.equipmentType');
    }
}
