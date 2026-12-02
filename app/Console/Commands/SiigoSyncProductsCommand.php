<?php

namespace App\Console\Commands;

use App\Exceptions\ExternalApiException;
use App\Services\SiigoProductService;
use App\Services\ZohoBooksService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SiigoSyncProductsCommand extends Command
{
    protected $signature = 'siigo:sync-products
                            {organization_id : ID de la organización en Zoho}
                            {--dry-run : Solo muestra qué código tendría cada artículo, sin crear nada}';

    protected $description = 'Crea en Siigo (con control de inventario) todos los artículos activos de Zoho que aún no existen';

    public function handle(ZohoBooksService $zoho, SiigoProductService $products): int
    {
        $org = (string) $this->argument('organization_id');
        $dryRun = (bool) $this->option('dry-run');
        $page = 1;
        $ok = 0;
        $errors = 0;

        do {
            $batch = $zoho->listItems($org, $page);

            foreach ($batch['items'] as $item) {
                $itemId = (string) ($item['item_id'] ?? '');
                $name = (string) ($item['name'] ?? $itemId);

                if ($dryRun) {
                    $this->line(sprintf('%-30s %s', $products->buildCode($item, $itemId), $name));
                    continue;
                }

                try {
                    $resolved = $products->resolveLine($org, $item);
                    $ok++;
                    $this->line("✔ {$resolved['code']}  {$name}");
                } catch (ExternalApiException|InvalidArgumentException $e) {
                    $errors++;
                    $this->error("✘ {$name}: {$e->getMessage()}");
                }
            }

            $page++;
        } while ($batch['has_more']);

        if (! $dryRun) {
            $this->info("Productos listos: {$ok}. Con error: {$errors}.");
        }

        return $errors > 0 ? self::FAILURE : self::SUCCESS;
    }
}
