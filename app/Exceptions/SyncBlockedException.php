<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Un intento anterior quedó en estado incierto: hay que verificar en Siigo
 * antes de permitir un nuevo intento (ver `php artisan sync:reset`).
 */
class SyncBlockedException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $blockingLogId = null)
    {
        parent::__construct($message);
    }
}
