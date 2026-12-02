<?php

namespace App\Services;

use App\Enums\IntegrationType;
use App\Enums\SyncStatus;
use App\Models\IntegrationLog;
use Illuminate\Support\Facades\Log;
use Throwable;

class IntegrationLogService
{
    public function start(
        IntegrationType $integration,
        string $operation,
        ?string $organizationId,
        ?string $externalId,
        array $requestPayload
    ): ?IntegrationLog {
        try {
            return IntegrationLog::create([
                'integration' => $integration->value,
                'operation' => $operation,
                'status' => SyncStatus::Pending->value,
                'organization_id' => $organizationId,
                'external_id' => $externalId,
                'request_payload' => $requestPayload,
            ]);
        } catch (Throwable $e) {
            Log::warning('No se pudo crear integration_log (sync continúa sin persistir).', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function success(
        ?IntegrationLog $log,
        array $responsePayload,
        ?string $message = null,
        ?string $siigoInvoiceId = null
    ): ?IntegrationLog {
        return $this->safeUpdate($log, [
            'status' => SyncStatus::Success->value,
            'response_payload' => $responsePayload,
            'message' => $message,
            'siigo_invoice_id' => $siigoInvoiceId,
        ]);
    }

    public function skipped(
        ?IntegrationLog $log,
        string $message,
        array $responsePayload = []
    ): ?IntegrationLog {
        return $this->safeUpdate($log, [
            'status' => SyncStatus::Skipped->value,
            'message' => $message,
            'response_payload' => $responsePayload,
        ]);
    }

    public function failed(
        ?IntegrationLog $log,
        string $message,
        array $errorDetails = [],
        array $responsePayload = []
    ): ?IntegrationLog {
        return $this->safeUpdate($log, [
            'status' => SyncStatus::Failed->value,
            'message' => $message,
            'error_details' => $errorDetails,
            'response_payload' => $responsePayload,
        ]);
    }

    /**
     * Registra el id de Siigo apenas se crea la factura, antes de escribir en Zoho.
     * Si el paso de Zoho falla, este registro evita que un reintento la duplique.
     */
    public function siigoCreated(?IntegrationLog $log, string $siigoInvoiceId, string $siigoInvoiceLink): ?IntegrationLog
    {
        return $this->safeUpdate($log, [
            'siigo_invoice_id' => $siigoInvoiceId,
            'response_payload' => [
                'siigo_invoice_id' => $siigoInvoiceId,
                'siigo_invoice_link' => $siigoInvoiceLink,
            ],
        ]);
    }

    public function unknown(
        ?IntegrationLog $log,
        string $message,
        array $errorDetails = [],
        array $responsePayload = []
    ): ?IntegrationLog {
        return $this->safeUpdate($log, [
            'status' => SyncStatus::Unknown->value,
            'message' => $message,
            'error_details' => $errorDetails,
            'response_payload' => $responsePayload,
        ]);
    }

    /**
     * Registra el comprobante de ajuste de inventario asociado a esta factura.
     */
    public function adjustmentCreated(?IntegrationLog $log, string $adjustmentId): ?IntegrationLog
    {
        return $this->safeUpdate($log, ['siigo_adjustment_id' => $adjustmentId]);
    }

    /**
     * Ajuste de inventario ya creado para esta factura de Zoho en cualquier
     * intento anterior (incluso reseteado: un ajuste se hace una sola vez por
     * factura, salvo `sync:reset --adjustment`).
     */
    public function findPreviousAdjustment(
        IntegrationType $integration,
        string $organizationId,
        string $externalId,
        ?int $excludeLogId = null
    ): ?IntegrationLog {
        return IntegrationLog::query()
            ->where('integration', $integration->value)
            ->where('organization_id', $organizationId)
            ->where('external_id', $externalId)
            ->whereNotNull('siigo_adjustment_id')
            ->where('siigo_adjustment_id', '!=', '')
            ->when($excludeLogId !== null, fn ($q) => $q->where('id', '!=', $excludeLogId))
            ->latest('id')
            ->first();
    }

    /**
     * Olvida los ajustes de inventario de una factura para que el próximo
     * intento cree uno nuevo. El id queda en el mensaje del log.
     */
    public function forgetAdjustments(IntegrationType $integration, string $organizationId, string $externalId): int
    {
        $logs = IntegrationLog::query()
            ->where('integration', $integration->value)
            ->where('organization_id', $organizationId)
            ->where('external_id', $externalId)
            ->whereNotNull('siigo_adjustment_id')
            ->get();

        foreach ($logs as $log) {
            $log->update([
                'message' => trim(($log->message ?? '').' | Ajuste '.$log->siigo_adjustment_id.' olvidado por sync:reset --adjustment', ' |'),
                'siigo_adjustment_id' => null,
            ]);
        }

        return $logs->count();
    }

    /**
     * Cierra un intento "unknown" que ya se resolvió (reenviado o descartado).
     */
    public function resolveUnknown(IntegrationLog $log, string $message): ?IntegrationLog
    {
        return $this->safeUpdate($log, [
            'status' => SyncStatus::Failed->value,
            'message' => trim(($log->message ?? '').' | '.$message, ' |'),
        ]);
    }

    /**
     * Intento anterior que YA creó la factura en Siigo (aunque luego fallara Zoho).
     */
    public function findPreviousSiigoInvoice(
        IntegrationType $integration,
        string $organizationId,
        string $externalId,
        ?int $excludeLogId = null
    ): ?IntegrationLog {
        return $this->previousAttempts($integration, $organizationId, $externalId, $excludeLogId)
            ->whereNotNull('siigo_invoice_id')
            ->where('siigo_invoice_id', '!=', '')
            ->latest('id')
            ->first();
    }

    /**
     * Intento anterior en el que Siigo no respondió: resultado incierto.
     */
    public function findUnknownAttempt(
        IntegrationType $integration,
        string $organizationId,
        string $externalId,
        ?int $excludeLogId = null
    ): ?IntegrationLog {
        return $this->previousAttempts($integration, $organizationId, $externalId, $excludeLogId)
            ->where('status', SyncStatus::Unknown->value)
            ->latest('id')
            ->first();
    }

    /**
     * Marca como "reset" los intentos que bloquean una factura. Devuelve cuántos.
     */
    public function reset(IntegrationType $integration, string $organizationId, string $externalId): int
    {
        return $this->previousAttempts($integration, $organizationId, $externalId, null)
            ->where(function ($q) {
                $q->where('status', SyncStatus::Unknown->value)
                    ->orWhere(fn ($q) => $q->whereNotNull('siigo_invoice_id')->where('siigo_invoice_id', '!=', ''));
            })
            ->update(['status' => SyncStatus::Reset->value]);
    }

    private function previousAttempts(
        IntegrationType $integration,
        string $organizationId,
        string $externalId,
        ?int $excludeLogId
    ): \Illuminate\Database\Eloquent\Builder {
        return IntegrationLog::query()
            ->where('integration', $integration->value)
            ->where('organization_id', $organizationId)
            ->where('external_id', $externalId)
            ->where('status', '!=', SyncStatus::Reset->value)
            ->when($excludeLogId !== null, fn ($q) => $q->where('id', '!=', $excludeLogId));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function safeUpdate(?IntegrationLog $log, array $attributes): ?IntegrationLog
    {
        if ($log === null) {
            return null;
        }

        // Nunca perder el id/link de Siigo ya registrado (lo necesita la recuperación).
        if (array_key_exists('response_payload', $attributes) && is_array($log->response_payload)) {
            foreach (['siigo_invoice_id', 'siigo_invoice_link'] as $key) {
                if (isset($log->response_payload[$key]) && ! isset($attributes['response_payload'][$key])) {
                    $attributes['response_payload'][$key] = $log->response_payload[$key];
                }
            }
        }

        try {
            $log->update($attributes);
        } catch (Throwable $e) {
            Log::warning('No se pudo actualizar integration_log.', [
                'error' => $e->getMessage(),
                'log_id' => $log->id,
            ]);
        }

        return $log;
    }
}
