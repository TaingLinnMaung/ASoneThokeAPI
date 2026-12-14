<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductRequest extends FormRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'category_id' => [$required, 'integer', Rule::exists('categories', 'id')->where('is_enabled', true)],
            'title' => [$required, 'string', 'max:255'],
            'slug' => [$required, 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'price_mmk' => ['sometimes', 'integer', 'in:0'],
            'seller_profile_id' => ['missing'], 'status' => ['missing'],
            'blocked_at' => ['missing'], 'first_published_at' => ['missing'],
        ];
    }
}
