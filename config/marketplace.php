<?php

return [
    'disk' => 'marketplace',
    'video_max_bytes' => (int) env('MARKETPLACE_VIDEO_MAX_BYTES', 250 * 1024 * 1024),
    'file_max_bytes' => (int) env('MARKETPLACE_FILE_MAX_BYTES', 25 * 1024 * 1024),
    'image_max_bytes' => (int) env('MARKETPLACE_IMAGE_MAX_BYTES', 5 * 1024 * 1024),
    'audio_max_bytes' => (int) env('MARKETPLACE_AUDIO_MAX_BYTES', 30 * 1024 * 1024),
    'archive_max_bytes' => (int) env('MARKETPLACE_ARCHIVE_MAX_BYTES', 100 * 1024 * 1024),
    'seller_quota_bytes' => (int) env('MARKETPLACE_SELLER_QUOTA_BYTES', 2 * 1024 * 1024 * 1024),
    'url_lifetime_minutes' => 5,
];
