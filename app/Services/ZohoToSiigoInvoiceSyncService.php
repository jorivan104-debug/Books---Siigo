<?php

namespace App\Services;

use App\DTOs\SiigoInvoicePayload;
use App\Enums\IntegrationType;
use App\Exceptions\ExternalApiException;
use App\Exceptions\InvoiceAlreadySyncedException;
use App\Exceptions\SiigoInvoiceOutcomeUnknownException;
use App\Exceptions\SyncBlockedException;
use App\Models\IntegrationLog;
use App\Support\SiigoIdTypeMapper;
use App\Support\ZohoCustomFieldHelper;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class ZohoToSiigoInvoiceSyncService
{
    public function __construct(
        private readonly ZohoBooksService $zoho,
        private readonly SiigoCustomerService $siigoCustomers,
        private readonly SiigoInvoiceService $siigoInvoices,
        private readonly IntegrationLogService $logs,
        private readonly SiigoProductService $products,
        private readonly SiigoInventoryAdjustmentService $adjustments,
    ) {
    }

    /**
     * Orquesta toda la sincronización de una factura Zoho hacia Siigo.
     *
     * @return array{success:bool,message:string,siigo_invoice_id?:string,siigo_invoice_link?:string,details?:array,log_id?:int}
     */
    public function sync(string $organizationId, string $invoiceId): array
    {
        // Evita que dos clics casi simultáneos creen dos facturas en Siigo.
        $lock = Cache::lock(
            'sync:zoho-siigo:'.sha1($organizationId.'|'.$invoiceId),
            (int) config('siigo.timeout', 30) * 4 + 60,
        );

        if (! $lock->get()) {
            return [
                'success' => false,
                'message' => 'Esta factura ya se está sincronizando. Espera unos segundos y revisa el campo de link antes de volver a intentar.',
                'details' => ['reason' => 'in_progress'],
                'hub_build' => SiigoInvoiceService::HUB_BUILD,
            ];
        }

        try {
            return $this->syncLocked($organizationId, $invoiceId);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{success:bool,message:string,siigo_invoice_id?:string,siigo_invoice_link?:string,details?:array,log_id?:int}
     */
    private function syncLocked(string $organizationId, string $invoiceId): array
    {
        $log = $this->logs->start(
            IntegrationType::ZohoSiigo,
            'invoice_sync',
            $organizationId,
            $invoiceId,
            ['organization_id' => $organizationId, 'invoice_id' => $invoiceId],
        );

        if ($log === null) {
            // Sin registro en BD no podemos detectar intentos previos: mejor no crear nada.
            return [
                'success' => false,
                'message' => 'No se pudo registrar el intento en la base de datos; se canceló para evitar facturas duplicadas. Revisa la conexión a la BD del hub.',
                'details' => ['reason' => 'log_unavailable'],
                'hub_build' => SiigoInvoiceService::HUB_BUILD,
            ];
        }

        try {
            return $this->run($log, $organizationId, $invoiceId);
        } catch (SyncBlockedException $e) {
            $payload = [
                'success' => false,
                'message' => $e->getMessage(),
                'details' => ['reason' => 'blocked_unknown_outcome', 'blocking_log_id' => $e->blockingLogId],
                'hub_build' => SiigoInvoiceService::HUB_BUILD,
                'log_id' => $log->id,
            ];
            $this->logs->skipped($log, $e->getMessage(), $payload);

            return $payload;
        } catch (SiigoInvoiceOutcomeUnknownException $e) {
            $message = 'Siigo no respondió al crear '.(($e->responseBody['operation'] ?? 'invoice') === 'adjustment' ? 'el ajuste de inventario' : 'la factura').'. Vuelve a pulsar el botón en unos minutos: '
                .'el hub reenviará la misma solicitud y Siigo no la duplicará.';
            $payload = [
                'success' => false,
                'message' => $message,
                'details' => ['reason' => 'unknown_outcome'] + $e->context(),
                'hub_build' => SiigoInvoiceService::HUB_BUILD,
                'log_id' => $log->id,
            ];
            $this->logs->unknown($log, $e->getMessage(), $e->context(), $payload);

            return $payload;
        } catch (InvoiceAlreadySyncedException $e) {
            $payload = [
                'success' => false,
                'message' => $e->getMessage(),
                'siigo_invoice_link' => $e->existingLink,
                'details' => ['reason' => 'already_synced'],
                'hub_build' => SiigoInvoiceService::HUB_BUILD,
                'log_id' => $log?->id,
            ];
            $this->logs->skipped($log, $e->getMessage(), $payload);

            return $payload;
        } catch (InvalidArgumentException $e) {
            $payload = [
                'success' => false,
                'message' => $e->getMessage(),
                'details' => ['reason' => 'validation'],
                'hub_build' => SiigoInvoiceService::HUB_BUILD,
                'log_id' => $log?->id,
            ];
            $this->logs->failed($log, $e->getMessage(), ['reason' => 'validation'], $payload);

            return $payload;
        } catch (ExternalApiException $e) {
            $payload = [
                'success' => false,
                'message' => $e->getMessage(),
                'details' => $e->context(),
                'hub_build' => SiigoInvoiceService::HUB_BUILD,
                'log_id' => $log?->id,
            ];
            $this->logs->failed($log, $e->getMessage(), $e->context(), $payload);

            return $payload;
        } catch (\Throwable $e) {
            $payload = [
                'success' => false,
                'message' => 'Error inesperado durante la sincronización. ['.SiigoInvoiceService::HUB_BUILD.']',
                'details' => ['exception' => $e->getMessage()],
                'hub_build' => SiigoInvoiceService::HUB_BUILD,
                'log_id' => $log?->id,
            ];
            $this->logs->failed($log, $e->getMessage(), ['exception' => $e::class, 'trace' => $e->getMessage()], $payload);

            return $payload;
        }
    }

    private function run(?IntegrationLog $log, string $organizationId, string $invoiceId): array
    {
        $invoice = $this->zoho->getInvoice($organizationId, $invoiceId);

        $linkApiName = (string) config('zoho.custom_fields.invoice.link_factura_siigo');
        $existingLink = ZohoCustomFieldHelper::getValue($invoice, $linkApiName);
        if ($existingLink !== null) {
            throw new InvoiceAlreadySyncedException($existingLink);
        }

        // Un intento anterior ya creó la factura en Siigo pero no alcanzó a guardar
        // el link en Zoho: no crear otra, solo completar el paso pendiente.
        $previous = $this->logs->findPreviousSiigoInvoice(
            IntegrationType::ZohoSiigo, $organizationId, $invoiceId, $log?->id,
        );
        if ($previous !== null) {
            return $this->completePreviousSync($log, $previous, $organizationId, $invoiceId, $linkApiName);
        }

        // Un intento anterior quedó sin respuesta de Siigo: se reenvía el MISMO
        // payload con la MISMA Idempotency-Key. Si Siigo ya la había creado,
        // devuelve esa factura; si no, la crea. Nunca se duplica.
        $siigoResponse = null;
        $unknown = $this->logs->findUnknownAttempt(
            IntegrationType::ZohoSiigo, $organizationId, $invoiceId, $log?->id,
        );
        if ($unknown !== null) {
            $operation = $unknown->error_details['body']['operation'] ?? 'invoice';
            if ($operation === 'adjustment') {
                $this->replayUnknownAdjustment($log, $unknown);
            } else {
                $siigoResponse = $this->replayUnknownAttempt($unknown, $organizationId, $invoiceId);
            }
        }

        if ($siigoResponse === null) {
            $siigoResponse = $this->createInvoice($log, $invoice, $organizationId, $invoiceId);
        }

        return $this->finishSync($log, $siigoResponse, $organizationId, $invoiceId, $linkApiName);
    }

    /**
     * @return array<string, mixed>|null  Respuesta de Siigo, o null si hay que crear de cero.
     */
    private function replayUnknownAttempt(IntegrationLog $unknown, string $organizationId, string $invoiceId): ?array
    {
        $body = $unknown->error_details['body'] ?? [];
        $key = is_array($body) ? ($body['idempotency_key'] ?? null) : null;
        $payload = is_array($body) ? ($body['payload'] ?? null) : null;

        if (! is_string($key) || $key === '' || ! is_array($payload)) {
            // Intento registrado antes de usar Idempotency-Key: no se puede reenviar con seguridad.
            throw new SyncBlockedException(
                'Un intento anterior (log #'.$unknown->id.') no recibió respuesta de Siigo y la factura pudo haberse creado. '
                .'Verifica en Siigo. Si NO existe, desbloquea con: php artisan sync:reset '.$organizationId.' '.$invoiceId,
                $unknown->id,
            );
        }

        try {
            $response = $this->siigoInvoices->replay($payload, $key);
        } catch (SiigoInvoiceOutcomeUnknownException $e) {
            throw $e; // Sigue sin respuesta: este intento queda unknown con la misma clave.
        } catch (ExternalApiException $e) {
            // Siigo rechazó el reenvío: la factura no se había creado. Se cierra el
            // intento viejo y se continúa con una factura armada de nuevo.
            $this->logs->resolveUnknown($unknown, 'Reenvío rechazado por Siigo; se creó de nuevo. '.$e->getMessage());

            return null;
        }

        $this->logs->resolveUnknown($unknown, 'Resuelto reenviando con la misma Idempotency-Key.');

        return $response;
    }

    /**
     * Reenvía un ajuste de inventario que quedó sin respuesta (misma clave y
     * payload). Si Siigo lo rechaza, se cierra y el flujo crea uno nuevo.
     */
    private function replayUnknownAdjustment(?IntegrationLog $log, IntegrationLog $unknown): void
    {
        $body = (array) ($unknown->error_details['body'] ?? []);
        $key = (string) ($body['idempotency_key'] ?? '');
        $payload = $body['payload'] ?? null;

        if ($key === '' || ! is_array($payload)) {
            $this->logs->resolveUnknown($unknown, 'Ajuste sin clave para reenviar; se creará de nuevo.');

            return;
        }

        try {
            $response = $this->adjustments->post($payload, $key);
        } catch (SiigoInvoiceOutcomeUnknownException $e) {
            throw $e;
        } catch (ExternalApiException $e) {
            $this->logs->resolveUnknown($unknown, 'Reenvío del ajuste rechazado por Siigo; se crea de nuevo. '.$e->getMessage());

            return;
        }

        $this->logs->adjustmentCreated($log, (string) $response['id']);
        $this->logs->resolveUnknown($unknown, 'Ajuste resuelto reenviando con la misma Idempotency-Key.');
    }

    /**
     * Crea en Siigo la entrada de inventario de esta factura, una sola vez.
     *
     * @param  array<int, array{code:string, stock_control:bool, zoho_item_id:string}>  $resolved
     */
    private function ensureInventoryAdjustment(
        ?IntegrationLog $log,
        array $invoice,
        array $resolved,
        string $organizationId,
        string $invoiceId,
        string $date,
    ): ?string {
        if (($log?->siigo_adjustment_id ?? '') !== '') {
            return $log->siigo_adjustment_id; // Ya resuelto en este intento (reenvío).
        }

        $previous = $this->logs->findPreviousAdjustment(
            IntegrationType::ZohoSiigo, $organizationId, $invoiceId, $log?->id,
        );
        if ($previous !== null) {
            $this->logs->adjustmentCreated($log, (string) $previous->siigo_adjustment_id);

            return (string) $previous->siigo_adjustment_id;
        }

        $payload = $this->adjustments->buildPayload($organizationId, $invoice, $resolved, $date);
        if ($payload === null) {
            return null; // Solo servicios: nada que sumar al inventario.
        }

        $response = $this->adjustments->post(
            $payload,
            SiigoInvoiceService::idempotencyKey('AJ', $organizationId.'|'.$invoiceId.'|'.($log?->id ?? uniqid('', true))),
        );
        $adjustmentId = (string) $response['id'];
        $this->logs->adjustmentCreated($log, $adjustmentId);

        return $adjustmentId;
    }

    /**
     * @return array<string, mixed>
     */
    private function createInvoice(?IntegrationLog $log, array $invoice, string $organizationId, string $invoiceId): array
    {
        $contactId = (string) ($invoice['customer_id'] ?? '');
        if ($contactId === '') {
            throw new InvalidArgumentException('La factura no tiene customer_id en Zoho.');
        }
        $contact = $this->zoho->getContact($organizationId, $contactId);

        $tipoIdentApi = (string) config('zoho.custom_fields.contact.tipo_identificacion');
        $numeroIdentApi = (string) config('zoho.custom_fields.contact.numero_identificacion');

        $tipoIdentValue = ZohoCustomFieldHelper::getValue($contact, $tipoIdentApi);
        $numeroIdentRaw = ZohoCustomFieldHelper::getValue($contact, $numeroIdentApi);

        if ($numeroIdentRaw === null) {
            throw new InvalidArgumentException(
                "El contacto en Zoho no tiene número de identificación (campo {$numeroIdentApi})."
            );
        }

        $numeroIdent = $this->siigoCustomers->normalizeIdentification($numeroIdentRaw);
        if ($numeroIdent === '') {
            throw new InvalidArgumentException(
                "El número de identificación del contacto es inválido (valor: {$numeroIdentRaw})."
            );
        }

        $idType = SiigoIdTypeMapper::fromZoho($tipoIdentValue);

        $existingCustomer = $this->siigoCustomers->findByIdentification($numeroIdent);
        if ($existingCustomer !== null) {
            $customerBlock = [
                'identification' => $numeroIdent,
                'branch_office' => (int) ($existingCustomer['branch_office'] ?? 0),
            ];
        } else {
            $customerBlock = $this->siigoCustomers->buildCustomerPayloadFromZoho(
                $contact,
                $numeroIdent,
                $idType,
            );
        }

        if (SiigoInventoryAdjustmentService::isEnabled()) {
            $this->adjustments->assertConfigured();
        }

        // Modo per_product: cada artículo de Zoho se busca o crea en Siigo.
        $resolved = SiigoProductService::isPerProductMode()
            ? $this->products->resolveLines($organizationId, (array) ($invoice['line_items'] ?? []))
            : [];

        $items = $this->siigoInvoices->buildItemsFromZohoInvoice($invoice, $resolved);
        if (empty($items)) {
            throw new InvalidArgumentException('La factura de Zoho no tiene ítems para sincronizar.');
        }

        // El pago debe coincidir con el total que Siigo calcula (base + IVA), no solo con Zoho.total.
        // Si se envía 78000 y Siigo calcula 92820 → invalid_total_payments.
        $total = $this->siigoInvoices->estimateTotalWithTax($items);
        $siigoDate = $this->resolveInvoiceDate($invoice);
        $payments = $this->siigoInvoices->buildPayment(
            $total,
            $this->resolveDueDate($invoice, $siigoDate),
        );

        if (SiigoInventoryAdjustmentService::isEnabled()) {
            // La entrada va ANTES de la factura para que haya existencias en la bodega.
            $this->ensureInventoryAdjustment($log, $invoice, $resolved, $organizationId, $invoiceId, $siigoDate);
        }

        $dto = new SiigoInvoicePayload(
            documentId: (int) config('siigo.document_id'),
            date: $siigoDate,
            customer: $customerBlock,
            seller: (int) config('siigo.seller_id'),
            items: $items,
            payments: $payments,
            observations: null,
            sendToDian: (bool) config('siigo.invoice.send_to_dian', false),
            sendMail: (bool) config('siigo.invoice.send_mail', false),
        );

        return $this->siigoInvoices->create(
            $dto,
            SiigoInvoiceService::idempotencyKey('ZS', $organizationId.'|'.$invoiceId.'|'.($log?->id ?? uniqid('', true))),
        );
    }

    /**
     * @param  array<string, mixed>  $siigoResponse
     */
    private function finishSync(
        ?IntegrationLog $log,
        array $siigoResponse,
        string $organizationId,
        string $invoiceId,
        string $linkApiName,
    ): array {
        $siigoInvoiceId = (string) ($siigoResponse['id'] ?? '');
        $siigoInvoiceLink = $this->extractSiigoLink($siigoResponse);

        if ($siigoInvoiceId === '') {
            throw new ExternalApiException(
                'Siigo no devolvió el id de la factura creada.',
                'siigo',
                null,
                $siigoResponse,
            );
        }

        $linkToStore = $siigoInvoiceLink ?? $siigoInvoiceId;
        $this->logs->siigoCreated($log, $siigoInvoiceId, $linkToStore);

        $this->storeLinkInZoho($organizationId, $invoiceId, $linkApiName, $siigoInvoiceId, $linkToStore);

        $payload = [
            'success' => true,
            'message' => 'Factura sincronizada correctamente.',
            'siigo_invoice_id' => $siigoInvoiceId,
            'siigo_invoice_link' => $linkToStore,
            'siigo_adjustment_id' => $log?->siigo_adjustment_id,
            'hub_build' => \App\Services\SiigoInvoiceService::HUB_BUILD,
            'log_id' => $log?->id,
        ];

        $this->logs->success($log, $payload, 'Factura sincronizada correctamente.', $siigoInvoiceId);

        return $payload;
    }

    private function completePreviousSync(
        ?IntegrationLog $log,
        IntegrationLog $previous,
        string $organizationId,
        string $invoiceId,
        string $linkApiName,
    ): array {
        $siigoInvoiceId = (string) $previous->siigo_invoice_id;
        $link = (string) (($previous->response_payload['siigo_invoice_link'] ?? null) ?: $siigoInvoiceId);

        $this->storeLinkInZoho($organizationId, $invoiceId, $linkApiName, $siigoInvoiceId, $link);

        $message = 'La factura ya existía en Siigo (log #'.$previous->id.'); no se creó otra. Se guardó el link en Zoho.';
        $payload = [
            'success' => true,
            'message' => $message,
            'siigo_invoice_id' => $siigoInvoiceId,
            'siigo_invoice_link' => $link,
            'details' => ['reason' => 'recovered_previous', 'previous_log_id' => $previous->id],
            'hub_build' => SiigoInvoiceService::HUB_BUILD,
            'log_id' => $log?->id,
        ];

        $this->logs->success($log, $payload, $message, $siigoInvoiceId);

        return $payload;
    }

    /**
     * Guarda el link en Zoho. Si no se puede, falla con un mensaje que dice
     * explícitamente que la factura YA existe en Siigo (el reintento no la duplica).
     */
    private function storeLinkInZoho(
        string $organizationId,
        string $invoiceId,
        string $linkApiName,
        string $siigoInvoiceId,
        string $link,
    ): void {
        $prefix = 'La factura SÍ se creó en Siigo (ID '.$siigoInvoiceId.'), pero ';
        $suffix = ' Puedes volver a pulsar el botón: el hub no la duplicará y reintentará guardar el link.';

        $customFieldId = $this->zoho->findCustomFieldId($organizationId, 'invoice', $linkApiName);
        if ($customFieldId === null) {
            throw new ExternalApiException(
                $prefix.'no se encontró el campo personalizado "'.$linkApiName.'" en las facturas de Zoho para guardar el link.'.$suffix,
                'zoho',
                null,
                ['siigo_invoice_id' => $siigoInvoiceId, 'siigo_invoice_link' => $link],
            );
        }

        try {
            $this->zoho->updateInvoiceCustomField($organizationId, $invoiceId, $customFieldId, $link);
        } catch (ExternalApiException $e) {
            throw new ExternalApiException(
                $prefix.'no se pudo guardar el link en Zoho: '.$e->getMessage().$suffix,
                'zoho',
                $e->statusCode,
                ['siigo_invoice_id' => $siigoInvoiceId, 'siigo_invoice_link' => $link, 'zoho' => $e->responseBody],
                $e,
            );
        }
    }

    private function resolveInvoiceDate(array $invoice): string
    {
        $today = now()->startOfDay();
        $mode = strtolower((string) config('siigo.invoice.date_mode', 'today'));

        if ($mode === 'today') {
            return $today->toDateString();
        }

        $raw = $invoice['date'] ?? null;
        if (! is_string($raw) || trim($raw) === '') {
            return $today->toDateString();
        }

        try {
            $zohoDate = Carbon::parse($raw)->startOfDay();
        } catch (\Throwable) {
            return $today->toDateString();
        }

        $maxPast = max(0, (int) config('siigo.invoice.date_max_days_past', 3));
        $maxFuture = max(0, (int) config('siigo.invoice.date_max_days_future', 0));
        $earliest = $today->copy()->subDays($maxPast);
        $latest = $today->copy()->addDays($maxFuture);

        if ($zohoDate->lt($earliest) || $zohoDate->gt($latest)) {
            return $today->toDateString();
        }

        return $zohoDate->toDateString();
    }

    private function resolveDueDate(array $invoice, string $siigoDate): ?string
    {
        $raw = $invoice['due_date'] ?? null;
        if (! is_string($raw) || trim($raw) === '') {
            return $siigoDate;
        }

        try {
            $due = Carbon::parse($raw)->startOfDay();
            $invoiceDay = Carbon::parse($siigoDate)->startOfDay();
            if ($due->lt($invoiceDay)) {
                return $siigoDate;
            }

            return $due->toDateString();
        } catch (\Throwable) {
            return $siigoDate;
        }
    }

    private function extractSiigoLink(array $response): ?string
    {
        $metadata = $response['metadata'] ?? [];

        foreach (['public_url', 'url', 'pdf_url'] as $key) {
            if (isset($metadata[$key]) && is_string($metadata[$key]) && $metadata[$key] !== '') {
                return $metadata[$key];
            }
            if (isset($response[$key]) && is_string($response[$key]) && $response[$key] !== '') {
                return $response[$key];
            }
        }

        $links = $response['_links'] ?? [];
        if (isset($links['self']['href']) && is_string($links['self']['href'])) {
            return $links['self']['href'];
        }

        return null;
    }
}
