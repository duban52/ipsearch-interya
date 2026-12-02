<?php

namespace App\Console\Commands;

use App\Models\MikrotikRouter;
use App\Services\MacAddressResolverService;
use App\Services\Mikrotik\MikrotikRestClient;
use Illuminate\Console\Command;

/**
 * Diagnóstico de la búsqueda por texto: muestra, por router y por tabla,
 * cuántas filas llegaron y en qué campo aparece el texto, aunque ese campo
 * no sea uno de los que consulta el buscador. Solo lectura.
 */
class FindInRouters extends Command
{
    protected $signature = 'routers:find {texto : Nombre, documento o abonado}
                            {--router= : Solo el router con este ID}';

    protected $description = 'Diagnostica la búsqueda por texto en las tablas PPPoE y DHCP de los routers';

    public function handle(MikrotikRestClient $client): int
    {
        $tokens = MacAddressResolverService::textTokens($this->argument('texto'));

        $routers = MikrotikRouter::query()
            ->where('is_active', true)
            ->when($this->option('router'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('priority')
            ->get();

        if ($routers->isEmpty() || $tokens === []) {
            $this->warn('No hay routers activos o el texto está vacío.');

            return self::FAILURE;
        }

        foreach ($client->collectDirectory($routers) as $routerId => $sources) {
            $router = $routers->firstWhere('id', $routerId);
            $this->newLine();
            $this->info("Router {$router->name} ({$router->host}:{$router->api_port})");

            if ($sources['error'] !== null) {
                $this->error("  Error: {$sources['error']} — ".($sources['error_detail'] ?? ''));

                continue;
            }

            foreach ($sources['partial_detail'] ?? [] as $detail) {
                $this->warn("  Tabla no leída: {$detail}");
            }

            foreach (array_keys(MikrotikRestClient::DIRECTORY_SOURCES) as $key) {
                $rows = $sources[$key] ?? [];
                $this->line("  {$key}: ".count($rows).' filas');

                foreach ($rows as $row) {
                    // Todos los campos de texto de la fila, para ver dónde está el dato.
                    $fields = array_filter($row, fn ($v, $k) => is_scalar($v) && $k !== 'password', ARRAY_FILTER_USE_BOTH);
                    $match = MacAddressResolverService::matchFields(array_map('strval', $fields), $tokens);

                    if ($match !== null) {
                        $this->line("    ✓ {$match[0]} = «{$match[1]}»  (name=".($row['name'] ?? '-').', address='.($row['address'] ?? '-').')');
                    }
                }
            }
        }

        return self::SUCCESS;
    }
}
