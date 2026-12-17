<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EquipmentTypeMutationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('code'))) {
            $this->merge(['code' => strtoupper(trim($this->input('code')))]);
        }
    }

    public function rules(): array
    {
        $presence = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'code' => ['sometimes', 'required', 'string', 'max:50', 'regex:/^[A-Z0-9]+(?:[-_][A-Z0-9]+)*$/', Rule::unique('equipment_types', 'code')->ignore($this->route('id'))],
            'name' => [$presence, 'required', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'image_upload_token' => ['sometimes', 'required', 'uuid'],
            'remove_image' => ['sometimes', 'boolean'],
            'english_name' => ['nullable', 'string', 'max:255'],
            'technology_family' => ['nullable', 'string', 'max:255'],
            'overview' => ['nullable', 'string', 'max:10000'],
            'operating_principle' => ['nullable', 'string', 'max:10000'],
            'technical_characteristics' => ['nullable', 'string', 'max:10000'],
            'operating_guidance' => ['nullable', 'string', 'max:10000'],
            'safety_precautions' => ['nullable', 'string', 'max:10000'],
            'maintenance_guidance' => ['nullable', 'string', 'max:10000'],
            'recommended_operator_count' => ['nullable', 'integer', 'between:1,100'],
            'reference_sources' => ['nullable', 'array', 'list', 'max:30'],
            'reference_sources.*' => ['required', 'url:http,https', 'max:2048'],
        ];
    }
}
