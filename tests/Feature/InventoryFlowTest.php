<?php

namespace Tests\Feature;

use App\Models\IntegrationLog;
use App\Models\SiigoProduct;
use App\Services\SiigoAuthService;
use App\Services\SiigoProductService;
use App\Services\ZohoBooksService;
use App\Services\ZohoToSiigoInvoiceSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class InventoryFlowTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = 'org-1';

    /** @var array<string, array<string, mixed>> productos que "existen" en Siigo, por código */
    private array $siigoProducts = [];

    /** @var list<array{path:string, body:array, key:string}> */
    private array $posts = [];

    /** @var array<string, callable> respuesta por endpoint POST */
    private array $responders = [];

    private array $lineItems = [];
    private array $zohoItems = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('siigo.api_base_url', 'https://siigo.test');
        config()->set('siigo.tax_id_iva_19', 123);
        config()->set('siigo.default_product_code', '');
        config()->set('siigo.iva_rate', '0.19');
        config()->set('siigo.document_id', 1);
        config()->set('siigo.seller_id', 2);
        config()->set('siigo.payment_id', 3);
        config()->set('siigo.products.mode', 'per_product');
        config()->set('siigo.products.account_group_id', 77);
        config()->set('siigo.products.warehouse_id', 5);
        config()->set('siigo.inventory_adjustment.enabled', true);
        config()->set('siigo.inventory_adjustment.document_id', 40);
        config()->set('siigo.inventory_adjustment.inventory_account', '14350101');
        config()->set('siigo.inventory_adjustment.counter_account', '41750501');
        config()->set('siigo.inventory_adjustment.third_party_id', '900123456');
        config()->set('siigo.inventory_adjustment.cost_source', 'purchase_rate');

        $this->lineItems = [
            ['item_id' => '111', 'sku' => 'CAM-01', 'name' => 'Camisa', 'product_type' => 'goods', 'quantity' => 2, 'rate' => 119000, 'item_total' => 238000],
            ['item_id' => '222', 'sku' => '', 'name' => 'Arreglo', 'product_type' => 'service', 'quantity' => 1, 'rate' => 11900, 'item_total' => 11900],
        ];
        $this->zohoItems = ['111' => ['purchase_rate' => 40000], '222' => []];

        $auth = Mockery::mock(SiigoAuthService::class);
        $auth->shouldReceive('getToken')->andReturn('token');
        $auth->shouldReceive('partnerId')->andReturn('integrationHub');
        $auth->shouldReceive('clearAccessTokenCache');
        $this->app->instance(SiigoAuthService::class, $auth);

        $zoho = Mockery::mock(ZohoBooksService::class);
        $zoho->shouldReceive('getInvoice')->andReturnUsing(fn ($org, $inv) => [
            'invoice_id' => $inv,
            'invoice_number' => 'INV-'.$inv,
            'customer_id' => 'c-1',
            'line_items' => $this->lineItems,
        ]);
        $zoho->shouldReceive('getContact')->andReturn([
            'contact_type' => 'individual',
            'cf_tipo_de_identificaci_n' => 'CC',
            'cf_n_mero_de_identificaci_n' => '123456789',
        ]);
        $zoho->shouldReceive('getItem')->andReturnUsing(fn ($org, $id) => $this->zohoItems[$id] ?? []);
        $zoho->shouldReceive('listItems')->andReturnUsing(fn ($org, $page) => [
            'items' => $page === 1
                ? [['item_id' => '111', 'sku' => 'CAM-01', 'name' => 'Camisa', 'product_type' => 'goods']]
                : [['item_id' => '333', 'sku' => 'PAN-02', 'name' => 'Pantalón', 'product_type' => 'goods']],
            'has_more' => $page === 1,
        ]);
        $zoho->shouldReceive('findCustomFieldId')->andReturn('999');
        $zoho->shouldReceive('updateInvoiceCustomField')->andReturn([]);
        $this->app->instance(ZohoBooksService::class, $zoho);

        $this->responders = [
            'v1/products' => function (array $body) {
                $this->siigoProducts[$body['code']] = $body + ['id' => 'P-'.$body['code']];

                return Http::response(['id' => 'P-'.$body['code']] + $body, 201);
            },
            'v1/journals' => fn () => Http::response(['id' => 'J-1', 'name' => 'CC-1-1'], 201),
            'v1/invoices' => fn () => Http::response(['id' => 'S-1']),
        ];

        Http::fake(function (Request $request) {
            $path = ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/');

            if ($request->method() === 'GET' && $path === 'v1/customers') {
                return Http::response(['results' => []]);
            }
            if ($request->method() === 'GET' && $path === 'v1/products') {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $found = $this->siigoProducts[$query['code'] ?? ''] ?? null;

                return Http::response(['results' => $found ? [$found] : []]);
            }
            if ($request->method() === 'POST' && isset($this->responders[$path])) {
                $this->posts[] = [
                    'path' => $path,
                    'body' => $request->data(),
                    'key' => $request->header('Idempotency-Key')[0] ?? '',
                ];

                return ($this->responders[$path])($request->data());
            }

            return Http::response([], 404);
        });
    }

    private function sync(string $invoiceId = 'inv-1'): array
    {
        return app(ZohoToSiigoInvoiceSyncService::class)->sync(self::ORG, $invoiceId);
    }

    /** @return list<array{path:string, body:array, key:string}> */
    private function postsTo(string $path): array
    {
        return array_values(array_filter($this->posts, fn ($p) => $p['path'] === $path));
    }

    public function test_creates_each_article_as_product_with_inventory_control(): void
    {
        $result = $this->sync();

        $this->assertTrue($result['success'], $result['message']);
        $created = $this->postsTo('v1/products');
        $this->assertCount(2, $created);

        $this->assertSame('CAM01', $created[0]['body']['code']);
        $this->assertSame(77, $created[0]['body']['account_group']);
        $this->assertTrue($created[0]['body']['stock_control']);
        $this->assertSame('Product', $created[0]['body']['type']);
        $this->assertSame([['id' => 123]], $created[0]['body']['taxes']);

        // Servicio sin SKU: código Z + item_id, sin control de inventario.
        $this->assertSame('Z222', $created[1]['body']['code']);
        $this->assertSame('Service', $created[1]['body']['type']);
        $this->assertFalse($created[1]['body']['stock_control']);

        $this->assertSame(2, SiigoProduct::count());
    }

    public function test_invoice_uses_each_product_code_and_main_warehouse(): void
    {
        $this->sync();

        $items = $this->postsTo('v1/invoices')[0]['body']['items'];
        $this->assertSame('CAM01', $items[0]['code']);
        $this->assertSame('Camisa', $items[0]['description']);
        $this->assertSame(5, $items[0]['warehouse']);
        $this->assertSame('Z222', $items[1]['code']);
        $this->assertArrayNotHasKey('warehouse', $items[1], 'Los servicios no salen de bodega');
    }

    public function test_existing_products_are_reused_without_creating(): void
    {
        $this->siigoProducts['CAM01'] = ['id' => 'P-EXIST', 'code' => 'CAM01', 'stock_control' => true];

        $this->sync();
        $this->assertSame(['Z222'], array_map(fn ($p) => $p['body']['code'], $this->postsTo('v1/products')));

        // Segunda factura: ya están en la tabla local, no se consulta ni se crea nada.
        $this->sync('inv-2');
        $this->assertCount(1, $this->postsTo('v1/products'));
        $this->assertSame('P-EXIST', SiigoProduct::where('siigo_code', 'CAM01')->first()->siigo_product_id);
    }

    public function test_adjustment_adds_invoiced_quantities_before_the_invoice(): void
    {
        $result = $this->sync();

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('J-1', $result['siigo_adjustment_id']);

        $paths = array_column($this->posts, 'path');
        $this->assertLessThan(array_search('v1/invoices', $paths), array_search('v1/journals', $paths), 'El ajuste va antes de la factura');

        $journal = $this->postsTo('v1/journals')[0]['body'];
        $this->assertSame(40, $journal['document']['id']);
        $this->assertCount(2, $journal['items'], 'Una línea por producto con inventario + contrapartida (el servicio no entra)');

        [$debit, $credit] = $journal['items'];
        $this->assertSame(['code' => '14350101', 'movement' => 'Debit'], $debit['account']);
        $this->assertEquals(['code' => 'CAM01', 'warehouse' => 5, 'quantity' => 2], $debit['product']);
        $this->assertSame('900123456', $debit['customer']['identification']);
        $this->assertEquals(80000, $debit['value'], 'Costo de compra de Zoho × cantidad');
        $this->assertSame(['code' => '41750501', 'movement' => 'Credit'], $credit['account']);
        $this->assertEquals($debit['value'], $credit['value'], 'Débitos = créditos');
        $this->assertSame('J-1', IntegrationLog::latest('id')->first()->siigo_adjustment_id);
    }

    public function test_cost_falls_back_to_net_sale_price_without_purchase_rate(): void
    {
        $this->zohoItems['111'] = [];

        $this->sync();

        $debit = $this->postsTo('v1/journals')[0]['body']['items'][0];
        $this->assertEquals(200000, $debit['value'], '2 × (119.000 / 1,19)');
    }

    public function test_failed_invoice_retry_does_not_repeat_the_adjustment(): void
    {
        $this->responders['v1/invoices'] = fn () => Http::response(['Errors' => [['Code' => 'invalid_customer', 'Message' => 'x']]], 400);
        $first = $this->sync();
        $this->assertFalse($first['success']);

        $this->responders['v1/invoices'] = fn () => Http::response(['id' => 'S-1']);
        $second = $this->sync();

        $this->assertTrue($second['success'], $second['message']);
        $this->assertCount(1, $this->postsTo('v1/journals'), 'Un solo ajuste por factura');
        $this->assertSame('J-1', $second['siigo_adjustment_id']);
    }

    public function test_adjustment_timeout_is_replayed_with_same_key(): void
    {
        $this->responders['v1/journals'] = fn () => throw new ConnectionException('timed out');
        $first = $this->sync();
        $this->assertSame('unknown_outcome', $first['details']['reason']);
        $this->assertStringContainsString('ajuste de inventario', $first['message']);
        $this->assertCount(0, $this->postsTo('v1/invoices'));

        $this->responders['v1/journals'] = fn () => Http::response(['id' => 'J-1'], 201);
        $second = $this->sync();

        $this->assertTrue($second['success'], $second['message']);
        $journals = $this->postsTo('v1/journals');
        $this->assertCount(2, $journals);
        $this->assertSame($journals[0]['key'], $journals[1]['key']);
        $this->assertSame(json_encode($journals[0]['body']), json_encode($journals[1]['body']), 'Mismo payload');
        $this->assertCount(1, $this->postsTo('v1/invoices'));
    }

    public function test_missing_adjustment_config_stops_before_touching_siigo(): void
    {
        config()->set('siigo.inventory_adjustment.counter_account', '');

        $result = $this->sync();

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('SIIGO_ADJUSTMENT_COUNTER_ACCOUNT', $result['message']);
        $this->assertSame([], $this->posts);
    }

    public function test_line_without_zoho_article_is_rejected_unless_fallback_code(): void
    {
        $this->lineItems[] = ['name' => 'Línea libre', 'quantity' => 1, 'rate' => 1190, 'item_total' => 1190];

        $result = $this->sync();
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no está asociada a un artículo de Zoho', $result['message']);

        config()->set('siigo.default_product_code', 'GEN1');
        $ok = $this->sync('inv-3');
        $this->assertTrue($ok['success'], $ok['message']);
        $this->assertSame('GEN1', $this->postsTo('v1/invoices')[0]['body']['items'][2]['code']);
    }

    public function test_reset_keeps_adjustment_unless_requested(): void
    {
        $this->sync();
        $this->artisan('sync:reset', ['organization_id' => self::ORG, 'invoice_id' => 'inv-1', '--force' => true])->assertSuccessful();
        $this->sync();
        $this->assertCount(1, $this->postsTo('v1/journals'));
        $this->assertCount(2, $this->postsTo('v1/invoices'));

        $this->artisan('sync:reset', ['organization_id' => self::ORG, 'invoice_id' => 'inv-1', '--force' => true, '--adjustment' => true])->assertSuccessful();
        $this->sync();
        $this->assertCount(2, $this->postsTo('v1/journals'));
    }

    public function test_sync_products_command_creates_all_zoho_articles(): void
    {
        $this->artisan('siigo:sync-products', ['organization_id' => self::ORG, '--dry-run' => true])->assertSuccessful();
        $this->assertSame([], $this->posts, 'dry-run no crea nada');

        $this->artisan('siigo:sync-products', ['organization_id' => self::ORG])->assertSuccessful();
        $this->assertSame(['CAM01', 'PAN02'], array_map(fn ($p) => $p['body']['code'], $this->postsTo('v1/products')));
        $this->assertSame(2, SiigoProduct::count());
    }

    public function test_code_sanitization(): void
    {
        $service = app(SiigoProductService::class);

        $this->assertSame('AB12x', $service->buildCode(['sku' => 'AB-12 x'], '9'));
        $this->assertSame('Z123', $service->buildCode(['sku' => '--'], '123'));
        $this->assertSame('Z456', $service->buildCode(['sku' => str_repeat('A', 31)], '456'));
    }

    public function test_single_mode_keeps_previous_behaviour(): void
    {
        config()->set('siigo.products.mode', 'single');
        config()->set('siigo.inventory_adjustment.enabled', false);
        config()->set('siigo.default_product_code', '41');

        $this->assertTrue($this->sync()['success']);
        $this->assertSame([], $this->postsTo('v1/products'));
        $this->assertSame([], $this->postsTo('v1/journals'));
        $this->assertSame(['41', '41'], array_column($this->postsTo('v1/invoices')[0]['body']['items'], 'code'));
    }
}
