<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ServiceMutationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'required', 'string', 'max:255'],
            'slug' => [$required, 'required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/', Rule::unique('services', 'slug')->ignore($this->route('id'))],
            'category' => [$required, 'required', 'string', 'max:50'],
            'short_description' => ['sometimes', 'nullable', 'string', 'max:65535'],
            'description' => ['sometimes', 'nullable', 'string'],
            'price' => [$required, 'integer', 'min:0', 'max:9007199254740991'],
            'duration_minutes' => [$required, 'integer', 'min:1', 'max:4294967295'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:4294967295'],
            'is_active' => ['sometimes', 'boolean'],
            // Current resolved URLs are checked against the locked Service before persistence.
            'image_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'image_upload_token' => ['sometimes', 'required', 'uuid'],
            'remove_image' => ['sometimes', 'boolean'],
            'admin_managed_at' => ['prohibited'],
            'equipment_requirements' => ['sometimes', 'array', 'list', 'max:100'],
            'equipment_requirements.*' => ['required', 'array:equipment_type_id,quantity'],
            'equipment_requirements.*.equipment_type_id' => ['required', 'integer', 'distinct', Rule::exists('equipment_types', 'id')->where('is_active', true)],
            'equipment_requirements.*.quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
            'branches' => ['sometimes', 'array', 'list', 'max:100'],
            'branches.*' => ['required', 'array:id,is_available,capacity'],
            'branches.*.id' => ['required', 'integer', 'distinct', Rule::exists('branches', 'id')->whereNull('deleted_at')->whereIn('branch_type', ['clinic', 'hybrid'])],
            'branches.*.is_available' => ['required', 'boolean'],
            'branches.*.capacity' => ['required', 'integer', 'min:1', 'max:4294967295'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $operations = (int) $this->exists('image_url')
                + (int) $this->exists('image_upload_token')
                + (int) $this->boolean('remove_image');
            if ($operations > 1) {
                $validator->errors()->add('image_url', 'Chỉ được chọn một thao tác ảnh trong mỗi yêu cầu.');
            }
        });
    }
}
