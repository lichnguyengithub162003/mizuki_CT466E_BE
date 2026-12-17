<?php

namespace App\Repositories;

use App\Enums\AppointmentStatus;
use App\Enums\BranchType;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentEvent;
use App\Models\Branch;
use App\Models\BranchService;
use App\Models\Service;
use App\Models\User;
use App\Services\Admin\AppointmentAttention;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/** @extends BaseRepository<Appointment> */
class AppointmentRepository extends BaseRepository
{
    public function __construct(
        Appointment $appointment,
        private readonly BranchService $branchService,
        private readonly User $user,
    ) {
        parent::__construct($appointment);
    }

    public function transaction(Closure $callback): mixed
    {
        return DB::transaction($callback, 3);
    }

    public function lockCustomer(int $userId): ?User
    {
        return $this->user->newQuery()
            ->whereKey($userId)
            ->lockForUpdate()
            ->first();
    }

    public function lockBookableBranchService(int $branchId, int $serviceId): ?BranchService
    {
        // Match importer/Service CRUD: Service before its branch_services rows.
        // This also stabilizes trusted price/duration while taking appointment snapshots.
        $service = Service::query()->where('is_active', true)->whereKey($serviceId)->lockForUpdate()->first();
        if ($service === null) {
            return null;
        }
        if (Branch::query()->whereKey($branchId)->where('is_active', true)->whereIn('branch_type', ['clinic', 'hybrid'])->lockForUpdate()->first() === null) {
            return null;
        }
        $offering = $this->branchService->newQuery()
            ->where('branch_id', $branchId)
            ->where('service_id', $serviceId)
            ->where('is_available', true)
            ->whereHas('branch', function (Builder $query): void {
                $query->where('is_active', true)
                    ->whereIn('branch_type', [
                        BranchType::Clinic->value,
                        BranchType::Hybrid->value,
                    ]);
            })
            ->whereHas('service', fn (Builder $query): Builder => $query->where('is_active', true))
            ->with(['branch:id,name,code,branch_type,is_active'])
            ->lockForUpdate()
            ->first();
        if ($offering === null) {
            return null;
        }
        // Keep Service -> Branch -> offering -> requirements lock ordering. Do not use a
        // relationship subquery on the initial Service locking read or a stale snapshot.
        if ($service->equipment_review !== null) {
            $service->setRelation('equipmentRequirements', $service->equipmentRequirements()->orderBy('equipment_type_id')->lockForUpdate()->get());
        }
        if (! $service->bookingConfigurationComplete()) {
            return null;
        }

        return $offering->setRelation('service', $service);
    }

    /** Existing lifecycle operations must serialize even when Service/Branch is hidden or trashed. */
    public function lockAppointmentClinic(Appointment $appointment): void
    {
        Service::withTrashed()->whereKey($appointment->service_id)->lockForUpdate()->firstOrFail();
        Branch::withTrashed()->whereKey($appointment->branch_id)->lockForUpdate()->firstOrFail();
    }

    public function countBlockingAppointments(
        int $branchId,
        int $serviceId,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
    ): int {
        return $this->blockingQuery($startsAt, $endsAt)
            ->where('branch_id', $branchId)
            ->where('service_id', $serviceId)
            ->count();
    }

    public function customerHasOverlap(
        int $userId,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
    ): bool {
        return $this->blockingQuery($startsAt, $endsAt)
            ->where('user_id', $userId)
            ->exists();
    }

    /** @param array<string, mixed> $attributes */
    public function createAppointment(array $attributes, ?int $actorId = null): Appointment
    {
        /** @var Appointment $appointment */
        $appointment = $this->query()->create($attributes);
        $this->recordEvent($appointment, $actorId, 'created', ['status' => $appointment->status->value]);
        if ($appointment->technician_id !== null) {
            $this->recordEvent($appointment, $actorId, 'technician_assigned', ['technician_id' => $appointment->technician_id]);
        }

        return $this->loadDetails($appointment);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Appointment>
     */
    public function paginateForUser(int $userId, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->query()
            ->where('user_id', $userId)
            ->when(
                isset($filters['status']),
                fn (Builder $query): Builder => $query->where('status', $filters['status']),
            )
            ->with([
                'branch:id,name,code,branch_type',
                'service:id,name,slug,image_url',
                'technician:id,name',
                'review' => fn (HasOne $review): HasOne => $review->withTrashed(),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function findForUser(int $appointmentId, int $userId): ?Appointment
    {
        $appointment = $this->query()
            ->whereKey($appointmentId)
            ->where('user_id', $userId)
            ->first();

        return $appointment === null ? null : $this->loadDetails($appointment);
    }

    public function lockForUser(int $appointmentId, int $userId): ?Appointment
    {
        return $this->query()
            ->whereKey($appointmentId)
            ->where('user_id', $userId)
            ->lockForUpdate()
            ->first();
    }

    public function lockCustomerAccount(int $userId): ?User
    {
        return $this->user->newQuery()
            ->whereKey($userId)
            ->where('role', UserRole::Customer->value)
            ->lockForUpdate()
            ->first();
    }

    public function lockTechnicianForBranch(int $technicianId, int $branchId): ?User
    {
        return $this->user->newQuery()
            ->whereKey($technicianId)
            ->where('role', UserRole::Technician->value)
            ->where('employment_status', 'working')
            ->where('branch_id', $branchId)
            ->lockForUpdate()
            ->first();
    }

    public function technicianHasOverlap(
        int $technicianId,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        int $exceptAppointmentId,
    ): bool {
        return $this->blockingQuery($startsAt, $endsAt)
            ->where('technician_id', $technicianId)
            ->where('appointments.id', '!=', $exceptAppointmentId)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Appointment>
     */
    public function paginateForAdmin(
        UserRole $role,
        ?int $branchId,
        array $filters,
        int $perPage,
    ): LengthAwarePaginator {
        $query = $this->filteredAdminQuery($role, $branchId, $filters);
        if (isset($filters['attention'])) {
            $ids = app(AppointmentAttention::class)->matchingIds($query, $filters['attention']);
            $query->whereIn('appointments.id', $ids);
        }
        if (($filters['sort_by'] ?? '') === 'attention') {
            $ids = app(AppointmentAttention::class)->priorityIds($query);
            if ($ids !== []) {
                $clauses = implode(' ', array_fill(0, count($ids), 'WHEN ? THEN ?'));
                $bindings = [];
                foreach ($ids as $position => $id) {
                    $bindings[] = $id;
                    $bindings[] = $position;
                }
                $query->orderByRaw('CASE appointments.id '.$clauses.' ELSE '.count($ids).' END', $bindings);
            }
            $query->orderBy('starts_at')->orderBy('id');
        } else {
            $query->orderBy($filters['sort_by'] ?? 'created_at', $filters['sort_direction'] ?? 'desc')
                ->orderBy('id', $filters['sort_direction'] ?? 'desc');
        }
        $page = $query->paginate($perPage);
        app(AppointmentAttention::class)->attach($page->getCollection());

        return $page;
    }

    public function filteredAdminQuery(UserRole $role, ?int $branchId, array $filters): Builder
    {
        return $this->applyAdminScope($this->query(), $role, $branchId)
            ->addSelect(['has_unresolved_equipment_incident' => DB::table('appointment_equipment_incidents')
                ->selectRaw('1')->whereColumn('appointment_id', 'appointments.id')->whereNull('resolved_at')->limit(1)])
            ->when(isset($filters['service_id']), fn (Builder $q) => $q->where('service_id', $filters['service_id']))
            ->when(isset($filters['date_from']), fn (Builder $q) => $q->where('ends_at', '>', CarbonImmutable::parse($filters['date_from'], config('app.timezone'))->startOfDay()))
            ->when(isset($filters['date_to']), fn (Builder $q) => $q->where('starts_at', '<', CarbonImmutable::parse($filters['date_to'], config('app.timezone'))->addDay()->startOfDay()))
            ->when(
                $role === UserRole::SuperAdmin && isset($filters['branch_id']),
                fn (Builder $query): Builder => $query->where('branch_id', $filters['branch_id']),
            )
            ->when(
                isset($filters['status']),
                fn (Builder $query): Builder => $query->where('status', $filters['status']),
            )
            ->when(
                isset($filters['technician_id']),
                fn (Builder $query): Builder => $query->where('technician_id', $filters['technician_id']),
            )
            ->when(
                isset($filters['appointment_date']),
                fn (Builder $query): Builder => $query->whereDate('starts_at', $filters['appointment_date']),
            )
            ->when(filled($filters['keyword'] ?? $filters['search'] ?? null), function (Builder $query) use ($filters): void {
                $keyword = trim((string) ($filters['keyword'] ?? $filters['search']));
                $query->where(function (Builder $nested) use ($keyword): void {
                    $nested->where('appointment_number', 'like', "%{$keyword}%")
                        ->orWhere('customer_name', 'like', "%{$keyword}%")
                        ->orWhere('customer_phone', 'like', "%{$keyword}%")
                        ->orWhere('service_name', 'like', "%{$keyword}%")
                        ->orWhereHas('technician', fn ($technician) => $technician->where('name', 'like', "%{$keyword}%"))
                        ->orWhereHas('service', fn ($service) => $service->where('name', 'like', "%{$keyword}%"))
                        ->orWhereHas('user', function (Builder $userQuery) use ($keyword): void {
                            $userQuery->where('name', 'like', "%{$keyword}%")
                                ->orWhere('email', 'like', "%{$keyword}%")
                                ->orWhere('phone', 'like', "%{$keyword}%");
                        });
                    if (preg_match('/^[+0-9\s().-]+$/', $keyword)) {
                        $digits = preg_replace('/[^0-9]/', '', $keyword);
                        if (strlen($digits) >= 3) {
                            $normalized = fn (string $column) => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$column}, ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''), '+', '') LIKE ?";
                            $nested->orWhereRaw($normalized('customer_phone'), ['%'.$digits.'%'])
                                ->orWhereHas('user', fn ($users) => $users->whereRaw($normalized('phone'), ['%'.$digits.'%']));
                        }
                    }
                });
            })
            ->with($this->detailRelations());
    }

    public function findForAdmin(int $appointmentId, UserRole $role, ?int $branchId): ?Appointment
    {
        return $this->applyAdminScope($this->query(), $role, $branchId)
            ->whereKey($appointmentId)
            ->with($this->detailRelations())
            ->first();
    }

    public function lockForAdmin(int $appointmentId, UserRole $role, ?int $branchId): ?Appointment
    {
        return $this->applyAdminScope($this->query(), $role, $branchId)
            ->whereKey($appointmentId)
            ->lockForUpdate()
            ->first();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Appointment>
     */
    public function paginateForTechnician(
        int $technicianId,
        ?int $branchId,
        array $filters,
        int $perPage,
    ): LengthAwarePaginator {
        return $this->applyTechnicianScope($this->query(), $technicianId, $branchId)
            ->when(
                isset($filters['status']),
                fn (Builder $query): Builder => $query->where('status', $filters['status']),
            )
            ->when(
                isset($filters['appointment_date']),
                fn (Builder $query): Builder => $query->whereDate('starts_at', $filters['appointment_date']),
            )
            ->with($this->detailRelations())
            ->orderBy('starts_at')
            ->orderBy('id')
            ->paginate($perPage);
    }

    public function findForTechnician(
        int $appointmentId,
        int $technicianId,
        ?int $branchId,
    ): ?Appointment {
        return $this->applyTechnicianScope($this->query(), $technicianId, $branchId)
            ->whereKey($appointmentId)
            ->with($this->detailRelations())
            ->first();
    }

    public function lockForTechnician(
        int $appointmentId,
        int $technicianId,
        ?int $branchId,
    ): ?Appointment {
        return $this->applyTechnicianScope($this->query(), $technicianId, $branchId)
            ->whereKey($appointmentId)
            ->lockForUpdate()
            ->first();
    }

    public function assignTechnician(Appointment $appointment, User $technician, ?int $actorId = null): Appointment
    {
        $old = $appointment->technician_id;
        $appointment->fill(['technician_id' => $technician->id])->save();
        if ($old !== $technician->id) {
            $this->recordEvent($appointment, $actorId, $old === null ? 'technician_assigned' : 'technician_reassigned', ['from_technician_id' => $old, 'technician_id' => $technician->id]);
        }

        return $this->loadDetails($appointment->refresh());
    }

    public function updateStatus(
        Appointment $appointment,
        AppointmentStatus $status,
        ?string $staffNote = null,
        ?int $actorId = null,
    ): Appointment {
        $previous = $appointment->status;
        $attributes = ['status' => $status];

        if ($staffNote !== null) {
            $attributes['staff_note'] = $staffNote;
        }

        if ($status === AppointmentStatus::Completed) {
            $attributes['completed_at'] = now();
        }

        if ($status === AppointmentStatus::Cancelled) {
            $attributes['cancelled_at'] = now();
        }

        $appointment->fill($attributes)->save();
        if ($previous !== $status) {
            $action = match ($status) {
                AppointmentStatus::Confirmed => 'confirmed', AppointmentStatus::InProgress => 'started',
                AppointmentStatus::Completed => 'completed', AppointmentStatus::Cancelled => 'cancelled',
                default => $status->value,
            };
            $this->recordEvent($appointment, $actorId, $action, ['from_status' => $previous->value, 'status' => $status->value]);
        }

        return $this->loadDetails($appointment->refresh());
    }

    /** @return array<int|string, mixed> */
    private function detailRelations(): array
    {
        return [
            'user:id,name,email,phone',
            'branch:id,name,code,branch_type',
            'service:id,name,slug,image_url',
            'technician:id,name,branch_id',
            'review' => fn (HasOne $review): HasOne => $review->withTrashed(),
            'equipmentRequirements.equipmentType',
        ];
    }

    /** @param Builder<Appointment> $query
     * @return Builder<Appointment>
     */
    private function applyAdminScope(Builder $query, UserRole $role, ?int $branchId): Builder
    {
        if ($role === UserRole::SuperAdmin) {
            return $query;
        }

        if ($role === UserRole::BranchManager && $branchId !== null) {
            return $query->where('branch_id', $branchId);
        }

        return $query->whereRaw('1 = 0');
    }

    /** @param Builder<Appointment> $query
     * @return Builder<Appointment>
     */
    private function applyTechnicianScope(
        Builder $query,
        int $technicianId,
        ?int $branchId,
    ): Builder {
        if ($branchId === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('technician_id', $technicianId)
            ->where('branch_id', $branchId);
    }

    public function markCancelled(Appointment $appointment, ?int $actorId = null): Appointment
    {
        return $this->updateStatus($appointment, AppointmentStatus::Cancelled, null, $actorId);
    }

    public function pendingCount(User $user): int
    {
        return $this->applyAdminScope($this->query(), $user->role, $user->branch_id)->where('status', AppointmentStatus::Pending->value)->count();
    }

    private function recordEvent(Appointment $appointment, ?int $actorId, string $action, array $metadata): void
    {
        AppointmentEvent::query()->create(['appointment_id' => $appointment->id, 'actor_id' => $actorId,
            'action' => $action, 'metadata' => $metadata, 'occurred_at' => now()]);
    }

    public function loadDetails(Appointment $appointment): Appointment
    {
        return $appointment->load($this->detailRelations());
    }

    /** @return Builder<Appointment> */
    private function blockingQuery(
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
    ): Builder {
        return $this->query()
            ->whereIn('status', [
                AppointmentStatus::Pending->value,
                AppointmentStatus::Confirmed->value,
                AppointmentStatus::InProgress->value,
            ])
            ->where('starts_at', '<', $endsAt)
            ->where('ends_at', '>', $startsAt);
    }
}
