<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CheckoutRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'min:1'],
            'checkout_key' => ['required', 'uuid'],
            'seller_profile_id' => ['missing'], 'seller_id' => ['missing'], 'paid_at' => ['missing'],
            'buyer_id' => ['missing'], 'amount_mmk' => ['missing'], 'status' => ['missing'],
        ];
    }
}
