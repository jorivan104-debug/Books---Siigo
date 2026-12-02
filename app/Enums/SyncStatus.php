<?php

namespace App\Enums;

enum SyncStatus: string
{
    case Pending = 'pending';
    case Success = 'success';
    case Failed = 'failed';
    case Skipped = 'skipped';
    // Siigo no respondió al crear la factura: pudo haberla creado o no.
    case Unknown = 'unknown';
    // Bloqueo levantado manualmente con `php artisan sync:reset`.
    case Reset = 'reset';
}
