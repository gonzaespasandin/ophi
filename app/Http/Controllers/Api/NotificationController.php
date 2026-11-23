<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/** Avisos para el usuario (por ahora, retiros de ANMAT de productos que escaneó). */
class NotificationController extends Controller
{
    public function index(): JsonResponse
    {
        $notifications = Auth::user()->appNotifications()
            ->with(['product.brand', 'recall'])
            ->wherePivot('is_archived', false)
            ->orderByDesc('notifications.id')
            ->limit(30)
            ->get();

        return response()->json($notifications->map(fn ($notification) => [
            'id' => $notification->id,
            'kind' => $notification->kind,
            'title' => $notification->title,
            'body' => $notification->body,
            'date' => $notification->date,
            'read' => (bool) $notification->pivot->is_read,
            'product' => $notification->product ? [
                'id' => $notification->product->id,
                'name' => $notification->product->name,
                'brand' => $notification->product->brand?->name,
            ] : null,
            'recall' => $notification->recall?->toPublicArray(),
        ])->values());
    }

    public function dismiss(int $id): JsonResponse
    {
        Auth::user()->appNotifications()->updateExistingPivot($id, ['is_read' => true, 'is_archived' => true]);

        return response()->json(['message' => 'Aviso descartado']);
    }
}
