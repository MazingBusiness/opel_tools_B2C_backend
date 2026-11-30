<?php

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrderShippingQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $box = ['nullable', 'integer', 'min:1', 'max:300'];

        return [
            'branch' => ['required', 'string', Rule::in(array_keys((array) config('branches')))],
            'weight_grams' => ['required', 'integer', 'min:1', 'max:50000'],
            'mode' => ['required', Rule::in(['surface', 'express'])],
            'length_cm' => [...$box, 'required_with:breadth_cm,height_cm'],
            'breadth_cm' => [...$box, 'required_with:length_cm,height_cm'],
            'height_cm' => [...$box, 'required_with:length_cm,breadth_cm'],
        ];
    }
}
