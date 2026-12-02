<?php

namespace Tests\Feature;

use App\Enums\SyncStatus;
use App\Models\IntegrationLog;
use App\Services\SiigoAuthService;
use App\Services\SiigoCustomerService;
use App\Services\ZohoBooksService;
use App\Services\ZohoToSiigoInvoiceSyncService;
use App\Exceptions\ExternalApiException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class InvoiceSyncSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const ORG = 'org-1';
    private const INVOICE = 'inv-1';

    /** @var list<string> */
    private array $zohoLinksSaved = [];
    private bool $zohoUpdateFails = false;
    private ?string $customFieldId = '999';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('siigo.api_base_url', 'https://siigo.test');
        config()->set('siigo.tax_id_iva_19', 123);
        config()->set('siigo.default_product_code', '41');
        config()->set('siigo.iva_rate', '0.19');
        config()->set('siigo.document_id', 1);
        config()->set('siigo.seller_id', 2);
        config()->set('siigo.payment_id', 3);
        config()->set('siigo.invoice.payment_tolerance', 5);

        $auth = Mockery::mock(SiigoAuthService::class);
        $auth->shouldReceive('getToken')->andReturn('token');
        $auth->shouldReceive('partnerId')->andReturn('integrationHub');
        $auth->shouldReceive('clearAccessTokenCache');
        $this->app->instance(SiigoAuthService::class, $auth);

        $zoho = Mockery::mock(ZohoBooksService::class);
        $zoho->shouldReceive('getInvoice')->andReturn([
            'invoice_id' => self::INVOICE,
            'customer_id' => 'c-1',
            'line_items' => [
                ['sku' => 'A', 'name' => 'Producto', 'quantity' => 1, 'rate' => 119000, 'item_total' => 119000],
            ],
        ]);
        $zoho->shouldReceive('getContact')->andReturn([
            'contact_type' => 'individual',
            'cf_tipo_de_identificaci_n' => 'Cédula de ciudadanía',
            'cf_n_mero_de_identificaci_n' => '123456789',
        ]);
        $zoho->shouldReceive('findCustomFieldId')->andReturnUsing(fn () => $this->customFieldId);
        $zoho->shouldReceive('updateInvoiceCustomField')->andReturnUsing(function ($org, $inv, $cf, $value) {
            if ($this->zohoUpdateFails) {
                throw new ExternalApiException('Zoho caído', 'zoho', 500);
            }
            $this->zohoLinksSaved[] = $value;

            return [];
        });
        $this->app->instance(ZohoBooksService::class, $zoho);
    }

    private function sync(): array
    {
        return app(ZohoToSiigoInvoiceSyncService::class)->sync(self::ORG, self::INVOICE);
    }

    private int $invoicePosts = 0;

    /** @var list<string> */
    private array $idempotencyKeys = [];

    /** @var callable */
    private $invoiceResponder;

    private bool $fakeRegistered = false;

    private function invoicePosts(): int
    {
        return $this->invoicePosts;
    }

    /**
     * Define la respuesta de POST /v1/invoices (se puede cambiar a mitad de la prueba).
     */
    private function fakeSiigo(mixed $invoiceResponse): void
    {
        $this->invoiceResponder = is_callable($invoiceResponse) ? $invoiceResponse : fn () => $invoiceResponse;

        // Laravel ejecuta TODOS los fakes registrados: registrar solo una vez.
        if ($this->fakeRegistered) {
            return;
        }
        $this->fakeRegistered = true;

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/v1/customers')) {
                return Http::response(['results' => []]);
            }
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/v1/invoices')) {
                $this->invoicePosts++;
                $this->idempotencyKeys[] = $request->header('Idempotency-Key')[0] ?? '';

                return ($this->invoiceResponder)();
            }

            return Http::response([], 404);
        });
    }

    public function test_happy_path_creates_invoice_and_saves_link(): void
    {
        $this->fakeSiigo(Http::response(['id' => 'S-1', 'metadata' => ['public_url' => 'https://siigo/S-1']]));

        $result = $this->sync();

        $this->assertTrue($result['success']);
        $this->assertSame(1, $this->invoicePosts());
        $this->assertSame(['https://siigo/S-1'], $this->zohoLinksSaved);
    }

    public function test_zoho_failure_after_siigo_creation_does_not_duplicate_on_retry(): void
    {
        $this->fakeSiigo(Http::response(['id' => 'S-1', 'metadata' => ['public_url' => 'https://siigo/S-1']]));
        $this->zohoUpdateFails = true;

        $first = $this->sync();
        $this->assertFalse($first['success']);
        $this->assertStringContainsString('SÍ se creó en Siigo (ID S-1)', $first['message']);

        $this->zohoUpdateFails = false;
        $second = $this->sync();

        $this->assertTrue($second['success']);
        $this->assertSame('recovered_previous', $second['details']['reason']);
        $this->assertSame('S-1', $second['siigo_invoice_id']);
        $this->assertSame(1, $this->invoicePosts(), 'No debe crear una segunda factura en Siigo');
        $this->assertSame(['https://siigo/S-1'], $this->zohoLinksSaved);
    }

    public function test_missing_custom_field_is_an_error_not_a_silent_success(): void
    {
        $this->fakeSiigo(Http::response(['id' => 'S-1']));
        $this->customFieldId = null;

        $result = $this->sync();

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no se encontró el campo personalizado', $result['message']);
        $this->assertSame('S-1', IntegrationLog::latest('id')->first()->siigo_invoice_id);
    }

    public function test_every_attempt_sends_an_idempotency_key(): void
    {
        $this->fakeSiigo(Http::response(['id' => 'S-1']));

        $this->sync();

        $this->assertCount(1, $this->idempotencyKeys);
        $this->assertMatchesRegularExpression('/^[A-Z0-9a-z]{3,30}$/', $this->idempotencyKeys[0]);
    }

    public function test_timeout_is_replayed_with_same_key_and_payload(): void
    {
        $this->fakeSiigo(fn () => throw new ConnectionException('cURL error 28: timed out'));

        $first = $this->sync();
        $this->assertFalse($first['success']);
        $this->assertSame('unknown_outcome', $first['details']['reason']);
        $this->assertSame(SyncStatus::Unknown->value, IntegrationLog::latest('id')->first()->status);

        // Siigo sí la había creado: con la misma clave devuelve la existente.
        $this->fakeSiigo(Http::response(['id' => 'S-1', 'metadata' => ['public_url' => 'https://siigo/S-1']]));
        $second = $this->sync();

        $this->assertTrue($second['success']);
        $this->assertSame('S-1', $second['siigo_invoice_id']);
        $this->assertSame(2, $this->invoicePosts());
        $this->assertSame($this->idempotencyKeys[0], $this->idempotencyKeys[1], 'El reenvío debe usar la misma clave');
        $this->assertSame(['https://siigo/S-1'], $this->zohoLinksSaved);
        $this->assertSame(0, IntegrationLog::where('status', SyncStatus::Unknown->value)->count());

        // Un tercer clic ya no vuelve a llamar a Siigo.
        $this->sync();
        $this->assertSame(2, $this->invoicePosts());
    }

    public function test_rejected_replay_creates_fresh_invoice_with_new_key(): void
    {
        $this->fakeSiigo(fn () => throw new ConnectionException('timed out'));
        $this->sync();

        $calls = 0;
        $this->fakeSiigo(function () use (&$calls) {
            $calls++;

            return $calls === 1
                ? Http::response(['Errors' => [['Code' => 'invalid_date', 'Message' => 'fecha']]], 400)
                : Http::response(['id' => 'S-9']);
        });

        $result = $this->sync();

        $this->assertTrue($result['success']);
        $this->assertSame('S-9', $result['siigo_invoice_id']);
        $this->assertSame(3, $this->invoicePosts());
        $this->assertSame($this->idempotencyKeys[0], $this->idempotencyKeys[1]);
        $this->assertNotSame($this->idempotencyKeys[1], $this->idempotencyKeys[2]);
    }

    public function test_legacy_unknown_without_key_stays_blocked_until_reset(): void
    {
        IntegrationLog::create([
            'integration' => 'zoho_siigo', 'operation' => 'invoice_sync', 'status' => SyncStatus::Unknown->value,
            'organization_id' => self::ORG, 'external_id' => self::INVOICE, 'error_details' => ['body' => []],
        ]);
        $this->fakeSiigo(Http::response(['id' => 'S-2']));

        $blocked = $this->sync();
        $this->assertSame('blocked_unknown_outcome', $blocked['details']['reason']);
        $this->assertSame(0, $this->invoicePosts());

        $this->artisan('sync:reset', ['organization_id' => self::ORG, 'invoice_id' => self::INVOICE, '--force' => true])
            ->assertSuccessful();

        $this->assertTrue($this->sync()['success']);
        $this->assertSame(1, $this->invoicePosts());
    }

    public function test_gateway_timeout_is_treated_as_unknown(): void
    {
        $this->fakeSiigo(Http::response('Gateway Timeout', 504));

        $result = $this->sync();

        $this->assertSame('unknown_outcome', $result['details']['reason']);
    }

    public function test_concurrent_request_is_rejected_while_locked(): void
    {
        $this->fakeSiigo(Http::response(['id' => 'S-1']));
        $lock = Cache::lock('sync:zoho-siigo:'.sha1(self::ORG.'|'.self::INVOICE), 60);
        $this->assertTrue($lock->get());

        $result = $this->sync();

        $this->assertFalse($result['success']);
        $this->assertSame('in_progress', $result['details']['reason']);
        $this->assertSame(0, $this->invoicePosts());
        $lock->release();
    }

    public function test_large_payment_mismatch_is_not_retried(): void
    {
        $this->fakeSiigo(Http::response([
            'Errors' => [['Code' => 'invalid_total_payments', 'Message' => 'The total invoice calculated is 141610.00']],
        ], 400));

        $result = $this->sync();

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no coincide', $result['message']);
        $this->assertSame(1, $this->invoicePosts());
    }

    public function test_small_payment_mismatch_is_retried_with_siigo_total(): void
    {
        $calls = 0;
        $this->fakeSiigo(function () use (&$calls) {
            $calls++;

            return $calls === 1
                ? Http::response(['Errors' => [['Code' => 'invalid_total_payments', 'Message' => 'The total invoice calculated is 119001.00']]], 400)
                : Http::response(['id' => 'S-1']);
        });

        $result = $this->sync();

        $this->assertTrue($result['success']);
        $this->assertSame(2, $this->invoicePosts());
    }

    public function test_phone_normalization_strips_colombian_prefix(): void
    {
        $service = app(SiigoCustomerService::class);

        $this->assertSame('3001234567', $service->normalizePhone('+57 300 123 4567'));
        $this->assertSame('3001234567', $service->normalizePhone('0057 300 123 4567'));
        $this->assertSame('3001234567', $service->normalizePhone('300-123-4567'));
        $this->assertSame('6011234567', $service->normalizePhone('(601) 123 4567'));
        $this->assertSame('1234567', $service->normalizePhone('123 4567'));
        $this->assertNull($service->normalizePhone('12345'));
    }

    public function test_setup_login_is_throttled(): void
    {
        config()->set('integration.api_key', 'secreta');

        for ($i = 0; $i < 5; $i++) {
            $this->post('/setup/login', ['integration_key' => 'mala'])->assertStatus(302);
        }

        $this->post('/setup/login', ['integration_key' => 'mala'])->assertStatus(429);
    }
}
