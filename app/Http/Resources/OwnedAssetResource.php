<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OwnedAssetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'original_name' => $this->original_name,
            'mime_type' => $this->mime_type, 'type' => $this->type->value,
            'status' => $this->status->value, 'size_bytes' => $this->size_bytes,
            'expected_size_bytes' => $this->expected_size_bytes,
            'upload_expires_at' => $this->upload_expires_at,
            'failure_reason' => $this->metadata['failure_reason'] ?? null,
            'created_at' => $this->created_at,
        ];
    }
}
