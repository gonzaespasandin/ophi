<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** El teléfono avisa su token de Firebase para recibir los avisos con la app cerrada. */
class DeviceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => 'required|string|max:512',
            'platform' => 'nullable|in:android,ios',
        ]);
        // Un token es de un solo teléfono: si antes era de otra cuenta, pasa a esta.
        DeviceToken::updateOrCreate(['token' => $data['token']], ['user_id' => Auth::id(), 'platform' => $data['platform'] ?? 'android']);

        return response()->json(['ok' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|max:512']);
        DeviceToken::where('token', $data['token'])->where('user_id', Auth::id())->delete();

        return response()->json(['ok' => true]);
    }
}
