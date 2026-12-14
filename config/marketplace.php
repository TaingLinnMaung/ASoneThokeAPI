<?php

return [
    'disk' => 'marketplace',
    'video_max_bytes' => (int) env('MARKETPLACE_VIDEO_MAX_BYTES', 250 * 1024 * 1024),
    'file_max_bytes' => (int) env('MARKETPLACE_FILE_MAX_BYTES', 25 * 1024 * 1024),
    'seller_quota_bytes' => (int) env('MARKETPLACE_SELLER_QUOTA_BYTES', 2 * 1024 * 1024 * 1024),
    'url_lifetime_minutes' => 5,
    'scanner_binary' => env('MARKETPLACE_SCANNER_BINARY', 'clamscan'),
    'ffprobe_binary' => env('MARKETPLACE_FFPROBE_BINARY', 'ffprobe'),
];
