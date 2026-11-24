<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\OfflineCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/** Los más escaneados, para escanear sin conexión (premium). */
class OfflineCatalogController extends Controller
{
    public function show(OfflineCatalogService $catalog): JsonResponse
    {
        $user = User::with('subscription')->find(Auth::id());
        if (! $user->isPremium()) {
            return response()->json(['message' => 'El modo sin conexión es parte de premium'], 403);
        }

        return response()->json($catalog->snapshot());
    }
}
