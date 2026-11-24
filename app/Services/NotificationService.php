<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\User;

/** Los avisos de la campana: se crean acá para que todos tengan la misma forma. */
class NotificationService
{
    public const KINDS = ['anmat_recall', 'ingredients_changed', 'link_request', 'link_accepted', 'link_rejected', 'referral_reward'];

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
        $notification->users()->syncWithoutDetaching((array) $userIds);

        return $notification;
    }

    public function unreadCount(User $user): int
    {
        return $user->appNotifications()->wherePivot('is_read', false)->wherePivot('is_archived', false)->count();
    }
}
