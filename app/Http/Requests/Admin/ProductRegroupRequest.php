<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductRegroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $executing = $this->routeIs('api.v1.admin.products.regroup.execute');

        return [
            'action' => ['required', Rule::in(['merge', 'move', 'split', 'representative'])],
            'variant_id' => ['required', 'integer', 'min:1'],
            'target_product_id' => ['required_if:action,merge,move', 'nullable', 'integer', 'min:1'],
            'name' => ['required_if:action,split', 'nullable', 'string', 'max:255'],
            'archive_source' => ['sometimes', 'boolean'],
            'preview_hash' => [$executing ? 'required' : 'sometimes', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'idempotency_key' => [$executing ? 'required' : 'sometimes', 'uuid'],
        ];
    }
}
