<?php

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Validation\Rule;

class AdminProductExportRequest extends AdminCatalogIndexRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'format' => ['sometimes', Rule::in(['xlsx', 'csv'])],
        ];
    }
}
