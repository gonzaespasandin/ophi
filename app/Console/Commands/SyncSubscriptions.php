<?php

namespace App\Console\Commands;

use App\Services\ReferralService;
use App\Services\SubscriptionExpiryService;
use Illuminate\Console\Command;

/** Renovaciones de Google Play y vencimientos de premium. */
class SyncSubscriptions extends Command
{
    protected $signature = 'subscriptions:sync';

    protected $description = 'Renueva con Google Play las suscripciones que vencen y pasa a gratis las vencidas';

    public function handle(SubscriptionExpiryService $expiry, ReferralService $referrals): int
    {
        $counts = $expiry->runDue();
        // Meses de referidos de quienes pagan: se aplican corriendo el cobro (intercalados en el plan mensual).
        $months = $referrals->applyAllPending();
        $this->info("Renovadas: {$counts['renewed']} · vencidas: {$counts['expired']} · sin cambios: {$counts['unchanged']} · meses de referidos aplicados: {$months}");

        return self::SUCCESS;
    }
}
