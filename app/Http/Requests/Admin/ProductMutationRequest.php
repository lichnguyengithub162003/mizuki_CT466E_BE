<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProductMutationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $data = $this->all();
        if ($this->isMethod('post') && ! array_key_exists('status', $data)) {
            $data['status'] = 'draft';
            $data['is_active'] = false;
        }
        if ($this->isMethod('post') && empty($data['slug'])) {
            $data['slug'] = Str::slug($data['name'] ?? 'san-pham').'-'.strtolower((string) Str::ulid());
        }
        foreach ($data['variants'] ?? [] as $index => $variant) {
            if (empty($variant['id']) && empty($variant['sku'])) {
                $data['variants'][$index]['sku'] = 'PV'.strtoupper((string) Str::ulid());
            }
            if (array_key_exists('barcode', $variant) && $variant['barcode'] === '') {
                $data['variants'][$index]['barcode'] = null;
            }
        }
        $this->merge($data);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $productId = $this->route('product');

        $draft = $this->input('status') === 'draft';

        return [
            'status' => ['sometimes', Rule::in(['draft', 'published', 'unpublished'])],
            'category_id' => [$creating && ! $draft ? 'required' : 'sometimes', $draft ? 'nullable' : 'required', 'integer', Rule::exists('categories', 'id')->whereNull('deleted_at')],
            'brand_id' => [$creating && ! $draft ? 'required' : 'sometimes', $draft ? 'nullable' : 'required', 'integer', Rule::exists('brands', 'id')->whereNull('deleted_at')],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'slug' => [$creating ? 'required' : 'sometimes', 'string', 'max:255', Rule::unique('products', 'slug')->ignore($productId)],
            'short_description' => ['sometimes', 'nullable', 'string'],
            'description' => ['sometimes', 'nullable', 'string'],
            'ingredients' => ['sometimes', 'nullable', 'string'],
            'usage_instructions' => ['sometimes', 'nullable', 'string'],
            'specifications' => ['sometimes', 'nullable', 'array'],
            'origin_country' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
            'variants' => [$creating && ! $draft ? 'required' : 'sometimes', 'array'],
            'variants.*.id' => ['sometimes', 'integer'],
            'variants.*.name' => ['required_with:variants', 'string', 'max:255'],
            'variants.*.sku' => ['required_with:variants', 'distinct', 'string', 'max:100'],
            'variants.*.barcode' => ['nullable', 'string', 'max:100'],
            'variants.*.attributes' => ['nullable', 'array'],
            'variants.*.price' => ['required_with:variants', 'integer', 'min:0'],
            'variants.*.sale_price' => ['nullable', 'integer', 'min:0', 'lte:variants.*.price'],
            'variants.*.weight' => ['required_with:variants', 'integer', 'min:0'],
            'variants.*.sort_order' => ['sometimes', 'integer', 'min:0'],
            'variants.*.is_active' => ['sometimes', 'boolean'],
            'images' => ['sometimes', 'array'],
            'images.*.id' => ['sometimes', 'integer'],
            'images.*.image_url' => ['required_without_all:images.*.upload_token,images.*.reuse_image_index', 'string', 'max:2048'],
            'images.*.upload_token' => ['required_without_all:images.*.image_url,images.*.reuse_image_index', 'uuid'],
            'images.*.product_variant_id' => ['nullable', 'integer'],
            'images.*.reuse_image_index' => ['nullable', 'integer', 'min:0'],
            'images.*.variant_index' => ['nullable', 'integer', 'min:0'],
            'images.*.alt_text' => ['nullable', 'string', 'max:255'],
            'images.*.sort_order' => ['sometimes', 'integer', 'min:0'],
            'images.*.is_primary' => ['sometimes', 'boolean'],
        ];
    }
}
