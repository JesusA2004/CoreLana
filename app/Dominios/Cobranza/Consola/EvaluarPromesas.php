<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Consola;

use App\Dominios\Cobranza\Servicios\EvaluadorCumplimiento;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Console\Command;

/**
 * corelana:cobranza:evaluar-promesas {empresa} | --todas   (Evalúa promesas vencidas y convenios vigentes contra los pagos (cumplida/parcial/incumplida, convenio roto/cumplido))
 */
final class EvaluarPromesas extends Command
{
    use PorEmpresa;

    protected $signature = 'corelana:cobranza:evaluar-promesas {empresa? : uuid o clave de la empresa} {--todas : Todas las empresas activas}';

    protected $description = 'Evalúa promesas vencidas y convenios vigentes contra los pagos (cumplida/parcial/incumplida, convenio roto/cumplido)';

    public function handle(ContextoEmpresa $contexto): int
    {
        return $this->porEmpresa($contexto, function (): string {
            $r = app(EvaluadorCumplimiento::class)->evaluarVencidas();

            return "{$r['promesas']} promesas y {$r['convenios']} convenios con cambio de estado";
        });
    }
}
