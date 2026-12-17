<?php

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Api\V1\BaseController;
use App\Services\Admin\EquipmentIncidentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClinicNotificationController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $rows = $request->user()->notifications()->where('type', EquipmentIncidentService::NOTIFICATION)->paginate(20);

        return $this->successResponseRaw($request, $rows->items(), meta: ['pagination' => [
            'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total(),
        ]]);
    }

    public function acknowledge(Request $request, string $id): JsonResponse
    {
        $notification = $request->user()->notifications()->where('type', EquipmentIncidentService::NOTIFICATION)->findOrFail($id);
        $notification->markAsRead();

        return $this->successResponseRaw($request, $notification->toArray());
    }
}
