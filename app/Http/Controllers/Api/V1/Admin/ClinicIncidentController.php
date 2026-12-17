<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Admin\ListAppointmentsRequest;
use App\Models\Appointment;
use App\Models\User;
use App\Repositories\AppointmentRepository;
use App\Services\Admin\AppointmentAttention;
use App\Services\Admin\AppointmentService;
use App\Services\Admin\EquipmentIncidentService;
use App\Services\Admin\EquipmentManagementService;
use App\Services\TechnicianAvailabilityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClinicIncidentController extends BaseController
{
    public function attention(ListAppointmentsRequest $request)
    {
        $filters = $request->validated();
        unset($filters['attention']);
        $query = app(AppointmentRepository::class)->filteredAdminQuery($request->user()->role, $request->user()->branch_id, $filters);
        $derived = app(AppointmentAttention::class);

        return $this->successResponseRaw($request, [
            'pending' => (clone $query)->where('status', 'pending')->count(),
            'unresolved' => (clone $query)->whereExists(fn ($incidents) => $incidents->selectRaw('1')->from('appointment_equipment_incidents')->whereColumn('appointment_id', 'appointments.id')->whereNull('resolved_at'))->count(),
            'unassigned' => count($derived->matchingIds($query, 'unassigned')),
            'attention' => count($derived->matchingIds($query, 'required')),
        ]);
    }

    public function resolve(Request $request, int $id, int $incidentId)
    {
        $data = $request->validate(['resolution_notes' => ['required', 'string', 'max:2000']]);
        $appointment = app(AppointmentService::class)->detail($request->user(), $id);
        abort_if($appointment === null, 404);
        $result = DB::transaction(function () use ($request, $id, $incidentId, $data, $appointment) {
            app(EquipmentManagementService::class)->branch($request->user(), $appointment->branch_id, true);
            $current = Appointment::query()->lockForUpdate()->findOrFail($id);
            $incident = DB::table('appointment_equipment_incidents')->where('appointment_id', $id)->where('id', $incidentId)->lockForUpdate()->first();
            abort_if($incident === null, 404);
            if ($incident->resolved_at !== null) {
                return $incident;
            }
            $active = in_array($current->status->value, ['pending', 'confirmed', 'in_progress'], true);
            if ($active) {
                if ($incident->kind === 'technician') {
                    $technician = User::query()->where('role', 'technician')->where('employment_status', 'working')
                        ->where('branch_id', $current->branch_id)->lockForUpdate()->find($current->technician_id);
                    abort_unless($technician && app(TechnicianAvailabilityService::class)->withinSchedule($technician, $current->starts_at, $current->ends_at),
                        422, 'Cần phân công kỹ thuật viên hợp lệ trước khi đóng sự cố.');
                } else {
                    $evaluation = app(EquipmentIncidentService::class)->evaluate($current->branch_id);
                    abort_unless($evaluation['accepted']->contains('id', $id), 422, 'Lịch hẹn vẫn chưa đủ thiết bị hoặc chưa xác minh snapshot.');
                }
            }
            DB::table('appointment_equipment_incidents')->where('id', $incidentId)->update([
                'resolved_at' => now(), 'resolved_by' => $request->user()->id, 'resolution_notes' => $data['resolution_notes'], 'updated_at' => now(),
            ]);

            return DB::table('appointment_equipment_incidents')->find($incidentId);
        }, 3);

        return $this->successResponseRaw($request, (array) $result);
    }
}
