<?php

namespace App\Http\Requests;

use App\Enums\AssetKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssetUploadRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::enum(AssetKind::class)],
            'file' => ['required', 'file'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:2147483647'],
            'is_preview' => ['sometimes', 'boolean'],
            'storage_key' => ['missing'], 'storage_disk' => ['missing'],
            'status' => ['missing'], 'product_id' => ['missing'], 'size_bytes' => ['missing'],
        ];
    }
}
