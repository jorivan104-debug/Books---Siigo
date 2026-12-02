<?php

namespace App\Exceptions;

/**
 * Siigo no respondió (timeout / error de red / 502-504) al crear la factura.
 * La factura pudo haberse creado, así que no se debe reintentar a ciegas.
 */
class SiigoInvoiceOutcomeUnknownException extends ExternalApiException
{
}
