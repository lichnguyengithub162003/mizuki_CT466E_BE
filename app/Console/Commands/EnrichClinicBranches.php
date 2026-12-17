<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Http\Controllers\Api\V1\Admin\EquipmentUnitController;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\EquipmentUnit;
use App\Models\Service;
use App\Models\User;
use App\Repositories\AdminPortalRepository;
use App\Services\Admin\AppointmentService as StaffAppointments;
use App\Services\Admin\ClinicDevelopmentIdentity;
use App\Services\ClinicService;
use App\Services\Customer\AppointmentService as CustomerAppointments;
use App\Services\TechnicianAvailabilityService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/** Additive demo fixtures; stable identities make reruns safe across calendar dates. */
class EnrichClinicBranches extends Command
{
    protected $signature = 'clinic:enrich-branches {--apply} {--report=}';

    protected $description = 'Dry-run by default. Add reviewed services and labelled demo resources to existing local Clinic branches.';

    private const PREFIX = 'clinic-multibranch-v1';

    // Existing branch codes, never invented locations or changes to branch_type.
    private const TARGETS = [
        'MZ-NK-01' => [90, 5, 30], 'MZ-CR-01' => [0, 0, 0],
        'MZ-BT-01' => [60, 3, 20], 'MZ-OM-01' => [35, 2, 15],
        'MZ-TN-01' => [30, 2, 15], 'MZ-VL-01' => [60, 3, 20],
    ];

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Restricted to local/testing.');

            return self::FAILURE;
        }
        if (app()->environment('local')) {
            $db = DB::connection();
            if ($db->getDriverName() !== 'mysql' || ! in_array($db->getConfig('host'), ['localhost', '127.0.0.1', '::1'], true)
                || $db->selectOne('SELECT DATABASE() AS db')->db !== 'mizuki_db') {
                $this->error('Unexpected database; no writes.');

                return self::FAILURE;
            }
        }
        $apply = (bool) $this->option('apply');
        $anchor = CarbonImmutable::now(config('app.timezone'));
        $report = ['apply' => $apply, 'timezone' => config('app.timezone'), 'runtime' => $anchor->toIso8601String(),
            'created' => ['offerings' => 0, 'units' => 0, 'technicians' => 0, 'customers' => 0, 'appointments' => 0], 'branches' => []];
        $branches = Branch::query()->whereIn('code', array_keys(self::TARGETS))->orderBy('id')->get();
        $services = Service::query()->where('is_active', true)->with('equipmentRequirements.equipmentType')->orderBy('sort_order')->orderBy('id')->get();
        $reviewed = $services->filter(fn ($row) => ($row->equipment_review['classification'] ?? null) === 'zero'
            || (($row->equipment_review['classification'] ?? null) === 'required' && ($row->equipment_review['completeness'] ?? null) === 'primary_verified'));
        $actor = User::query()->where('role', UserRole::SuperAdmin)->orderBy('id')->firstOrFail();
        $clock = Carbon::getTestNow();
        $immutableClock = CarbonImmutable::getTestNow();
        $mail = Mail::getFacadeRoot();
        $notifications = Notification::getFacadeRoot();
        $queue = Queue::getFacadeRoot();
        if ($apply) {
            // Scope includes all rows that this command could append to; credentials never exported.
            $snapshot = [];
            foreach (['branch_services', 'equipment_units', 'equipment_unit_events', 'branch_equipment_capacities',
                'technician_working_hours', 'technician_schedule_exceptions', 'appointments', 'appointment_events',
                'appointment_equipment_requirements', 'staff_assignments', 'staff_lifecycle_events'] as $table) {
                $snapshot[$table] = DB::table($table)->get();
            }
            $snapshot['staff'] = User::query()->where('role', 'technician')->get(['id', 'name', 'email', 'branch_id', 'employment_status']);
            $path = storage_path('app/private/clinic-backups/'.self::PREFIX.'-'.$anchor->format('Ymd-His-u').'.json');
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }
            file_put_contents($path, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $report['backup'] = $path;
            Notification::fake();
            Mail::fake();
            Queue::fake();
        }
        try {
            $work = function () use ($apply, $branches, $reviewed, $actor, $anchor, &$report): void {
                foreach ($branches as $branch) {
                    [$desired, $technicians, $appointments] = self::TARGETS[$branch->code];
                    if (! $branch->is_active || ! $branch->supportsClinic()) {
                        $report['branches'][] = ['id' => $branch->id, 'name' => $branch->name, 'excluded' => 'Inactive or not Clinic-enabled'];

                        continue;
                    }
                    if ($apply) {
                        Branch::query()->whereKey($branch->id)->lockForUpdate()->firstOrFail();
                    }
                    $existing = BranchService::query()->where('branch_id', $branch->id)->pluck('service_id');
                    $selected = $reviewed->reject(fn ($service) => $existing->contains($service->id))->take(max(0, $desired - $existing->count()));
                    foreach ($selected as $service) {
                        if ($apply) {
                            BranchService::query()->create(['branch_id' => $branch->id, 'service_id' => $service->id, 'is_available' => true, 'capacity' => 1]);
                        }
                        $report['created']['offerings']++;
                    }
                    $offeredIds = $existing->merge($selected->pluck('id'));
                    $offered = Service::query()->whereIn('id', $offeredIds)->with('equipmentRequirements.equipmentType')->get();
                    $requirements = $offered->flatMap->equipmentRequirements->groupBy('equipment_type_id');
                    foreach ($requirements as $typeId => $rows) {
                        if (! $rows->first()->equipmentType?->is_active) {
                            continue;
                        }
                        $required = max(1, (int) $rows->max('quantity'));
                        $current = EquipmentUnit::query()->where('branch_id', $branch->id)->where('equipment_type_id', $typeId)->count();
                        for ($i = $current; $i < $required; $i++) {
                            if ($apply) {
                                $request = Request::create('/', 'POST', ['name' => $rows->first()->equipmentType->name,
                                    'branch_id' => $branch->id, 'equipment_type_id' => $typeId,
                                    'notes' => self::PREFIX.'; synthetic pooled resource, not a verified commercial asset.']);
                                $request->setUserResolver(fn () => $actor);
                                app(EquipmentUnitController::class)->store($request);
                            }
                            $report['created']['units']++;
                        }
                    }
                    $eligible = app(TechnicianAvailabilityService::class)->eligibleQuery($branch->id)->count();
                    for ($i = 1; $eligible < $technicians; $i++) {
                        $email = self::PREFIX.'.technician.'.$branch->id.'.'.$i.'@demo.invalid';
                        if (User::withTrashed()->where('email', $email)->exists()) {
                            continue;
                        }
                        if ($apply) {
                            $staff = app(AdminPortalRepository::class)->saveStaff(null, ['name' => ClinicDevelopmentIdentity::name($email),
                                'email' => $email, 'password' => Str::random(64), 'role' => 'technician',
                                'branch_id' => $branch->id, 'job_title' => 'Kỹ thuật viên DEMO', 'employment_status' => 'working']);
                            for ($weekday = 0; $weekday <= 6; $weekday++) {
                                $hour = $branch->businessHours->firstWhere('weekday', $weekday);
                                if ($hour?->is_closed) {
                                    continue;
                                }
                                $open = max($i % 2 ? '09:00' : '10:00', substr($hour?->opens_at ?? '09:00', 0, 5));
                                $close = min($i % 2 ? '17:00' : '19:00', substr($hour?->closes_at ?? '20:00', 0, 5));
                                if ($open < $close) {
                                    $staff->technicianWorkingHours()->create(['weekday' => $weekday, 'starts_at' => $open, 'ends_at' => $close]);
                                }
                            }
                            $staff->forceFill(['technician_schedule_configured_at' => now()])->save();
                            $staff->technicianScheduleExceptions()->create(['date' => $anchor->addDays(45)->toDateString(), 'mode' => 'unavailable',
                                'intervals' => [], 'reason' => 'DEMO: nghỉ theo lịch minh họa, không thay đổi lịch hẹn hiện có.']);
                        }
                        $eligible++;
                        $report['created']['technicians']++;
                    }
                    $bookable = $reviewed->whereIn('id', $offeredIds)->filter(fn ($service) => $service->duration_minutes > 0 && $service->duration_minutes <= 180)->values();
                    for ($i = 1; $i <= $appointments; $i++) {
                        $marker = self::PREFIX.':'.$branch->id.':'.$i;
                        if (Appointment::query()->where('customer_note', $marker)->exists()) {
                            continue;
                        }
                        if (! $apply) {
                            $report['created']['appointments']++;

                            continue;
                        }
                        if ($bookable->isEmpty()) {
                            throw new \RuntimeException('No reviewed bookable services for '.$branch->code);
                        }
                        $email = self::PREFIX.'.customer.'.$branch->id.'.'.$i.'@demo.invalid';
                        $customer = User::withTrashed()->where('email', $email)->first();
                        if ($customer !== null && ($customer->trashed() || $customer->role !== UserRole::Customer)) {
                            throw new \RuntimeException('Conflicting demo customer identity.');
                        }
                        if ($customer === null) {
                            $customer = User::query()->create(['name' => ClinicDevelopmentIdentity::name($email), 'email' => $email, 'password' => Str::random(64), 'role' => 'customer']);
                            $report['created']['customers']++;
                        }
                        // Future appointments only: never manufacture past attendance or backdate staff history.
                        $appointment = null;
                        for ($attempt = 0; $attempt < 28 && $appointment === null; $attempt++) {
                            $service = $bookable[($i + $attempt - 1) % $bookable->count()];
                            $date = $anchor->addDays(1 + intdiv($i - 1, 3) + $attempt)->toDateString();
                            $available = app(ClinicService::class)->getAvailableSlots($branch->id, $service->id, $date);
                            $candidates = collect($available['slots'])->where('available', true)->values();
                            $slot = $candidates->isEmpty() ? null : $candidates[(int) floor((($i - 1) % 4) * ($candidates->count() - 1) / 3)];
                            if ($slot === null) {
                                continue;
                            }
                            $start = CarbonImmutable::parse($slot['start_at'])->setTimezone(config('app.timezone'));
                            $appointment = app(CustomerAppointments::class)->create($customer, ['branch_id' => $branch->id, 'service_id' => $service->id,
                                'appointment_date' => $date, 'start_time' => $start->format('H:i'), 'customer_note' => $marker]);
                        }
                        if ($appointment === null) {
                            throw new \RuntimeException('No feasible demo slot: '.$marker);
                        }
                        if ($i % 10 === 0) {
                            app(CustomerAppointments::class)->cancel($customer, $appointment->id);
                        } elseif ($i % 3 !== 0) {
                            app(StaffAppointments::class)->confirm($actor, $appointment->id);
                        }
                        $report['created']['appointments']++;
                    }
                    // Historical fixtures use a separate synthetic evening technician, created before
                    // those scenarios. Never backdate existing users, appointments or machine history.
                    $manual = $bookable->first(fn ($service) => ($service->equipment_review['classification'] ?? null) === 'zero'
                        && $service->duration_minutes <= 60);
                    if ($appointments > 0 && $manual !== null) {
                        $email = self::PREFIX.'.history.technician.'.$branch->id.'@demo.invalid';
                        $historian = User::withTrashed()->where('email', $email)->first();
                        if ($historian !== null && ($historian->trashed() || $historian->role !== UserRole::Technician || $historian->branch_id !== $branch->id)) {
                            throw new \RuntimeException('Conflicting historical fixture identity.');
                        }
                        if ($historian === null) {
                            if ($apply) {
                                Carbon::setTestNow($anchor->subDays(14));
                                CarbonImmutable::setTestNow($anchor->subDays(14));
                                $historian = app(AdminPortalRepository::class)->saveStaff(null, ['name' => ClinicDevelopmentIdentity::name($email),
                                    'email' => $email, 'password' => Str::random(64), 'role' => 'technician', 'branch_id' => $branch->id,
                                    'job_title' => 'Kỹ thuật viên DEMO', 'employment_status' => 'working']);
                                for ($day = 0; $day <= 6; $day++) {
                                    $historian->technicianWorkingHours()->create(['weekday' => $day, 'starts_at' => '19:00', 'ends_at' => '20:00']);
                                }
                                $historian->forceFill(['technician_schedule_configured_at' => now()])->save();
                                Carbon::setTestNow($anchor);
                                CarbonImmutable::setTestNow($anchor);
                            }
                            $report['created']['technicians']++;
                        }
                        for ($history = 1; $history <= 3; $history++) {
                            $marker = self::PREFIX.':history:'.$branch->id.':'.$history;
                            if (Appointment::where('customer_note', $marker)->exists()) {
                                continue;
                            }
                            if (! $apply) {
                                $report['created']['appointments']++;

                                continue;
                            }
                            $date = $anchor->subDays(3 + $history)->startOfDay();
                            Carbon::setTestNow($date->setTime(8, 0));
                            CarbonImmutable::setTestNow($date->setTime(8, 0));
                            $customerEmail = self::PREFIX.'.history.customer.'.$branch->id.'.'.$history.'@demo.invalid';
                            $customer = User::where('email', $customerEmail)->first();
                            if ($customer === null) {
                                $customer = User::create(['name' => ClinicDevelopmentIdentity::name($customerEmail), 'email' => $customerEmail,
                                    'password' => Str::random(64), 'role' => 'customer']);
                                $report['created']['customers']++;
                            }
                            $slots = app(ClinicService::class)->getAvailableSlots($branch->id, $manual->id, $date->toDateString());
                            $slot = collect($slots['slots'])->first(fn ($row) => $row['available']
                                && CarbonImmutable::parse($row['start_at'])->setTimezone(config('app.timezone'))->format('H:i') >= '19:00');
                            if ($slot === null) {
                                throw new \RuntimeException('Historical demo evening slot unavailable: '.$marker);
                            }
                            $start = CarbonImmutable::parse($slot['start_at'])->setTimezone(config('app.timezone'));
                            $appointment = app(CustomerAppointments::class)->create($customer, ['branch_id' => $branch->id, 'service_id' => $manual->id,
                                'appointment_date' => $date->toDateString(), 'start_time' => $start->format('H:i'), 'customer_note' => $marker]);
                            if ($appointment->technician_id !== $historian->id) {
                                throw new \RuntimeException('Historical appointment would use a non-historical technician.');
                            }
                            app(StaffAppointments::class)->confirm($actor, $appointment->id);
                            Carbon::setTestNow($start);
                            CarbonImmutable::setTestNow($start);
                            app(StaffAppointments::class)->start($actor, $appointment->id, ['staff_note' => 'DEMO synthetic historical scenario']);
                            $end = CarbonImmutable::parse($slot['end_at']);
                            Carbon::setTestNow($end);
                            CarbonImmutable::setTestNow($end);
                            app(StaffAppointments::class)->complete($actor, $appointment->id, ['staff_note' => 'DEMO synthetic historical completion; no payment generated']);
                            $report['created']['appointments']++;
                            Carbon::setTestNow($anchor);
                            CarbonImmutable::setTestNow($anchor);
                        }
                    }
                    $report['branches'][] = ['id' => $branch->id, 'name' => $branch->name, 'offerings_before' => $existing->count(),
                        'offerings_after' => $offeredIds->unique()->count(), 'eligible_technicians' => $eligible, 'appointment_target' => $appointments];
                }
            };
            if ($apply) {
                DB::transaction($work);
            } else {
                $work();
            }
        } finally {
            Carbon::setTestNow($clock);
            CarbonImmutable::setTestNow($immutableClock);
            if ($apply) {
                Mail::swap($mail);
                Notification::swap($notifications);
                Queue::swap($queue);
            }
        }
        $report['limitations'] = ['Clearly synthetic historical completed fixtures use domain transitions and a scoped historical clock; no existing timestamps changed.',
            'Unresolved/partial services preserved; excluded from new demo bookings. No additional equipment mapping invented.'];
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if ($this->option('report')) {
            file_put_contents($this->option('report'), $json);
        }
        $this->line($json);

        return self::SUCCESS;
    }
}
