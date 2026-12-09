<?php

namespace App\Modules\Admin\Http\Requests;

use App\Modules\Catalog\Support\ProductVisibility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdminCatalogIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('q') && is_string($this->q)) {
            $this->merge(['q' => trim($this->q)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'nullable', Rule::in(['overridden', 'hidden', 'no_image'])],
            'group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'category_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'parent_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'level' => ['sometimes', 'nullable', Rule::in(['top', 'sub'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'brand_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'visibility' => ['sometimes', 'nullable', Rule::in(['not_visible', ...array_column(ProductVisibility::cases(), 'value')])],
            'stock' => ['sometimes', 'nullable', Rule::in(['in', 'out'])],
            'price' => ['sometimes', 'nullable', Rule::in(['priced', 'unpriced'])],
            'edits' => ['sometimes', 'nullable', Rule::in(['edited', 'unedited'])],
        ];
    }
}
