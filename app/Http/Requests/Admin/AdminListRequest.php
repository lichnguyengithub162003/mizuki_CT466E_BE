<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'search' => ['sometimes', 'string', 'max:255'],
            'branch_id' => ['sometimes', 'integer', 'exists:branches,id'],
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'brand_id' => ['sometimes', 'integer', 'exists:brands,id'],
            'is_active' => ['sometimes', 'boolean'],
            'low_stock' => ['sometimes', 'boolean'],
            'rating' => ['sometimes', 'integer', 'between:1,5'],
            'visibility' => ['sometimes', Rule::in(['visible', 'hidden'])],
            'type' => ['sometimes', Rule::in(['product', 'service'])],
            'sort' => ['sometimes', Rule::in(['newest', 'name'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ];

        if ($this->routeIs('api.v1.admin.products.index')) {
            $rules['campaign_id'] = ['sometimes', 'integer', 'exists:product_campaigns,id'];
            $rules['status'] = ['sometimes', Rule::in(['draft', 'published', 'unpublished'])];
            $rules['trash'] = ['sometimes', 'boolean'];
            $rules['variant_type'] = ['sometimes', Rule::in(['simple', 'multiple'])];
            $rules['min_price'] = ['sometimes', 'integer', 'min:0'];
            $rules['max_price'] = ['sometimes', 'integer', 'min:0'];
            $rules['missing_image'] = ['sometimes', 'boolean'];
            $rules['sort'] = ['sometimes', Rule::in(['newest', 'oldest', 'name', 'name_desc', 'price_asc', 'price_desc', 'updated'])];
            $rules['category_id'] = [
                Rule::requiredIf($this->input('category_scope') === 'tree'),
                'integer',
                Rule::exists('categories', 'id')->whereNull('deleted_at'),
            ];
            $rules['category_scope'] = ['sometimes', Rule::in(['direct', 'tree'])];
        }

        return $rules;
    }
}
