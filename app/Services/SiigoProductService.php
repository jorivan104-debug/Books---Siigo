<?php

namespace App\Services;

use App\Exceptions\ExternalApiException;
use App\Models\SiigoProduct;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use Throwable;

/**
 * Garantiza que cada artículo de Zoho exista como producto en Siigo.
 *
 * - Busca primero en la tabla local siigo_products (organización + item_id de Zoho).
 * - Si no está, busca en Siigo por código y, si tampoco existe, lo crea con
 *   control de inventario, la clasificación de inventario configurada e IVA.
 */
class SiigoProductService
{
    public function __construct(private readonly SiigoHttpClient $http)
    {
    }

    public static function isPerProductMode(): bool
    {
        return config('siigo.products.mode') === 'per_product';
    }

    /**
     * Resuelve el producto Siigo de cada línea de la factura (mismo índice).
     *
     * @param  array<int, array<string, mixed>>  $lineItems
     * @return array<int, array{code:string, stock_control:bool, zoho_item_id:string}>
     */
    public function resolveLines(string $organizationId, array $lineItems): array
    {
        $resolved = [];
        foreach ($lineItems as $index => $line) {
            $resolved[$index] = $this->resolveLine($organizationId, (array) $line);
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $line  línea de factura o artículo de Zoho (item_id, sku, name, product_type)
     * @return array{code:string, stock_control:bool, zoho_item_id:string}
     */
    public function resolveLine(string $organizationId, array $line): array
    {
        $itemId = trim((string) ($line['item_id'] ?? ''));
        if ($itemId === '') {
            // Línea escrita a mano en Zoho, sin artículo del catálogo.
            $fallback = trim((string) config('siigo.default_product_code', ''));
            if ($fallback !== '') {
                return ['code' => $fallback, 'stock_control' => false, 'zoho_item_id' => ''];
            }

            $name = (string) ($line['name'] ?? $line['description'] ?? '');
            throw new InvalidArgumentException(
                'La línea "'.$name.'" no está asociada a un artículo de Zoho, así que no se puede crear en el inventario de Siigo. '
                .'Selecciona el artículo del catálogo en la factura o define SIIGO_DEFAULT_PRODUCT_CODE como respaldo.'
            );
        }

        $mapped = SiigoProduct::query()
            ->where('organization_id', $organizationId)
            ->where('zoho_item_id', $itemId)
            ->first();
        if ($mapped !== null) {
            return [
                'code' => $mapped->siigo_code,
                'stock_control' => $mapped->stock_control,
                'zoho_item_id' => $itemId,
            ];
        }

        $isService = strtolower((string) ($line['product_type'] ?? '')) === 'service';
        $code = $this->buildCode($line, $itemId);

        $existing = $this->findByCode($code);
        if ($existing === null) {
            $existing = $this->create($code, $line, $isService);
        }

        $stockControl = (bool) ($existing['stock_control'] ?? ! $isService);

        SiigoProduct::query()->updateOrCreate(
            ['organization_id' => $organizationId, 'zoho_item_id' => $itemId],
            [
                'zoho_sku' => $this->nullableString($line['sku'] ?? null),
                'siigo_code' => $code,
                'siigo_product_id' => $this->nullableString($existing['id'] ?? null),
                'name' => mb_substr((string) ($line['name'] ?? $code), 0, 100),
                'stock_control' => $stockControl,
            ],
        );

        return ['code' => $code, 'stock_control' => $stockControl, 'zoho_item_id' => $itemId];
    }

    /**
     * Código Siigo: alfanumérico, sin espacios, máx. 30. Se usa el SKU de Zoho
     * limpio; si no hay SKU (o queda vacío), "Z" + item_id.
     */
    public function buildCode(array $line, string $itemId): string
    {
        $sku = preg_replace('/[^A-Za-z0-9]/', '', (string) ($line['sku'] ?? '')) ?? '';
        if ($sku !== '' && strlen($sku) <= 30) {
            return $sku;
        }

        $fromId = 'Z'.(preg_replace('/[^A-Za-z0-9]/', '', $itemId) ?? '');

        return substr($fromId, 0, 30);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByCode(string $code): ?array
    {
        $response = $this->request(
            fn () => $this->http->get('v1/products', ['code' => $code]),
            "No se pudo consultar el producto {$code} en Siigo.",
        );

        $body = $response->json() ?? [];
        $results = $body['results'] ?? (isset($body['code']) ? [$body] : []);
        foreach ((array) $results as $row) {
            if (is_array($row) && strcasecmp((string) ($row['code'] ?? ''), $code) === 0) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function create(string $code, array $line, bool $isService): array
    {
        $accountGroup = (int) config('siigo.products.account_group_id');
        if ($accountGroup <= 0) {
            throw new InvalidArgumentException(
                'SIIGO_ACCOUNT_GROUP_ID es obligatorio para crear productos en Siigo (clasificación de inventario). Búscalo en /setup → Siigo.'
            );
        }

        $taxId = (int) config('siigo.tax_id_iva_19');
        $name = trim((string) ($line['name'] ?? '')) ?: $code;

        $payload = array_filter([
            'code' => $code,
            'name' => mb_substr($name, 0, 100),
            'account_group' => $accountGroup,
            'type' => $isService ? 'Service' : 'Product',
            'stock_control' => ! $isService,
            'active' => true,
            'tax_classification' => 'Taxed',
            'tax_included' => false,
            'taxes' => $taxId > 0 ? [['id' => $taxId]] : null,
            'unit' => (string) config('siigo.products.unit', '94'),
            'reference' => $this->nullableString(mb_substr((string) ($line['sku'] ?? ''), 0, 80)),
            'description' => $this->nullableString(mb_substr((string) ($line['description'] ?? ''), 0, 2500)),
        ], fn ($value) => $value !== null);

        $response = $this->request(
            fn () => $this->http->post('v1/products', $payload),
            "No se pudo crear el producto {$code} en Siigo.",
            allowFailure: true,
        );

        if ($response->successful()) {
            return (array) ($response->json() ?? []) + ['stock_control' => ! $isService];
        }

        // Carrera: otra factura lo creó entre la búsqueda y la creación.
        $again = $this->findByCode($code);
        if ($again !== null) {
            return $again;
        }

        throw new ExternalApiException(
            "Siigo rechazó la creación del producto {$code}: ".mb_substr((string) $response->body(), 0, 300),
            'siigo',
            $response->status(),
            ['request' => $payload, 'response' => $response->json() ?? $response->body()],
        );
    }

    /**
     * @param  callable(): Response  $call
     */
    private function request(callable $call, string $message, bool $allowFailure = false): Response
    {
        try {
            $response = $call();
        } catch (ExternalApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new ExternalApiException($message.' '.$e->getMessage(), 'siigo', null, [], $e);
        }

        if (! $allowFailure && $response->failed() && $response->status() !== 404) {
            throw new ExternalApiException(
                $message,
                'siigo',
                $response->status(),
                is_array($response->json()) ? $response->json() : ['raw' => $response->body()],
            );
        }

        return $response;
    }

    private function nullableString(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
