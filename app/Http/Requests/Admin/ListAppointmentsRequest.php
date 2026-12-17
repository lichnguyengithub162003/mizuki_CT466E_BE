<?php

namespace App\Http\Requests\Admin;

use App\Enums\AppointmentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListAppointmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(AppointmentStatus::class)],
            'attention' => ['sometimes', Rule::in(['required', 'pending', 'unassigned', 'assigned'])],
            'branch_id' => ['sometimes', 'integer', 'min:1'],
            'service_id' => ['sometimes', 'integer', 'min:1'],
            'date_from' => ['sometimes', 'date_format:Y-m-d'],
            'date_to' => array_filter(['sometimes', 'date_format:Y-m-d', $this->has('date_from') ? 'after_or_equal:date_from' : null]),
            'sort_by' => ['sometimes', Rule::in(['attention', 'starts_at', 'ends_at', 'created_at', 'status', 'service_price'])],
            'sort_direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'technician_id' => ['sometimes', 'integer', 'min:1'],
            'appointment_date' => ['sometimes', 'date_format:Y-m-d'],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:255'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
