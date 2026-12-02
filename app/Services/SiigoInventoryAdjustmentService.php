<?php

namespace App\Services;

use App\Exceptions\ExternalApiException;
use App\Exceptions\SiigoInvoiceOutcomeUnknownException;
use Illuminate\Http\Client\ConnectionException;
use InvalidArgumentException;
use Throwable;

/**
 * Entrada de inventario antes de facturar: un comprobante contable
 * (POST /v1/journals) que suma a la bodega configurada las cantidades
 * facturadas de cada producto con control de inventario.
 *
 *   Débito  inventory_account  (una línea por producto, con code/quantity/warehouse)
 *   Crédito counter_account    (una línea por el total)
 */
class SiigoInventoryAdjustmentService
{
    public function __construct(
        private readonly SiigoHttpClient $http,
        private readonly ZohoBooksService $zoho,
        private readonly SiigoInvoiceService $invoices,
    ) {
    }

    public static function isEnabled(): bool
    {
        return (bool) config('siigo.inventory_adjustment.enabled', false);
    }

    public function assertConfigured(): void
    {
        $missing = [];
        if (! SiigoProductService::isPerProductMode()) {
            $missing[] = 'SIIGO_ITEM_MODE=per_product';
        }
        foreach ([
            'SIIGO_ADJUSTMENT_DOCUMENT_ID' => 'siigo.inventory_adjustment.document_id',
            'SIIGO_ADJUSTMENT_INVENTORY_ACCOUNT' => 'siigo.inventory_adjustment.inventory_account',
            'SIIGO_ADJUSTMENT_COUNTER_ACCOUNT' => 'siigo.inventory_adjustment.counter_account',
            'SIIGO_ADJUSTMENT_THIRD_PARTY_ID' => 'siigo.inventory_adjustment.third_party_id',
            'SIIGO_WAREHOUSE_ID' => 'siigo.products.warehouse_id',
        ] as $env => $key) {
            if (trim((string) config($key, '')) === '') {
                $missing[] = $env;
            }
        }

        if ($missing !== []) {
            throw new InvalidArgumentException(
                'El ajuste de inventario (SIIGO_INVENTORY_ADJUSTMENT=true) necesita: '.implode(', ', $missing).'. No se creó nada en Siigo.'
            );
        }
    }

    /**
     * Arma el comprobante. Devuelve null si ninguna línea maneja inventario.
     *
     * @param  array<int, array{code:string, stock_control:bool, zoho_item_id:string}>  $resolved
     * @return array<string, mixed>|null
     */
    public function buildPayload(string $organizationId, array $invoice, array $resolved, string $date): ?array
    {
        $this->assertConfigured();

        $warehouse = (int) config('siigo.products.warehouse_id');
        $thirdParty = ['identification' => (string) config('siigo.inventory_adjustment.third_party_id'), 'branch_office' => 0];
        $inventoryAccount = (string) config('siigo.inventory_adjustment.inventory_account');
        $counterAccount = (string) config('siigo.inventory_adjustment.counter_account');
        $reference = 'Factura Zoho '.($invoice['invoice_number'] ?? $invoice['invoice_id'] ?? '');

        $lineItems = (array) ($invoice['line_items'] ?? []);
        $unitGross = $this->invoices->unitGrossPrices($invoice);

        $items = [];
        $total = 0.0;

        foreach ($lineItems as $index => $line) {
            $product = $resolved[$index] ?? null;
            $quantity = round((float) ($line['quantity'] ?? 0), 2);
            if ($product === null || ! $product['stock_control'] || $quantity <= 0) {
                continue;
            }

            $unitCost = $this->unitCost($organizationId, (array) $line, $product, $unitGross[$index] ?? 0.0);
            $value = round($quantity * $unitCost, 2);
            if ($value <= 0) {
                throw new InvalidArgumentException(
                    'No hay costo para el producto '.$product['code'].' (ni costo de compra en Zoho ni precio de venta). '
                    .'Agrega el costo de compra del artículo en Zoho. No se creó nada en Siigo.'
                );
            }

            $items[] = [
                'account' => ['code' => $inventoryAccount, 'movement' => 'Debit'],
                'customer' => $thirdParty,
                'product' => [
                    'code' => $product['code'],
                    'warehouse' => $warehouse,
                    'quantity' => $quantity,
                ],
                'description' => mb_substr('Entrada inventario '.$product['code'].' - '.$reference, 0, 100),
                'value' => $value,
            ];
            $total += $value;
        }

        if ($items === []) {
            return null;
        }

        $items[] = [
            'account' => ['code' => $counterAccount, 'movement' => 'Credit'],
            'customer' => $thirdParty,
            'description' => mb_substr('Contrapartida entrada inventario - '.$reference, 0, 100),
            'value' => round($total, 2),
        ];

        return [
            'document' => ['id' => (int) config('siigo.inventory_adjustment.document_id')],
            'date' => $date,
            'items' => $items,
            'observations' => 'Entrada de inventario automática por '.$reference.' (Integration Hub)',
        ];
    }

    /**
     * Crea (o reenvía) el comprobante con Idempotency-Key.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(array $payload, string $idempotencyKey): array
    {
        $context = [
            'operation' => 'adjustment',
            'payload' => $payload,
            'idempotency_key' => $idempotencyKey,
            '_hub_build' => SiigoInvoiceService::HUB_BUILD,
        ];

        try {
            $response = $this->http->post('v1/journals', $payload, ['Idempotency-Key' => $idempotencyKey]);
        } catch (Throwable $e) {
            for ($current = $e; $current !== null; $current = $current->getPrevious()) {
                if ($current instanceof ConnectionException) {
                    throw new SiigoInvoiceOutcomeUnknownException(
                        'Sin respuesta de Siigo creando el ajuste de inventario: '.$e->getMessage(),
                        'siigo',
                        null,
                        $context,
                        $e,
                    );
                }
            }

            throw new ExternalApiException(
                'Error creando el ajuste de inventario en Siigo: '.$e->getMessage(),
                'siigo',
                $e instanceof ExternalApiException ? $e->statusCode : null,
                $context,
                $e,
            );
        }

        if (in_array($response->status(), [502, 504], true)) {
            throw new SiigoInvoiceOutcomeUnknownException(
                'Siigo respondió HTTP '.$response->status().' creando el ajuste de inventario; el resultado es incierto.',
                'siigo',
                $response->status(),
                $context,
            );
        }

        $json = $response->json();
        if ($response->failed() || ! is_array($json) || ($json['id'] ?? '') === '') {
            throw new ExternalApiException(
                'Siigo rechazó el ajuste de inventario (no se creó la factura): '.mb_substr((string) $response->body(), 0, 400),
                'siigo',
                $response->status(),
                ['response' => is_array($json) ? $json : $response->body(), '_request' => $payload],
            );
        }

        return $json;
    }

    /**
     * Costo unitario SIN IVA para la entrada.
     */
    private function unitCost(string $organizationId, array $line, array $product, float $unitGross): float
    {
        $divisor = $this->invoices->ivaDivisor();

        if (config('siigo.inventory_adjustment.cost_source') !== 'net_price' && $product['zoho_item_id'] !== '') {
            $item = $this->zoho->getItem($organizationId, $product['zoho_item_id']);
            $purchaseRate = (float) ($item['purchase_rate'] ?? 0);
            if ($purchaseRate > 0) {
                return round($purchaseRate, 2);
            }
        }

        // Precio de venta sin IVA; en obsequios (precio 0), la tarifa comercial.
        $gross = $unitGross > 0 ? $unitGross : (float) ($line['rate'] ?? 0);

        return round($gross / $divisor, 2);
    }
}
