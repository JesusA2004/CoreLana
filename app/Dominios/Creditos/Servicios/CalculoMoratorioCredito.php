<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\VersionCondicionesCredito;
use App\Dominios\MotorFinanciero\Datos\AdeudoConcepto;
use App\Dominios\MotorFinanciero\Datos\AdeudoCuota;
use App\Dominios\MotorFinanciero\Datos\MoratorioCuota;
use App\Dominios\MotorFinanciero\Servicios\CalculadoraMoratorio;
use Carbon\CarbonImmutable;

/**
 * Interés moratorio por cuota NO asentado todavía, de (moratorio_calculado_hasta | vencimiento) a F.
 *
 * Reglas:
 *  - Solo cuotas vigentes con saldo y fecha_limite < F (durante los días de tolerancia no corre;
 *    pasada la tolerancia se cobra desde el día siguiente al vencimiento: regla del Motor).
 *  - La base (capital vencido o cuota vencida, según la versión) es el SALDO actual de la cuota:
 *    cada pago parte el rango porque el moratorio se asienta hasta la fecha valor antes de aplicar.
 *  - Pagos con fecha valor anterior a moratorio_calculado_hasta no recalculan el moratorio ya
 *    asentado (ADR 0005 §4: el ajuste aparece en el corte siguiente; pendiente de política).
 */
final class CalculoMoratorioCredito
{
    public function __construct(
        private readonly ConfiguracionMotorCredito $configuracion,
        private readonly CalculadoraMoratorio $calculadora = new CalculadoraMoratorio,
    ) {}

    /**
     * @param  iterable<Cuota>  $cuotas  vigentes con conceptos
     * @return list<array{cuota: Cuota, moratorio: MoratorioCuota}>
     */
    public function pendiente(Credito $credito, VersionCondicionesCredito $version, iterable $cuotas, CarbonImmutable $fecha): array
    {
        if (! $version->tasa_moratoria_anual->isPositive()) {
            return [];
        }
        $parametros = $this->configuracion->parametrosMoratorio($credito, $version);
        $resultado = [];
        foreach ($cuotas as $cuota) {
            if (! $cuota->fecha_limite->lessThan($fecha)) {
                continue;
            }
            $desde = $cuota->moratorio_calculado_hasta ?? $cuota->fecha_vencimiento;
            if (! $desde->lessThan($fecha)) {
                continue;
            }
            $conceptos = [];
            foreach ($cuota->conceptos as $cc) {
                if ($cc->saldo->isPositive() && ! in_array($cc->categoria, [CategoriaConcepto::InteresMoratorio, CategoriaConcepto::IvaInteresMoratorio], true)) {
                    $conceptos[] = new AdeudoConcepto($cc->tipo_concepto, $cc->saldo, $cc->codigo);
                }
            }
            if ($conceptos === []) {
                continue;
            }
            $r = $this->calculadora->calcular(
                [new AdeudoCuota($cuota->numero, $cuota->fecha_vencimiento->toDateTimeImmutable(), $conceptos)],
                $parametros,
                $desde->toDateTimeImmutable(),
                $fecha->toDateTimeImmutable(),
            );
            foreach ($r->detalle as $m) {
                if ($m->interes->isPositive() || $m->iva->isPositive()) {
                    $resultado[] = ['cuota' => $cuota, 'moratorio' => $m];
                }
            }
        }

        return $resultado;
    }
}
