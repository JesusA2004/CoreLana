<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Consola;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Revisiones\Servicios\EscalamientoCasos;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:revisiones:escalar   (programar cada 15 min)
 * corelana:revisiones:escalar --resumen   (programar una vez al día: resumen a supervisores)
 * Avisa los casos fuera de SLA al supervisor (nivel 1) y, si siguen sin atender, a gerencia (nivel 2).
 */
final class EscalarCasosRevision extends Command
{
    protected $signature = 'corelana:revisiones:escalar {--empresa= : id de una sola empresa} {--resumen : enviar el resumen diario en lugar de escalar}';

    protected $description = 'Escalamiento por SLA y resumen diario de la bandeja de revisiones';

    public function handle(EscalamientoCasos $escalamiento, ContextoEmpresa $contexto): int
    {
        $ids = $this->option('empresa') !== null
            ? [(int) $this->option('empresa')]
            : $contexto->ejecutarComoSistema(fn () => Empresa::query()->orderBy('id')->pluck('id')->all());

        foreach ($ids as $empresaId) {
            if ($this->option('resumen')) {
                $n = $contexto->ejecutarEn((int) $empresaId, fn () => $escalamiento->resumenDiario());
                if ($n > 0) {
                    $this->info("Empresa {$empresaId}: {$n} resúmenes enviados");
                }

                continue;
            }
            $c = $contexto->ejecutarEn((int) $empresaId, fn () => $escalamiento->escalar());
            if ($c['nivel_1'] + $c['nivel_2'] > 0) {
                $this->info("Empresa {$empresaId}: {$c['nivel_1']} casos al supervisor, {$c['nivel_2']} a gerencia");
            }
        }

        return self::SUCCESS;
    }
}
