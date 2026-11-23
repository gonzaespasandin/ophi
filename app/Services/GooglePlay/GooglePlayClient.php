<?php

namespace App\Services\GooglePlay;

/** La Android Publisher API, reducida a lo que usa ophi. */
interface GooglePlayClient
{
    /** @throws GooglePlayException si Google no reconoce el token o no responde. */
    public function subscription(string $purchaseToken): GooglePlaySubscription;

    /** Sin reconocimiento, Google reembolsa la compra a los 3 días. */
    public function acknowledge(string $productId, string $purchaseToken): void;
}
