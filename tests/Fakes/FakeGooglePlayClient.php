<?php

namespace Tests\Fakes;

use App\Services\GooglePlay\GooglePlayClient;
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
}
