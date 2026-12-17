<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class BranchEquipmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'capacities' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'capacities.*' => ['required', 'array:equipment_type_id,quantity'],
            'capacities.*.equipment_type_id' => ['required', 'integer', 'distinct', 'exists:equipment_types,id'],
            'capacities.*.quantity' => ['required', 'integer', 'min:0', 'max:4294967295'],
        ];
    }
}
