<?php

namespace App\Http\Controllers;

use App\Models\ProductAsset;
use App\Models\User;
use App\Policies\ProductAssetPolicy;
use App\Services\ProductFileFormats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class AssetAccessController extends Controller
{
    public function store(Request $request, ProductAsset $asset, ProductAssetPolicy $policy): JsonResponse
    {
        $hasBearerToken = $request->bearerToken() !== null;
        $user = Auth::guard('api')->user();
        abort_if($hasBearerToken && $user === null, 401);
        abort_unless($policy->view($user, $asset), 403, 'Content access is not permitted.');
        $expires = now()->addMinutes(config('marketplace.url_lifetime_minutes'));

        $parameters = ['asset' => $asset->id, 'viewer' => $user?->id ?? 0];

        return response()->json([
            'url' => URL::temporarySignedRoute('assets.deliver', $expires, $parameters),
            'download_url' => URL::temporarySignedRoute('assets.deliver', $expires, $parameters + ['download' => 1]),
            'expires_at' => $expires->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, ProductAsset $asset, ProductAssetPolicy $policy): BinaryFileResponse
    {
        $viewer = $request->query('viewer');
        abort_unless(is_string($viewer) && ctype_digit($viewer), 403);
        $user = $viewer === '0' ? null : User::find($viewer);
        abort_if($viewer !== '0' && $user === null, 403);
        abort_unless($policy->view($user, $asset), 403, 'Content access is not permitted.');
        $disk = Storage::disk($asset->storage_disk);
        abort_unless($disk->exists($asset->storage_key), 404);
        $format = ProductFileFormats::all()[$asset->mime_type] ?? null;
        abort_unless($format, 404);
        $extension = pathinfo($asset->storage_key, PATHINFO_EXTENSION);
        if (! in_array($extension, $format['extensions'], true)) {
            $extension = $format['extensions'][0];
        }
        $inline = ! $request->boolean('download') && in_array($format['type'], ['video', 'audio', 'image'], true);
        $response = response()->file($disk->path($asset->storage_key), [
            'Content-Type' => $asset->mime_type, 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer',
        ]);
        $response->setContentDisposition($inline
            ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'asset-'.$asset->id.'.'.$extension);

        return $response;
    }
}
