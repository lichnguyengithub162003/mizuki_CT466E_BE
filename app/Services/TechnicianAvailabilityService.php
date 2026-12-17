<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\BranchBusinessHour;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TechnicianAvailabilityService
{
    public function eligibleQuery(int $branchId): Builder
    {
        return User::query()->where('role', 'technician')->where('employment_status', 'working')->where('branch_id', $branchId)->orderBy('id');
    }

    public function overlapping(CarbonInterface $start, CarbonInterface $end, int $except = 0): Builder
    {
        return Appointment::query()->whereIn('status', ['pending', 'confirmed', 'in_progress'])
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->where('id', '!=', $except);
    }

    public function withinBranch(int $branchId, CarbonInterface $start, CarbonInterface $end, bool $lock = false): bool
    {
        if ($start->toDateString() !== $end->toDateString() || ! $start->lessThan($end)) {
            return false;
        }
        $hours = BranchBusinessHour::query()->where('branch_id', $branchId)->where('weekday', $start->dayOfWeek);
        $hour = ($lock ? $hours->lockForUpdate() : $hours)->first();
        if ($hour?->is_closed) {
            return false;
        }
        $open = '09:00:00';
        $close = '20:00:00';
        if ($hour !== null && $hour->opens_at !== null && $hour->closes_at !== null && $hour->opens_at < $hour->closes_at) {
            $open = max($open, $hour->opens_at);
            $close = min($close, $hour->closes_at);
        }

        return $open <= $start->format('H:i:s') && $end->format('H:i:s') <= $close;
    }

    public function withinSchedule(User $technician, CarbonInterface $start, CarbonInterface $end, ?array $intervals = null, bool $checkBranch = true, bool $lockBranchHours = false, ?array $exceptions = null): bool
    {
        $start = CarbonImmutable::instance($start)->setTimezone(config('app.timezone'));
        $end = CarbonImmutable::instance($end)->setTimezone(config('app.timezone'));
        if ($checkBranch && ! $this->withinBranch($technician->branch_id, $start, $end, $lockBranchHours)) {
            return false;
        }
        $date = $start->toDateString();
        $exception = $exceptions === null
            ? ($technician->relationLoaded('technicianScheduleExceptions')
                ? $technician->technicianScheduleExceptions->firstWhere('date', $date)?->toArray()
                : $technician->technicianScheduleExceptions()->where('date', $date)->first()?->toArray())
            : collect($exceptions)->firstWhere('date', $date);
        if ($exception !== null) {
            $windows = $exception['intervals'];
            if ($exception['mode'] === 'override') {
                $intervals = array_map(fn ($window) => ['weekday' => $start->dayOfWeek, ...$window], $windows);
            } elseif ($windows === [] || collect($windows)->contains(
                fn ($window) => $end->format('H:i:s') > $window['starts_at'].':00'
                    && $start->format('H:i:s') < $window['ends_at'].':00',
            )) {
                return false;
            }
        }
        if ($intervals === null && $technician->technician_schedule_configured_at === null) {
            return true; // Unconfigured only: inherit the existing Clinic booking window.
        }
        $intervals ??= $technician->technicianWorkingHours->toArray();
        $coveredUntil = $start->format('H:i:s');
        foreach ($intervals as $interval) {
            if ((int) $interval['weekday'] !== $start->dayOfWeek) {
                continue;
            }
            $from = strlen($interval['starts_at']) === 5 ? $interval['starts_at'].':00' : $interval['starts_at'];
            $to = strlen($interval['ends_at']) === 5 ? $interval['ends_at'].':00' : $interval['ends_at'];
            if ($from > $coveredUntil) {
                continue;
            }
            $coveredUntil = max($coveredUntil, $to);
            if ($coveredUntil >= $end->format('H:i:s')) {
                return true;
            }
        }

        return false;
    }

    /** Caller owns transaction. Technician row is the shared allocation/schedule mutex. */
    public function select(int $branchId, CarbonInterface $start, CarbonInterface $end, int $except = 0, ?int $requested = null): User
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Technician allocation requires a database transaction.');
        }
        // Acquire the ordered pool before reading Appointment locks; schedule edits use User -> Appointment.
        $pool = $this->eligibleQuery($branchId)->when($requested !== null, fn ($q) => $q->whereKey($requested))->lockForUpdate()->get();
        foreach ($pool as $technician) {
            $id = $technician->id;
            // Locking reads observe the latest committed rows even after waiting under InnoDB RR.
            $technician->setRelation('technicianWorkingHours', $technician->technicianWorkingHours()->lockForUpdate()->get());
            $technician->setRelation('technicianScheduleExceptions', $technician->technicianScheduleExceptions()
                ->where('date', CarbonImmutable::instance($start)->setTimezone(config('app.timezone'))->toDateString())
                ->lockForUpdate()->get());
            if (! $this->withinSchedule($technician, $start, $end, null, true, true)) {
                continue;
            }
            $overlap = $this->overlapping($start, $end, $except)->where('technician_id', $id)->lockForUpdate()->get(['id'])->isNotEmpty();
            if ($requested !== null && $overlap) {
                throw ValidationException::withMessages(['technician_id' => ['Kỹ thuật viên đã có lịch hẹn trùng với khung giờ này!']]);
            }
            if (! $overlap) {
                return $technician;
            }
        }
        throw ValidationException::withMessages([
            $requested === null ? 'start_time' : 'technician_id' => ['Không có kỹ thuật viên hợp lệ còn trống trong toàn bộ thời gian lịch hẹn.'],
        ]);
    }

    /** Read-only daily context avoids one technician/appointment query per displayed slot. */
    public function dailyContext(int $branchId, CarbonInterface $start, CarbonInterface $end): array
    {
        $technicians = $this->eligibleQuery($branchId)->with([
            'technicianWorkingHours',
            'technicianScheduleExceptions' => fn ($query) => $query->whereBetween('date', [
                CarbonImmutable::instance($start)->setTimezone(config('app.timezone'))->toDateString(),
                CarbonImmutable::instance($end)->setTimezone(config('app.timezone'))->toDateString(),
            ]),
        ])->get();

        return [$technicians, $this->overlapping($start, $end)->whereIn('technician_id', $technicians->modelKeys())->get()];
    }

    public function availableCount(array $context, CarbonInterface $start, CarbonInterface $end): int
    {
        [$technicians, $appointments] = $context;

        return $technicians->filter(fn ($technician) => $this->withinSchedule($technician, $start, $end, null, false)
            && ! $appointments->contains(fn ($appointment) => $appointment->technician_id === $technician->id
                && $appointment->starts_at->lessThan($end) && $appointment->ends_at->greaterThan($start)))->count();
    }
}
