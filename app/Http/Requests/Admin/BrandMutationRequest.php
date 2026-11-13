<?php

namespace App\Http\Requests\Admin;

use App\Models\Brand;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class BrandMutationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'slug' => [$creating ? 'required' : 'sometimes', 'string', 'max:255', Rule::unique('brands', 'slug')->ignore($this->route('brand'))],
            'logo_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'logo_upload_token' => ['sometimes', 'uuid'],
            'banner_image' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'banner_upload_token' => ['sometimes', 'uuid'],
            'mobile_banner_image' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'mobile_banner_upload_token' => ['sometimes', 'uuid'],
            'supporting_image' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'supporting_upload_token' => ['sometimes', 'uuid'],
            'description' => ['sometimes', 'nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in([Brand::STATUS_PUBLISHED, Brand::STATUS_HIDDEN, Brand::STATUS_DRAFT])],
            'origin_country' => ['sometimes', 'nullable', 'string', 'max:100'],
            'official_website' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'established_year' => ['sometimes', 'nullable', 'integer', 'between:1800,'.(int) date('Y')],
            'partner_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'partner_relationship' => ['sometimes', 'nullable', Rule::in(['direct', 'official_distributor', 'authorized_retailer', 'other'])],
            'partnership_started_at' => ['sometimes', 'nullable', 'date'],
            'joined_at' => ['sometimes', 'nullable', 'date'],
            'seo_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'seo_description' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->exists('status') && $this->exists('is_active')
                && ! $validator->errors()->has('status') && ! $validator->errors()->has('is_active')
                && $this->boolean('is_active') !== ($this->input('status') === Brand::STATUS_PUBLISHED)) {
                $validator->errors()->add('is_active', 'Trạng thái và is_active không khớp.');
            }
        });
    }
}
