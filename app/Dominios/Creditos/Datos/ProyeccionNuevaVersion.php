<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Datos;

use App\Dominios\MotorFinanciero\Datos\TablaAmortizacion;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Proyección (sin persistir) de una nueva versión de condiciones por reestructura.
 *
 * Conservación del dinero (se prueba):
 *   capitalTrasladado + capitalizado = nuevoPrincipal
 *   saldo de capital + vencidos no capital + moratorio (asentado + pendiente) ANTES
 *     = nuevoPrincipal + remanenteExigible + Σ conceptosTrasladados DESPUÉS.
 *
 * $vencidos: categoría => saldo en cuotas vencidas (moratorio incluye el pendiente de asentar).
 * $conceptosTrasladados: cargos por evento de cuotas reemplazadas que pasan a la primera cuota nueva.
 * $tabla: cuotas del Motor ya renumeradas (primer número = $offset + 1).
 */
final readonly class ProyeccionNuevaVersion
{
    /**
     * @param  array<string, BigDecimal>  $vencidos
     * @param  list<array{categoria: string, tipo: string, codigo: string, monto: BigDecimal}>  $conceptosTrasladados
     * @param  list<int>  $cuotasReemplazadas  ids de cuotas que dejan de estar vigentes por completo
     * @param  list<int>  $cuotasVencidas  ids de cuotas vencidas con saldo (su capital se traslada)
     */
    public function __construct(
        public CarbonImmutable $fecha,
        public CarbonImmutable $inicio,
        public BigDecimal $capitalTrasladado,
        public array $vencidos,
        public BigDecimal $interesCapitalizado,
        public BigDecimal $moratorioCapitalizado,
        public BigDecimal $nuevoPrincipal,
        public BigDecimal $remanenteExigible,
        public array $conceptosTrasladados,
        public int $offset,
        public TablaAmortizacion $tabla,
        public array $cuotasReemplazadas,
        public array $cuotasVencidas,
        public BigDecimal $tasaAnual,
        public Frecuencia $frecuencia,
        public int $plazo,
        public bool $carteraVencida,
    ) {}

    public function capitalizado(): BigDecimal
    {
        return $this->interesCapitalizado->plus($this->moratorioCapitalizado);
    }

    public function totalTrasladado(): BigDecimal
    {
        $t = $this->nuevoPrincipal;
        foreach ($this->conceptosTrasladados as $c) {
            $t = $t->plus($c['monto']);
        }

        return $t;
    }
}
