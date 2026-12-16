<?php

namespace App\Http\Controllers;

use App\Services\ProductFileFormats;
use Illuminate\Http\JsonResponse;

class UploadRulesController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => [
            'product' => ProductFileFormats::all(),
            'standalone' => config('assets.formats'),
        ]])->header('Cache-Control', 'private, no-store');
    }
}
