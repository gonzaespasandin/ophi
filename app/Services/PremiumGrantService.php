<?php

namespace App\Services;

use App\Models\PremiumGrant;
use App\Models\User;

/**
 * El premium de regalo. Un regalo queda pendiente mientras la cuenta ya tenga
 * premium pago y arranca recién cuando no lo tiene: así no se desperdicia.
 * Los pendientes se activan de a uno, al consultar si la cuenta es premium.
 */
class PremiumGrantService
{
    public function give(User $user, int $days, string $reason, ?int $referralId = null): PremiumGrant
    {
        return PremiumGrant::create(['user_id' => $user->id, 'days' => $days, 'reason' => $reason, 'referral_id' => $referralId]);
    }

    /** El regalo vigente; si no hay y queda uno pendiente, lo arranca ahora. */
    public function active(User $user, bool $paidPremium): ?PremiumGrant
    {
        $now = now();
        $current = PremiumGrant::where('user_id', $user->id)
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>', $now)
            ->orderBy('ends_at', 'desc')
            ->first();

        if ($current || $paidPremium) {
            return $current;
        }

        $pending = PremiumGrant::where('user_id', $user->id)->whereNull('starts_at')->orderBy('id')->first();
        $pending?->update(['starts_at' => $now, 'ends_at' => $now->copy()->addDays($pending->days)]);

        return $pending;
    }

    /** Días de regalo que todavía no arrancaron. */
    public function pendingDays(User $user): int
    {
        return (int) PremiumGrant::where('user_id', $user->id)->whereNull('starts_at')->sum('days');
    }
}
