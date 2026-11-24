<?php

namespace App\Console\Commands;

use App\Services\SubscriptionExpiryService;
use Illuminate\Console\Command;

/** Renovaciones de Google Play y vencimientos de premium. */
class SyncSubscriptions extends Command
{
    protected $signature = 'subscriptions:sync';

    protected $description = 'Renueva con Google Play las suscripciones que vencen y pasa a gratis las vencidas';

    public function handle(SubscriptionExpiryService $expiry): int
    {
        $counts = $expiry->runDue();
        $this->info("Renovadas: {$counts['renewed']} · vencidas: {$counts['expired']} · sin cambios: {$counts['unchanged']}");

        return self::SUCCESS;
    }
}
