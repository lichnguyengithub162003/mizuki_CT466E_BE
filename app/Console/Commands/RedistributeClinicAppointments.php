<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentEvent;
use App\Models\User;
use App\Repositories\AppointmentRepository;
use App\Services\Admin\ClinicDevelopmentIdentity;
use App\Services\ClinicBookingCapacityService;
use App\Services\ClinicService;
use App\Services\TechnicianAvailabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/** Internal, guarded development rescheduling; no public mutation endpoint is introduced. */
class RedistributeClinicAppointments extends Command
{
    protected $signature = 'clinic:redistribute-appointments {--apply} {--report=}';

    protected $description = 'Balance only untouched generated future appointments through full booking checks; dry-run by default.';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Local/testing only.');

            return self::FAILURE;
        }
        if (app()->environment('local')) {
            $db = DB::connection();
            if ($db->getDriverName() !== 'mysql' || ! in_array($db->getConfig('host'), ['localhost', '127.0.0.1', '::1'], true)
                || $db->selectOne('SELECT DATABASE() AS db')->db !== 'mizuki_db') {
                $this->error('Unexpected database.');

                return self::FAILURE;
            }
        }
        $apply = (bool) $this->option('apply');
        $rows = Appointment::where('customer_note', 'like', 'clinic-multibranch-v1:%')->whereIn('status', ['pending', 'confirmed'])
            ->where('starts_at', '>', now())->with(['user', 'equipmentRequirements', 'service'])->orderBy('id')->get();
        $report = ['apply' => $apply, 'eligible' => 0, 'moved' => 0, 'skipped' => [], 'moves' => []];
        $actor = User::where('role', UserRole::SuperAdmin)->orderBy('id')->firstOrFail();
        if ($apply) {
            $path = storage_path('app/private/clinic-backups/schedule-'.now()->format('Ymd-His-u').'.json');
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }
            file_put_contents($path, json_encode($rows->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $report['backup'] = $path;
        }
        $work = function () use ($rows, $actor, $apply, &$report): void {
            foreach ($rows as $row) {
                if (! preg_match('/^clinic-multibranch-v1:[0-9]+:[0-9]+$/D', $row->customer_note ?? '')
                    || ! ClinicDevelopmentIdentity::generatedEmail($row->user?->email)
                    || $row->payments()->exists() || $row->review()->exists()
                    || DB::table('appointment_equipment_incidents')->where('appointment_id', $row->id)->exists()
                    || AppointmentEvent::where('appointment_id', $row->id)->whereNotIn('action', ['created', 'technician_assigned', 'confirmed'])->exists()
                    || $row->duration_minutes !== $row->service->duration_minutes) {
                    $report['skipped'][] = ['id' => $row->id, 'reason' => 'history_or_ownership_guard'];

                    continue;
                }
                $report['eligible']++;
                $number = (int) substr($row->customer_note, strrpos($row->customer_note, ':') + 1);
                $preferred = [9, 11, 14, 17][($number - 1) % 4];
                $available = app(ClinicService::class)->getAvailableSlots($row->branch_id, $row->service_id, $row->starts_at->toDateString());
                $candidates = collect($available['slots'])->where('available', true)->sortBy(fn ($slot) => abs((int) substr($slot['start_at'], 11, 2) * 60 + (int) substr($slot['start_at'], 14, 2) - $preferred * 60));
                $slot = $candidates->first();
                if ($slot === null) {
                    $report['skipped'][] = ['id' => $row->id, 'reason' => 'no_feasible_slot'];

                    continue;
                }
                $start = CarbonImmutable::parse($slot['start_at']);
                $end = CarbonImmutable::parse($slot['end_at']);
                if ($start->equalTo($row->starts_at)) {
                    continue;
                }
                $report['moves'][] = ['id' => $row->id, 'before' => $row->starts_at->toIso8601String(), 'after' => $start->toIso8601String()];
                if ($apply) {
                    $repository = app(AppointmentRepository::class);
                    $repository->lockCustomer($row->user_id);
                    $repository->lockAppointmentClinic($row);
                    $branchService = $repository->lockBookableBranchService($row->branch_id, $row->service_id);
                    if ($branchService === null) {
                        throw new \RuntimeException('Service no longer offered.');
                    }
                    $capacity = app(ClinicBookingCapacityService::class);
                    $context = $capacity->context($row->branch_id, $row->service_id, $start, $end, true, false);
                    $before = $row->equipmentRequirements->map(fn ($r) => [$r->equipment_type_id, $r->quantity])->sort()->values()->all();
                    $current = $context['requirements']->map(fn ($r) => [$r->equipment_type_id, $r->quantity])->sort()->values()->all();
                    if ($before !== $current) {
                        throw new \RuntimeException('Requirements changed; snapshot must be preserved.');
                    }
                    $technician = app(TechnicianAvailabilityService::class)->select($row->branch_id, $start, $end, $row->id);
                    $context['appointments'] = $capacity->occupancy($row->branch_id, $start, $end, true)->reject(fn ($a) => $a->id === $row->id);
                    $capacity->assertAvailable($context, max(1, $branchService->capacity), $start, $end);
                    if (Appointment::where('id', '!=', $row->id)->where('user_id', $row->user_id)->whereIn('status', ['pending', 'confirmed', 'in_progress'])
                        ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists()) {
                        throw new \RuntimeException('Customer overlap.');
                    }
                    $locked = Appointment::lockForUpdate()->findOrFail($row->id);
                    if ($locked->getRawOriginal('updated_at') !== $row->getRawOriginal('updated_at')
                        || ! in_array($locked->status->value, ['pending', 'confirmed'], true)
                        || AppointmentEvent::where('appointment_id', $row->id)->whereNotIn('action', ['created', 'technician_assigned', 'confirmed'])->exists()) {
                        throw new \RuntimeException('Concurrent interaction detected; no reschedule.');
                    }
                    $locked->fill(['starts_at' => $start, 'ends_at' => $end, 'technician_id' => $technician->id])->save();
                    AppointmentEvent::create(['appointment_id' => $row->id, 'actor_id' => $actor->id, 'action' => 'rescheduled',
                        'metadata' => ['layout_version' => 'balanced-v1', 'from_starts_at' => $row->starts_at->toIso8601String(),
                            'starts_at' => $start->toIso8601String(), 'from_technician_id' => $row->technician_id, 'technician_id' => $technician->id], 'occurred_at' => now()]);
                }
                $report['moved']++;
            }
        };
        if ($apply) {
            $mail = Mail::getFacadeRoot();
            $notifications = Notification::getFacadeRoot();
            $queue = Queue::getFacadeRoot();
            Mail::fake();
            Notification::fake();
            Queue::fake();
            try {
                DB::transaction($work);
            } finally {
                Mail::swap($mail);
                Notification::swap($notifications);
                Queue::swap($queue);
            }
        } elseif (DB::connection()->getDriverName() === 'mysql') {
            // Enforce dry-run at the database boundary as well as every application write guard.
            DB::statement('SET TRANSACTION READ ONLY');
            DB::transaction($work);
        } else {
            $work();
        }
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($this->option('report')) {
            file_put_contents($this->option('report'), $json);
        }
        $this->line($json);

        return self::SUCCESS;
    }
}
