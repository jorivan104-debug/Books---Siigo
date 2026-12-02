<?php

namespace App\Console\Commands;

use App\Enums\IntegrationType;
use App\Services\IntegrationLogService;
use Illuminate\Console\Command;

class SyncResetCommand extends Command
{
    protected $signature = 'sync:reset
                            {organization_id : ID de la organización en Zoho}
                            {invoice_id : ID de la factura en Zoho}
                            {--adjustment : También olvida el ajuste de inventario ya creado (el próximo intento creará otro)}
                            {--force : No pedir confirmación}';

    protected $description = 'Desbloquea una factura Zoho cuyo intento anterior quedó incierto o que ya se creó en Siigo (úsalo solo tras verificar en Siigo)';

    public function handle(IntegrationLogService $logs): int
    {
        $org = (string) $this->argument('organization_id');
        $invoice = (string) $this->argument('invoice_id');

        $this->warn('Úsalo solo si verificaste en Siigo que la factura NO existe (o la anulaste).');
        $this->warn('Después de esto, el botón de Zoho creará una factura nueva en Siigo.');

        if (! $this->option('force') && ! $this->confirm("¿Desbloquear la factura {$invoice} de la organización {$org}?")) {
            $this->line('Cancelado.');

            return self::FAILURE;
        }

        $count = $logs->reset(IntegrationType::ZohoSiigo, $org, $invoice);
        $this->info("Intentos desbloqueados: {$count}.");

        if ($this->option('adjustment')) {
            $forgotten = $logs->forgetAdjustments(IntegrationType::ZohoSiigo, $org, $invoice);
            $this->warn("Ajustes de inventario olvidados: {$forgotten}. El próximo intento sumará de nuevo las cantidades al inventario.");
        } else {
            $this->line('El ajuste de inventario de esta factura (si existe) se reutilizará: no se vuelve a sumar al inventario.');
        }

        return self::SUCCESS;
    }
}
