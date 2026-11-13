<?php

namespace App\Http\Requests\Admin;

use App\Models\Brand;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BrandListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in([Brand::STATUS_PUBLISHED, Brand::STATUS_HIDDEN, Brand::STATUS_DRAFT])],
            'origin_country' => ['sometimes', 'string', 'max:100'],
            'product_count_min' => ['sometimes', 'integer', 'min:0'],
            'product_count_max' => ['sometimes', 'integer', 'min:0'],
            'sort' => ['sometimes', Rule::in(['name', 'created_at', 'product_count'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }
}
