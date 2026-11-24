<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;
use App\Services\Push\PushService;

/** Los avisos de la campana: se crean acá para que todos tengan la misma forma. */
class NotificationService
{
    public const KINDS = ['anmat_recall', 'ingredients_changed', 'link_request', 'link_accepted', 'link_rejected', 'referral_reward', 'family_left'];

    public function __construct(private readonly PushService $push) {}

    /** @param array<int, int>|int $userIds */
    public function send(array|int $userIds, string $kind, string $title, string $body, array $data = [], ?int $productId = null): Notification
    {
        $notification = Notification::create([
            'kind' => $kind,
            'product_id' => $productId,
            'title' => $title,
            'body' => $body,
            'data' => $data ?: null,
            'date' => now(),
        ]);
        $this->deliver($notification, (array) $userIds);

        return $notification;
    }

    /**
     * Suma el aviso a la campana de esas cuentas y lo manda a sus teléfonos
     * (solo a quienes no lo tenían ya). Devuelve a cuántas se sumó.
     *
     * @param array<int, int> $userIds
     */
    public function deliver(Notification $notification, array $userIds): int
    {
        $ids = array_values(array_unique(array_map('intval', $userIds)));
        $attached = $notification->users()->syncWithoutDetaching($ids)['attached'];
        $this->pushToPhones($notification, array_map('intval', $attached));

        return count($attached);
    }

    /**
     * También al teléfono, con la app cerrada. Para muchos destinatarios (un
     * retiro de ANMAT) va a la cola; para uno solo, después de responder.
     */
    private function pushToPhones(Notification $notification, array $ids): void
    {
        if (! $ids || ! $this->push->enabled()) {
            return;
        }
        $id = $notification->id;
        $job = function () use ($id, $ids) {
            $fresh = Notification::find($id);
            if ($fresh) {
                app(PushService::class)->send($fresh, $ids);
            }
        };
        if (count($ids) > 5 || app()->runningInConsole()) {
            dispatch($job);
        } else {
            dispatch($job)->afterResponse();
        }
    }

    public function unreadCount(User $user): int
    {
        return $user->appNotifications()->wherePivot('is_read', false)->wherePivot('is_archived', false)->count();
    }
}
