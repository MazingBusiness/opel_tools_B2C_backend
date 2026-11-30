<?php

namespace App\Modules\Shipping\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreShipmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $side = fn (string $a, string $b) => ['nullable', "required_with:{$a},{$b}", 'integer', 'min:1', 'max:300'];

        return [
            'mode' => ['required', 'in:surface,express'],
            'weight_grams' => ['required', 'integer', 'min:1', 'max:50000'],
            'length_cm' => $side('breadth_cm', 'height_cm'),
            'breadth_cm' => $side('length_cm', 'height_cm'),
            'height_cm' => $side('length_cm', 'breadth_cm'),
        ];
    }
}
