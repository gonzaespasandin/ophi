<?php

namespace App\Services\GooglePlay;

use RuntimeException;

/** La compra existe pero no habilita premium para esta cuenta. */
class PurchaseRejectedException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}
