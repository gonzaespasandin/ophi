<?php

namespace App\Services;

use RuntimeException;

/** Por qué no se puede vincular, con el mensaje para la persona (402: hace falta premium). */
class FamilyLinkException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
