<?php

return [
    'disk' => env('ASSET_DISK', 'r2'),
    'upload_minutes' => 15,
    'access_minutes' => 10,
    'user_quota_bytes' => (int) env('ASSET_USER_QUOTA_BYTES', 2 * 1024 * 1024 * 1024),
    'global_quota_bytes' => (int) env('ASSET_GLOBAL_QUOTA_BYTES', 10 * 1024 * 1024 * 1024),
    'pending_limit' => (int) env('ASSET_PENDING_LIMIT', 5),
    'orphan_grace_hours' => 24,
    'formats' => [
        'image/jpeg' => ['type' => 'image', 'max_bytes' => 5 * 1024 * 1024, 'extensions' => ['jpg', 'jpeg']],
        'image/png' => ['type' => 'image', 'max_bytes' => 5 * 1024 * 1024, 'extensions' => ['png']],
        'image/webp' => ['type' => 'image', 'max_bytes' => 5 * 1024 * 1024, 'extensions' => ['webp']],
        'application/pdf' => ['type' => 'pdf', 'max_bytes' => 50 * 1024 * 1024, 'extensions' => ['pdf']],
        'text/plain' => ['type' => 'text', 'max_bytes' => 5 * 1024 * 1024, 'extensions' => ['txt']],
        'audio/mpeg' => ['type' => 'audio', 'max_bytes' => 30 * 1024 * 1024, 'extensions' => ['mp3']],
        'video/mp4' => ['type' => 'video', 'max_bytes' => 200 * 1024 * 1024, 'extensions' => ['mp4']],
        'application/zip' => ['type' => 'archive', 'max_bytes' => 100 * 1024 * 1024, 'extensions' => ['zip']],
    ],
];
