<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegisterSellerRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'shop_name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'user_id' => ['missing'],
            'status' => ['missing'],
            'role' => ['missing'],
        ];
    }
}
