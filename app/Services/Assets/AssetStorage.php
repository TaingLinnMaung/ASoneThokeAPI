<?php

namespace App\Services\Assets;

use App\Enums\AssetType;
use App\Models\Asset;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use League\Flysystem\PathTraversalDetected;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class AssetStorage
{
    public function uploadUrl(Asset $asset): array
    {
        try {
            if ($this->isLocal($asset)) {
                return [
                    'url' => URL::temporarySignedRoute('assets.upload', $asset->upload_expires_at, ['uploadAsset' => $asset->id]),
                    'headers' => ['Content-Type' => $asset->mime_type],
                    'expires_at' => $asset->upload_expires_at,
                ];
            }
            $result = Storage::disk($asset->disk)->temporaryUploadUrl($asset->staging_key, $asset->upload_expires_at, [
                'ContentType' => $asset->mime_type,
                'ContentLength' => $asset->expected_size_bytes,
            ]);
            $headers = ['Content-Type' => $asset->mime_type];
            foreach ($result['headers'] as $name => $values) {
                if (! in_array(strtolower($name), ['host', 'content-length'], true)) {
                    $headers[$name] = implode(', ', (array) $values);
                }
            }

            return ['url' => $result['url'], 'headers' => $headers, 'expires_at' => $asset->upload_expires_at];
        } catch (Throwable) {
            Log::warning('Asset upload signing unavailable.', ['asset_id' => $asset->id]);
            throw new HttpException(503, 'Asset storage is temporarily unavailable.');
        }
    }

    public function accessUrl(Asset $asset): array
    {
        $expiresAt = now()->addMinutes(config('assets.access_minutes'));
        try {
            if ($this->isLocal($asset)) {
                return [
                    'url' => URL::temporarySignedRoute('assets.download', $expiresAt, ['uploadAsset' => $asset->id]),
                    'expires_at' => $expiresAt,
                ];
            }
            $url = Storage::disk($asset->disk)->temporaryUrl($asset->object_key, $expiresAt, [
                'ResponseContentType' => $asset->mime_type,
                'ResponseContentDisposition' => $this->disposition($asset),
                'ResponseCacheControl' => 'private, no-store',
            ]);

            return ['url' => $url, 'expires_at' => $expiresAt];
        } catch (Throwable) {
            Log::warning('Asset access signing unavailable.', ['asset_id' => $asset->id]);
            throw new HttpException(503, 'Asset storage is temporarily unavailable.');
        }
    }

    public function isLocal(Asset $asset): bool
    {
        return config('filesystems.disks.'.$asset->disk.'.driver') === 'local';
    }

    public function download(Asset $asset): BinaryFileResponse
    {
        abort_unless($this->isLocal($asset), 404);
        try {
            $disk = Storage::disk($asset->disk);
            $root = realpath($disk->path(''));
            $path = realpath($disk->path($asset->object_key));
            abort_unless($root !== false && $path !== false && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path), 404);

            return response()->file($path, [
                'Content-Type' => $asset->mime_type,
                'Content-Disposition' => $this->disposition($asset),
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'no-referrer',
            ])->setPrivate();
        } catch (PathTraversalDetected) {
            abort(404);
        } catch (HttpException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw new HttpException(503, 'Asset storage is temporarily unavailable.');
        }
    }

    public function disposition(Asset $asset): string
    {
        $mode = in_array($asset->type, [AssetType::Image, AssetType::Video, AssetType::Audio], true) ? 'inline' : 'attachment';
        $name = preg_replace('/[\\\\\/\x00-\x1f\x7f]/u', '_', $asset->original_name);

        return HeaderUtils::makeDisposition($mode, $name, 'download');
    }
}
