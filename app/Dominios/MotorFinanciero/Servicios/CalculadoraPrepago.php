<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Datos\Periodo;
use App\Dominios\MotorFinanciero\Datos\ResultadoPrepago;
use App\Dominios\MotorFinanciero\Datos\SolicitudPrepago;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Enums\TipoRecalculoPrepago;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Abono anticipado a capital y recálculo del calendario restante (función pura).
 *
 * Reglas:
 *  - El abono se aplica en $fechaAbono dentro del periodo de la cuota siguiente a la última pagada.
 *  - El interés de ese periodo se parte: saldo anterior × tasa (inicio → abono) + saldo nuevo ×
 *    tasa (abono → vencimiento). Ambas partes se cobran en la primera cuota nueva.
 *  - ReduccionCuota: mismas fechas, nueva cuota (o nuevo capital constante) sobre el saldo nuevo.
 *  - ReduccionPlazo: se conserva la cuota nivelada (o el capital por periodo) original y se
 *    eliminan las cuotas finales sobrantes; la última cuota absorbe el remanente.
 *  - No soportado (falla cerrado): interés global, abono durante la gracia,
 *    ReduccionPlazo en pago al vencimiento.
 */
final readonly class CalculadoraPrepago
{
    private GeneradorTablaAmortizacion $generador;

    public function __construct(?GeneradorTablaAmortizacion $generador = null)
    {
        $this->generador = $generador ?? new GeneradorTablaAmortizacion;
    }

    public function recalcular(SolicitudPrepago $s): ResultadoPrepago
    {
        $p = $s->parametros;
        $tabla = $s->tabla;

        if ($p->metodo === MetodoAmortizacion::InteresGlobal) {
            throw new ExcepcionMotorFinanciero('El abono anticipado con recálculo no está definido para interés global; requiere política de descuento de intereses no devengados.');
        }
        if ($s->tipo === TipoRecalculoPrepago::ReduccionPlazo && $p->metodo === MetodoAmortizacion::AlVencimiento) {
            throw new ExcepcionMotorFinanciero('La reducción de plazo no aplica a créditos de pago al vencimiento.');
        }

        $siguiente = $s->ultimaCuotaPagada + 1;
        $pendientes = array_values(array_filter($tabla->cuotas, fn ($c) => $c->numero >= $siguiente));
        if ($pendientes === []) {
            throw new ExcepcionMotorFinanciero('No hay cuotas pendientes para aplicar el abono.');
        }
        if ($siguiente <= $p->periodosGracia()) {
            throw new ExcepcionMotorFinanciero('No se admite abono anticipado con recálculo durante el periodo de gracia.');
        }

        $actual = $pendientes[0];
        if ($s->fechaAbono < $actual->fechaInicio || $s->fechaAbono >= $actual->fechaVencimiento) {
            throw new ExcepcionMotorFinanciero(sprintf(
                'La fecha de abono debe estar en el periodo de la cuota %d [%s, %s).',
                $actual->numero,
                Fechas::texto($actual->fechaInicio),
                Fechas::texto($actual->fechaVencimiento),
            ));
        }

        $saldoAnterior = $s->saldoCapital ?? $actual->saldoInicial;
        if (! $s->abonoCapital->isPositive() || $s->abonoCapital->isGreaterThan($saldoAnterior)) {
            throw new ExcepcionMotorFinanciero('El abono a capital debe ser positivo y no mayor al saldo insoluto.');
        }

        $diasPeriodo = Fechas::diasEntre($actual->fechaInicio, $actual->fechaVencimiento);
        $diasTranscurridos = Fechas::diasEntre($actual->fechaInicio, $s->fechaAbono);
        $fraccionTranscurrida = BigDecimal::of($diasTranscurridos)->dividedBy($diasPeriodo, Decimal::ESCALA_INTERMEDIA, RoundingMode::HalfEven);
        $fraccionRestante = BigDecimal::one()->minus($fraccionTranscurrida);

        $tasaTranscurrida = CalculadoraTasa::tasaPeriodo($p->tasaAnual, $p->convencion, $p->calendario->frecuencia, $actual->fechaInicio, $s->fechaAbono, $fraccionTranscurrida);
        $interesAlAbono = $p->redondeo->interes->aplicar($saldoAnterior->multipliedBy($tasaTranscurrida));
        $saldoNuevo = $saldoAnterior->minus($s->abonoCapital);

        if ($saldoNuevo->isZero()) {
            return new ResultadoPrepago($saldoAnterior, $s->abonoCapital, $saldoNuevo, $interesAlAbono, [], null, null, count($pendientes));
        }

        $periodos = [new Periodo($actual->numero, $s->fechaAbono, $actual->fechaVencimiento, $fraccionRestante)];
        foreach (array_slice($pendientes, 1) as $c) {
            $periodos[] = new Periodo($c->numero, $c->fechaInicio, $c->fechaVencimiento);
        }

        $cuotaFija = null;
        $capitalFijo = null;
        if ($s->tipo === TipoRecalculoPrepago::ReduccionPlazo) {
            if ($p->metodo === MetodoAmortizacion::CuotaNivelada) {
                $cuotaFija = $tabla->cuotaNivelada ?? throw new ExcepcionMotorFinanciero('La tabla no informa la cuota nivelada.');
            } else {
                $capitalFijo = $tabla->capitalPorPeriodo ?? throw new ExcepcionMotorFinanciero('La tabla no informa el capital por periodo.');
            }
        }

        $calculo = $this->generador->calcularCuotas($p, $periodos, $saldoNuevo, 0, $cuotaFija, $capitalFijo, $interesAlAbono);

        return new ResultadoPrepago(
            $saldoAnterior,
            $s->abonoCapital,
            $saldoNuevo,
            $interesAlAbono,
            $calculo->cuotas,
            $calculo->cuotaNivelada,
            $calculo->capitalPorPeriodo,
            count($pendientes) - count($calculo->cuotas),
        );
    }
}
