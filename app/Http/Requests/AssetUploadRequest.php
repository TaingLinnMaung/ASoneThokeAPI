<?php

namespace App\Http\Requests;

use App\Enums\AssetKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssetUploadRequest extends FormRequest
{
    public function rules(): array
    {
        $video = $this->input('kind') === 'video';
        $limit = (int) config($video ? 'marketplace.video_max_bytes' : 'marketplace.file_max_bytes');

        return [
            'title' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::enum(AssetKind::class)],
            'file' => ['required', 'file', 'extensions:'.($video ? 'mp4' : 'pdf'), 'mimetypes:'.($video ? 'video/mp4' : 'application/pdf'), 'max:'.intdiv($limit, 1024)],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:2147483647'],
            'is_preview' => ['sometimes', 'boolean'],
            'storage_key' => ['missing'], 'storage_disk' => ['missing'],
            'status' => ['missing'], 'product_id' => ['missing'], 'size_bytes' => ['missing'],
        ];
    }
}
