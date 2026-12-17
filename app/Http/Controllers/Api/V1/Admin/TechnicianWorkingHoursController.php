<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Admin\TechnicianWorkingHoursRequest;
use App\Models\User;
use App\Services\Admin\EquipmentIncidentService;
use App\Services\Admin\EquipmentManagementService;
use App\Services\TechnicianAvailabilityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TechnicianWorkingHoursController extends BaseController
{
    public function __construct(private readonly TechnicianAvailabilityService $availability) {}

    private function technician(Request $request, int $id, bool $lock = false): User
    {
        $query = User::query()->where('role', 'technician')->whereNotNull('branch_id');
        if ($request->user()->role !== UserRole::SuperAdmin) {
            $query->where('branch_id', $request->user()->branch_id ?? 0);
        }

        return ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
    }

    private function payload(User $technician): array
    {
        return ['technician_id' => $technician->id, 'branch_id' => $technician->branch_id,
            'configured' => $technician->technician_schedule_configured_at !== null,
            'fallback' => $technician->technician_schedule_configured_at === null ? 'clinic_business_hours' : null,
            'exceptions' => $technician->technicianScheduleExceptions()
                ->get(['date', 'mode', 'intervals', 'reason'])->toArray(),
            'intervals' => $technician->technicianWorkingHours()->get()->map(fn ($hour) => [
                'weekday' => $hour->weekday, 'starts_at' => substr($hour->starts_at, 0, 5), 'ends_at' => substr($hour->ends_at, 0, 5),
            ])->all()];
    }

    public function show(Request $request, int $id)
    {
        return $this->successResponseRaw($request, $this->payload($this->technician($request, $id)));
    }

    public function preview(TechnicianWorkingHoursRequest $request, int $id)
    {
        $technician = $this->technician($request, $id);
        $result = DB::transaction(function () use ($request, $id, $technician): array {
            app(EquipmentManagementService::class)->branch($request->user(), $technician->branch_id, true);
            $current = $this->technician($request, $id, true);
            $intervals = $request->validated('intervals');
            if ($intervals !== null) {
                $intervals = collect($intervals)->sortBy(fn ($row) => $row['weekday'].' '.$row['starts_at'])->values()->all();
            }
            $appointments = $current->technicianAppointments()->whereIn('status', ['pending', 'confirmed', 'in_progress'])
                ->where('ends_at', '>', now())->orderBy('starts_at')->orderBy('id')->lockForUpdate()->get();

            return ['affected' => $appointments->filter(fn ($row) => ! $this->availability->withinSchedule($current, $row->starts_at, $row->ends_at, $intervals, exceptions: $request->validated('exceptions')))
                ->map(function ($row) use ($current): array {
                    // Candidate list is advisory. The existing assignment action revalidates transactionally.
                    $candidates = $this->availability->eligibleQuery($current->branch_id)->whereKeyNot($current->id)
                        ->with(['technicianWorkingHours', 'technicianScheduleExceptions'])->get()
                        ->filter(fn ($candidate) => $this->availability->withinSchedule($candidate, $row->starts_at, $row->ends_at)
                            && ! $this->availability->overlapping($row->starts_at, $row->ends_at, $row->id)->where('technician_id', $candidate->id)->exists());

                    return ['id' => $row->id, 'number' => $row->appointment_number, 'starts_at' => $row->starts_at->toIso8601String(),
                        'status' => $row->status->value, 'candidates' => $candidates->map(fn ($candidate) => ['id' => $candidate->id, 'name' => $candidate->name])->values()->all()];
                })->values()->all()];
        });

        return $this->successResponseRaw($request, $result);
    }

    public function update(TechnicianWorkingHoursRequest $request, int $id)
    {
        $branchId = $this->technician($request, $id)->branch_id;
        $data = DB::transaction(function () use ($request, $id, $branchId) {
            app(EquipmentManagementService::class)->branch($request->user(), $branchId, true);
            $technician = $this->technician($request, $id, true);
            abort_unless($technician->branch_id === $branchId, 409, 'Phân công đã thay đổi; vui lòng tải lại.');
            $weekly = $request->validated('intervals');
            $intervals = $weekly === null ? null
                : collect($weekly)->sortBy(fn ($row) => $row['weekday'].' '.$row['starts_at'])->values()->all();
            $exceptions = $request->validated('exceptions');
            if ($exceptions !== null) {
                foreach ($exceptions as &$exception) {
                    $exception['intervals'] = collect($exception['intervals'])->sortBy('starts_at')->values()->all();
                }
                unset($exception);
            }
            $appointments = $technician->technicianAppointments()->whereIn('status', ['pending', 'confirmed', 'in_progress'])
                ->where('ends_at', '>', now())->lockForUpdate()->get();
            $conflicts = [];
            foreach ($appointments as $appointment) {
                if (! $this->availability->withinSchedule($technician, $appointment->starts_at, $appointment->ends_at, $intervals, exceptions: $exceptions)) {
                    $conflicts[] = '#'.$appointment->id;
                }
            }
            if ($conflicts !== []) {
                $emergency = $request->boolean('confirm_conflicts') && $intervals === null
                    && $appointments->filter(fn ($appointment) => in_array('#'.$appointment->id, $conflicts, true))
                        ->every(function ($appointment) use ($exceptions): bool {
                            $exception = collect($exceptions ?? [])->firstWhere('date', $appointment->starts_at->toDateString());

                            return $exception !== null && $exception['mode'] === 'unavailable' && filled($exception['reason'] ?? null);
                        });
                if (! $emergency) {
                    throw ValidationException::withMessages(['intervals' => [
                        'Giờ làm mới không bao phủ lịch hẹn đã được phân công: '.implode(', ', $conflicts).'.',
                    ]]);
                }
                foreach ($appointments as $appointment) {
                    if (! in_array('#'.$appointment->id, $conflicts, true)) {
                        continue;
                    }
                    $open = DB::table('appointment_equipment_incidents')->where('appointment_id', $appointment->id)
                        ->where('kind', 'technician')->where('technician_id', $technician->id)->whereNull('resolved_at')->exists();
                    if ($open) {
                        continue;
                    }
                    $notificationId = $appointment->user_id === null ? null : (string) Str::uuid();
                    $incidentId = DB::table('appointment_equipment_incidents')->insertGetId([
                        'appointment_id' => $appointment->id, 'kind' => 'technician', 'technician_id' => $technician->id,
                        'reason' => 'Kỹ thuật viên không khả dụng theo ngoại lệ đã xác nhận. Cần kiểm tra phân công.',
                        'notification_id' => $notificationId, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    if ($notificationId !== null) {
                        DB::table('notifications')->insert([
                            'id' => $notificationId, 'type' => EquipmentIncidentService::NOTIFICATION,
                            'notifiable_type' => (new User)->getMorphClass(), 'notifiable_id' => $appointment->user_id,
                            'data' => json_encode(['incident_id' => $incidentId, 'appointment_id' => $appointment->id,
                                'appointment_number' => $appointment->appointment_number, 'service' => $appointment->service_name,
                                'branch' => $technician->branch?->name, 'starts_at' => $appointment->starts_at->toIso8601String(),
                                'status' => $appointment->status->value, 'message' => 'Lịch hẹn cần được chi nhánh hỗ trợ kiểm tra nhân sự. Vui lòng liên hệ chi nhánh; lịch chưa tự động thay đổi.'],
                                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            }
            if ($exceptions !== null) {
                $technician->technicianScheduleExceptions()->whereNotIn('date', array_column($exceptions, 'date'))->delete();
                foreach ($exceptions as $exception) {
                    $technician->technicianScheduleExceptions()->updateOrCreate(
                        ['date' => $exception['date']],
                        [...$exception, 'reason' => $exception['reason'] ?? null],
                    );
                }
            }
            if ($intervals !== null) {
                $technician->technicianWorkingHours()->delete();
                $technician->technicianWorkingHours()->createMany($intervals);
                $technician->forceFill(['technician_schedule_configured_at' => now()])->save();
            }

            return $this->payload($technician);
        }, 3);

        return $this->successResponseRaw($request, $data);
    }
}
