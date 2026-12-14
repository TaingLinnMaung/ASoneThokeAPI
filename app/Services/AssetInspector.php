<?php

namespace App\Services;

use App\Enums\AssetKind;
use App\Models\ProductAsset;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class AssetInspector
{
    /** A non-null result is a permanent rejection; infrastructure errors are retried. */
    public function rejectionReason(ProductAsset $asset): ?string
    {
        $disk = Storage::disk($asset->storage_disk);
        if (! $disk->exists($asset->storage_key)) {
            return 'Uploaded file is missing.';
        }
        $path = $disk->path($asset->storage_key);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $expected = $asset->kind === AssetKind::Video ? 'video/mp4' : 'application/pdf';
        if ($mime !== $expected || $disk->size($asset->storage_key) !== $asset->size_bytes) {
            return 'File contents do not match the declared format or size.';
        }
        $scanLimit = max(config('marketplace.video_max_bytes'), config('marketplace.file_max_bytes'));
        $scan = Process::timeout(120)->run([config('marketplace.scanner_binary'), '--no-summary',
            '--alert-exceeds-max=yes', '--alert-encrypted=yes', '--max-scantime=0',
            '--max-filesize='.$scanLimit, '--max-scansize='.($scanLimit * 2), '--', $path]);
        if ($scan->exitCode() === 1) {
            return 'File failed malware scanning.';
        }
        if (! $scan->successful()) {
            throw new RuntimeException('Malware scanner is unavailable or failed.');
        }
        if ($asset->kind === AssetKind::Video) {
            $probe = Process::timeout(30)->run([config('marketplace.ffprobe_binary'), '-v', 'error',
                '-protocol_whitelist', 'file,pipe', '-f', 'mov', '-show_streams', '-show_format', '-of', 'json', $path]);
            if ($probe->exitCode() === 127) {
                throw new RuntimeException('Video inspector is unavailable.');
            }
            if (! $probe->successful()) {
                return 'Video cannot be inspected.';
            }
            $info = json_decode($probe->output(), true);
            $streams = $info['streams'] ?? [];
            $video = false;
            foreach ($streams as $stream) {
                if (($stream['codec_type'] ?? '') === 'video') {
                    if (($stream['codec_name'] ?? '') !== 'h264') {
                        return 'Video must use H.264.';
                    }
                    $video = true;
                } elseif (($stream['codec_type'] ?? '') === 'audio' && ($stream['codec_name'] ?? '') !== 'aac') {
                    return 'Audio must use AAC.';
                }
            }
            if (! $video || (float) ($info['format']['duration'] ?? 0) <= 0) {
                return 'Video must contain a playable video stream.';
            }
        }

        return null;
    }
}
