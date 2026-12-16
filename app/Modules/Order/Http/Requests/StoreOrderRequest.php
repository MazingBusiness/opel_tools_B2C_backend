<?php

namespace App\Modules\Order\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrderRequest extends FormRequest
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
        return [
            'address_id' => [
                'required',
                'integer',
                Rule::exists('addresses', 'id')->where(fn ($q) => $q->where('user_id', $this->user()->id)),
            ],
            // Subtotal the shopper saw; a mismatch returns 409 instead of charging a different amount.
            'expected_subtotal' => ['required', 'numeric', 'min:0'],
            'payment_method' => [
                'sometimes',
                'string',
                Rule::in(['zoho', 'cod']),
            ],
        ];
    }
}
