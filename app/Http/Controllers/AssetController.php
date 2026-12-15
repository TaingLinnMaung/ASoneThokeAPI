<?php

namespace App\Http\Controllers;

use App\Enums\UploadStatus;
use App\Http\Requests\InitiateAssetRequest;
use App\Http\Resources\OwnedAssetResource;
use App\Models\Asset;
use App\Services\Assets\AssetStorage;
use App\Services\Assets\AssetUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AssetController extends Controller
{
    public function upload(Request $request, Asset $uploadAsset, AssetUploadService $uploads): Response
    {
        $stream = $request->getContent(true);
        try {
            $uploads->receive($uploadAsset, $stream, $request->header('Content-Type', ''));
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return response()->noContent();
    }

    public function download(Asset $uploadAsset, AssetStorage $storage): BinaryFileResponse
    {
        abort_unless($uploadAsset->owner !== null, 404);
        Gate::forUser($uploadAsset->owner)->authorize('view', $uploadAsset);
        abort_unless($uploadAsset->status === UploadStatus::Ready, 409, 'This asset is not ready.');

        return $storage->download($uploadAsset);
    }

    public function initiate(InitiateAssetRequest $request, AssetUploadService $uploads): JsonResponse
    {
        $result = $uploads->initiate($request->user(), $request->validated());

        return response()->json([
            'data' => new OwnedAssetResource($result['asset']), 'upload' => $result['upload'],
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        return OwnedAssetResource::collection($request->user()->assets()->latest()->orderByDesc('id')->paginate(20));
    }

    public function show(Asset $uploadAsset): OwnedAssetResource
    {
        Gate::authorize('view', $uploadAsset);

        return new OwnedAssetResource($uploadAsset);
    }

    public function complete(Asset $uploadAsset, AssetUploadService $uploads): JsonResponse
    {
        Gate::authorize('update', $uploadAsset);
        $asset = $uploads->complete($uploadAsset);

        return (new OwnedAssetResource($asset))->response()->setStatusCode($asset->status === UploadStatus::Ready ? 200 : 202);
    }

    public function access(Asset $uploadAsset, AssetStorage $storage): JsonResponse
    {
        Gate::authorize('view', $uploadAsset);
        abort_unless($uploadAsset->status === UploadStatus::Ready, 409, 'This asset is not ready.');

        return response()->json(['data' => $storage->accessUrl($uploadAsset)])->header('Cache-Control', 'no-store');
    }

    public function destroy(Asset $uploadAsset, AssetUploadService $uploads): JsonResponse
    {
        Gate::authorize('delete', $uploadAsset);

        return (new OwnedAssetResource($uploads->delete($uploadAsset)))->response()->setStatusCode(202);
    }
}
