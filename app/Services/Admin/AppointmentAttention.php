<?php

namespace App\Services\Admin;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\BranchBusinessHour;
use App\Models\User;
use App\Services\TechnicianAvailabilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Authoritative derived state: reading or acknowledging a notification never resolves it. */
class AppointmentAttention
{
    public function attach(Collection $rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }
        $technicians = User::whereIn('id', $rows->pluck('technician_id')->filter())->with(['technicianWorkingHours', 'technicianScheduleExceptions'])->get()->keyBy('id');
        $incidents = DB::table('appointment_equipment_incidents')->whereIn('appointment_id', $rows->pluck('id'))->whereNull('resolved_at')->pluck('appointment_id')->flip();
        $hours = BranchBusinessHour::whereIn('branch_id', $rows->pluck('branch_id'))->get()->keyBy(fn ($h) => $h->branch_id.':'.$h->weekday);
        $occupancy = Appointment::whereIn('technician_id', $technicians->keys())->whereIn('status', ['pending', 'confirmed', 'in_progress'])
            ->where('starts_at', '<', $rows->max('ends_at'))->where('ends_at', '>', $rows->min('starts_at'))->get();
        $availability = app(TechnicianAvailabilityService::class);
        foreach ($rows as $row) {
            $active = in_array($row->status->value, ['pending', 'confirmed', 'in_progress'], true);
            $tech = $technicians->get($row->technician_id);
            $start = $row->starts_at->copy()->setTimezone(config('app.timezone'));
            $end = $row->ends_at->copy()->setTimezone(config('app.timezone'));
            $hour = $hours->get($row->branch_id.':'.$start->dayOfWeek);
            $withinBranch = ! ($hour?->is_closed ?? false) && $start->toDateString() === $end->toDateString()
                && max('09:00:00', $hour?->opens_at ?? '09:00:00') <= $start->format('H:i:s')
                && $end->format('H:i:s') <= min('20:00:00', $hour?->closes_at ?? '20:00:00');
            $overlap = $row->technician_id !== null && $occupancy->contains(fn ($other) => $other->id !== $row->id
                && $other->technician_id === $row->technician_id && $other->starts_at->lessThan($row->ends_at) && $other->ends_at->greaterThan($row->starts_at));
            $needs = $active && ($tech === null || $tech->role !== UserRole::Technician || $tech->employment_status?->value !== 'working'
                || $tech->branch_id !== $row->branch_id || ! $withinBranch || $overlap || ! $availability->withinSchedule($tech, $row->starts_at, $row->ends_at, checkBranch: false));
            $reasons = [];
            if ($row->status->value === 'pending') {
                $reasons[] = 'pending_confirmation';
            }
            $overdue = $active && $row->ends_at->isPast();
            if ($overdue) {
                $reasons[] = 'overdue';
            }
            if ($needs) {
                $reasons[] = $row->technician_id === null ? 'needs_assignment' : 'invalid_assignment';
            }
            if ($incidents->has($row->id)) {
                $reasons[] = 'unresolved_incident';
            }
            $row->setAttribute('needs_technician_assignment', $needs);
            $row->setAttribute('requires_attention', $reasons !== []);
            $row->setAttribute('attention_reasons', $reasons);
            $row->setAttribute('attention_priority', $incidents->has($row->id) ? 0 : ($needs && $row->technician_id !== null ? 1 : ($overdue ? 2 : ($needs ? 3 : 4))));
        }
    }

    /** Rank the full authorized result before pagination, not only the current page. */
    public function priorityIds(Builder $query): array
    {
        $ranked = [];
        (clone $query)->reorder()->chunkById(200, function ($rows) use (&$ranked): void {
            $this->attach($rows);
            foreach ($rows as $row) {
                $ranked[] = ['id' => $row->id, 'priority' => $row->attention_priority, 'time' => $row->starts_at->getTimestamp()];
            }
        });
        usort($ranked, fn ($a, $b) => [$a['priority'], $a['time'], $a['id']] <=> [$b['priority'], $b['time'], $b['id']]);

        return array_column($ranked, 'id');
    }

    /** Filter the complete authorized query, in bounded chunks, never just one pagination page. */
    public function matchingIds(Builder $query, string $filter): array
    {
        $ids = [];
        (clone $query)->reorder()->chunkById(200, function ($rows) use ($filter, &$ids): void {
            $this->attach($rows);
            foreach ($rows as $row) {
                if (($filter === 'required' && $row->requires_attention)
                    || ($filter === 'pending' && $row->status->value === 'pending')
                    || ($filter === 'unassigned' && $row->needs_technician_assignment)
                    || ($filter === 'assigned' && ! $row->needs_technician_assignment && $row->technician_id !== null)) {
                    $ids[] = $row->id;
                }
            }
        });

        return $ids;
    }
}
