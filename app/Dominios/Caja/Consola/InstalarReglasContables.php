<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Consola;

use App\Dominios\Caja\Acciones\InstalarReglasContablesCaja;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:caja:instalar-reglas-contables [--empresa=uuid]
 * Instala (idempotente) las reglas contables plantilla de Caja en una empresa o en todas.
 */
final class InstalarReglasContables extends Command
{
    protected $signature = 'corelana:caja:instalar-reglas-contables {--empresa= : uuid de la empresa (por omisión, todas)}';

    protected $description = 'Instala las reglas contables plantilla de los movimientos propios de Caja';

    public function handle(InstalarReglasContablesCaja $accion, ContextoEmpresa $contexto): int
    {
        $uuid = $this->option('empresa');
        $ids = $contexto->ejecutarComoSistema(fn () => Empresa::query()
            ->when(is_string($uuid) && $uuid !== '', fn ($q) => $q->where('uuid', $uuid))
            ->pluck('id')->all());
        if ($ids === []) {
            $this->error('No se encontró la empresa indicada.');

            return self::FAILURE;
        }
        foreach ($ids as $empresaId) {
            $instaladas = $contexto->ejecutarEn((int) $empresaId, fn () => $accion->ejecutar());
            $this->info("Empresa {$empresaId}: ".($instaladas === [] ? 'sin cambios' : implode(', ', $instaladas)));
        }

        return self::SUCCESS;
    }
}
