<?php

namespace App\Models;

use App\Enums\AssetType;
use App\Enums\UploadStatus;
use Database\Factories\AssetFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Asset extends Model
{
    /** @use HasFactory<AssetFactory> */
    use HasFactory, HasUuids;

    protected $hidden = ['disk', 'object_key', 'staging_key'];

    protected function casts(): array
    {
        return [
            'type' => AssetType::class, 'status' => UploadStatus::class,
            'size_bytes' => 'integer', 'expected_size_bytes' => 'integer',
            'metadata' => 'array', 'upload_expires_at' => 'immutable_datetime',
            'storage_cleaned_at' => 'immutable_datetime',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
