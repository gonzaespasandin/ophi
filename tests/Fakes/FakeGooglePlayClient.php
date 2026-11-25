<?php

namespace Tests\Fakes;

use App\Services\GooglePlay\GooglePlayClient;
use Carbon\CarbonImmutable;
use App\Services\GooglePlay\GooglePlayException;
use App\Services\GooglePlay\GooglePlaySubscription;

/** Google Play de mentira: responde lo que cada test le carga. */
class FakeGooglePlayClient implements GooglePlayClient
{
    /** @var array<string, GooglePlaySubscription> */
    public array $subscriptions = [];

    public array $acknowledged = [];

    public function subscription(string $purchaseToken): GooglePlaySubscription
    {
        return $this->subscriptions[$purchaseToken] ?? throw new GooglePlayException('Token desconocido');
    }

    public function acknowledge(string $productId, string $purchaseToken): void
    {
        $this->acknowledged[] = $productId.':'.$purchaseToken;
    }

    /** @var array<int, array{token: string, days: int}> */
    public array $deferred = [];

    public bool $deferFails = false;

    public function defer(string $purchaseToken, int $days): CarbonImmutable
    {
        $current = $this->subscription($purchaseToken);
        if ($this->deferFails || ! $current->expiresAt) {
            throw new GooglePlayException('No se pudo correr el cobro');
        }
        $this->deferred[] = ['token' => $purchaseToken, 'days' => $days];
        $expiresAt = $current->expiresAt->addDays($days);
        $this->subscriptions[$purchaseToken] = new GooglePlaySubscription(
            $current->state, $current->productId, $expiresAt, $current->obfuscatedAccountId, $current->acknowledged,
            $current->offerId, $current->offerTags, $current->basePlanId, $current->etag,
        );

        return $expiresAt;
    }
}
