<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Datos\ConfiguracionCalendario;
use App\Dominios\MotorFinanciero\Datos\ContextoTasa;
use App\Dominios\MotorFinanciero\Datos\ParametrosTabla;
use App\Dominios\MotorFinanciero\Datos\ResultadoCat;
use App\Dominios\MotorFinanciero\Datos\ResultadoSimulacion;
use App\Dominios\MotorFinanciero\Datos\SolicitudSimulacion;
use App\Dominios\MotorFinanciero\Datos\TablaAmortizacion;
use App\Dominios\MotorFinanciero\Enums\TratamientoCargoInicial;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;

/**
 * Fachada del motor para simulación: resuelve la tasa, genera la tabla y calcula el CAT.
 */
final readonly class SimuladorCredito
{
    public const NOTA_CAT = 'CAT sin IVA, para fines informativos; flujos por periodo regular (TIR periódica capitalizada a periodos por año). Pendiente de validación contra la calculadora de Banxico.';

    private GeneradorTablaAmortizacion $generador;

    public function __construct(
        ?GeneradorTablaAmortizacion $generador = null,
        private ResolutorTasa $resolutor = new ResolutorTasa,
        private CalculadoraCat $calculadoraCat = new CalculadoraCat,
    ) {
        $this->generador = $generador ?? new GeneradorTablaAmortizacion;
    }

    public function simular(SolicitudSimulacion $s): ResultadoSimulacion
    {
        $regla = null;
        $tasa = $s->tasaAnual;
        if ($tasa === null) {
            $regla = $this->resolutor->resolver($s->reglas, new ContextoTasa(
                $s->monto,
                $s->plazo,
                $s->frecuencia,
                $s->fechaDesembolso,
                $s->ciclo,
                $s->segmento,
                $s->sucursal,
            ));
            $tasa = $regla->tasaAnual;
        }

        $parametros = new ParametrosTabla(
            $s->monto,
            $tasa,
            $s->metodo,
            new ConfiguracionCalendario(
                $s->frecuencia,
                $s->plazo,
                $s->fechaDesembolso,
                $s->fechaPrimerPago,
                $s->ajusteInhabil,
                $s->reglaQuincenal,
            ),
            $s->convencion,
            $s->tasaIva,
            $s->ivaSobreInteres,
            $s->conceptos,
            $s->gracia,
            $s->redondeo,
            $s->cuotaIncluyeIva,
        );

        $tabla = $this->generador->generar($parametros);
        $cat = $s->calcularCat ? $this->cat($tabla, $s->frecuencia->periodosPorAnio()) : null;

        return new ResultadoSimulacion($parametros, $tabla, $parametros->tasaAnual, $regla, $cat, $s->calcularCat ? self::NOTA_CAT : 'CAT no solicitado.');
    }

    /**
     * CAT con: recibido = monto solicitado − cargos descontados (sin IVA);
     * pagos = total de cada cuota sin IVA (capital + interés + conceptos periódicos).
     */
    public function cat(TablaAmortizacion $tabla, int $periodosPorAnio): ResultadoCat
    {
        $recibido = $tabla->montoSolicitado;
        foreach ($tabla->cargosIniciales as $cargo) {
            if ($cargo->tratamiento === TratamientoCargoInicial::DescontadoDelDesembolso) {
                $recibido = $recibido->minus($cargo->concepto->monto);
            }
        }
        if (! $recibido->isPositive()) {
            throw new ExcepcionMotorFinanciero('Monto recibido no positivo para CAT.');
        }

        $pagos = [];
        foreach ($tabla->cuotas as $c) {
            $pagos[] = $c->totalSinIva();
        }

        return $this->calculadoraCat->calcular($recibido, $pagos, $periodosPorAnio);
    }
}
