<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Consola;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Revisiones\Servicios\IndiceCasosRevision;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:revisiones:conciliar   (programar cada 15 min; todas las empresas, cada una en su contexto)
 * Reconstruye el índice casos_revision desde las fuentes de los dominios dueños: crea los casos que falten,
 * actualiza datos visibles y cierra los que ya se atendieron en el origen. Idempotente.
 */
final class ConciliarCasosRevision extends Command
{
    protected $signature = 'corelana:revisiones:conciliar {--empresa= : id de una sola empresa} {--tipo=* : limitar a uno o varios tipos de caso}';

    protected $description = 'Concilia la bandeja de revisiones con los pendientes de cada dominio dueño';

    public function handle(IndiceCasosRevision $indice, ContextoEmpresa $contexto): int
    {
        $ids = $this->option('empresa') !== null
            ? [(int) $this->option('empresa')]
            : $contexto->ejecutarComoSistema(fn () => Empresa::query()->orderBy('id')->pluck('id')->all());
        /** @var list<string> $tipos */
        $tipos = array_values(array_filter((array) $this->option('tipo'), 'is_string'));

        foreach ($ids as $empresaId) {
            $resumen = $contexto->ejecutarEn((int) $empresaId, fn () => $indice->conciliar($tipos === [] ? null : $tipos));
            foreach ($resumen as $tipo => $c) {
                if ($c['creado'] + $c['actualizado'] + $c['reabierto'] + $c['cerrado'] > 0) {
                    $this->info("Empresa {$empresaId} {$tipo}: creados {$c['creado']}, actualizados {$c['actualizado']}, reabiertos {$c['reabierto']}, cerrados {$c['cerrado']}");
                }
            }
        }

        return self::SUCCESS;
    }
}
