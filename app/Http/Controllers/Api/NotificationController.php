<?php

namespace App\Http\Controllers\Api;

use App\Models\FamilyLinkRequest;
use App\Services\NotificationService;
use Illuminate\Http\Request;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** La campana: retiros de ANMAT, cambios en favoritos, solicitudes de vínculo y regalos. */
class NotificationController extends Controller
{
    /** Los avisos más nuevos; con ?after_id=N, solo los posteriores (la revisión en segundo plano). */
    public function index(Request $request): JsonResponse
    {
        $notifications = Auth::user()->appNotifications()
            ->with(['product.brand', 'recall'])
            ->wherePivot('is_archived', false)
            ->when($request->filled('after_id'), fn ($query) => $query->where('notifications.id', '>', (int) $request->query('after_id')))
            ->orderByDesc('notifications.id')
            ->limit(50)
            ->get();
        $linkRequests = FamilyLinkRequest::whereIn('id', $notifications->where('kind', 'link_request')->pluck('data.request_id')->filter())
            ->pluck('status', 'id');

        return response()->json($notifications->map(fn ($notification) => [
            'id' => $notification->id,
            'kind' => $notification->kind,
            'title' => $notification->title,
            'body' => $notification->body,
            'date' => $notification->date,
            'read' => (bool) $notification->pivot->is_read,
            'data' => $notification->data,
            // Una solicitud ya respondida no vuelve a ofrecer aceptar o rechazar.
            'request_status' => $notification->kind === 'link_request' ? ($linkRequests[$notification->data['request_id'] ?? 0] ?? null) : null,
            'product' => $notification->product ? [
                'id' => $notification->product->id,
                'name' => $notification->product->name,
                'brand' => $notification->product->brand?->name,
            ] : null,
            'recall' => $notification->recall?->toPublicArray(),
        ])->values());
    }

    /** Para el número de la campana. */
    public function unread(NotificationService $notifications): JsonResponse
    {
        return response()->json(['count' => $notifications->unreadCount(Auth::user())]);
    }

    public function readAll(): JsonResponse
    {
        DB::table('user_notification')->where('user_id', Auth::id())->where('is_read', false)->update(['is_read' => true]);

        return response()->json(['message' => 'Avisos leídos']);
    }

    public function dismiss(int $id): JsonResponse
    {
        Auth::user()->appNotifications()->updateExistingPivot($id, ['is_read' => true, 'is_archived' => true]);

        return response()->json(['message' => 'Aviso descartado']);
    }
}
