<?php

namespace App\Services;

use App\Enums\AssetKind;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

final class ProductFileFormats
{
    /** @return array<string, array{type:string, extensions:list<string>, max_bytes:int}> */
    public static function all(): array
    {
        $formats = [];
        $postMax = ini_parse_quantity(ini_get('post_max_size'));
        // Reserve space for the multipart boundary, filename and form fields.
        $bodyLimit = $postMax > 0 ? max(0, $postMax - 65536) : PHP_INT_MAX;
        $fileLimit = min(UploadedFile::getMaxFilesize(), $bodyLimit);
        foreach (config('assets.formats') as $mime => $format) {
            $limit = match ($mime) {
                'application/pdf' => 'file',
                'image/jpeg', 'image/png', 'image/webp' => 'image',
                'audio/mpeg' => 'audio',
                'application/zip' => 'archive',
                'video/mp4' => 'video',
                default => null,
            };
            if ($limit !== null) {
                $format['max_bytes'] = min($fileLimit, config("marketplace.{$limit}_max_bytes"));
                $formats[$mime] = $format;
            }
        }

        return $formats;
    }

    public static function matches(string $path, string $mime, AssetKind $kind): bool
    {
        $format = self::all()[$mime] ?? null;
        if (! $format || ($kind === AssetKind::Video) !== ($format['type'] === 'video')) {
            return false;
        }
        if ((new \finfo(FILEINFO_MIME_TYPE))->file($path) !== $mime) {
            return false;
        }

        return $format['type'] !== 'image' || (@getimagesize($path)['mime'] ?? null) === $mime;
    }

    public static function validate(UploadedFile $file, AssetKind $kind): string
    {
        $extension = strtolower($file->getClientOriginalExtension());
        foreach (self::all() as $mime => $format) {
            if (! in_array($extension, $format['extensions'], true)) {
                continue;
            }
            if ($file->getSize() < 1 || $file->getSize() > $format['max_bytes']) {
                throw ValidationException::withMessages(['file' => 'The file is empty or exceeds the size limit for this format.']);
            }
            if (! self::matches($file->getRealPath(), $mime, $kind)) {
                throw ValidationException::withMessages(['file' => 'File contents do not match the selected format.']);
            }

            return $mime;
        }

        throw ValidationException::withMessages(['file' => 'Unsupported product file extension.']);
    }
}
