<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Datos\CargoInicialCalculado;
use App\Dominios\MotorFinanciero\Datos\ConceptoConfigurado;
use App\Dominios\MotorFinanciero\Datos\Cuota;
use App\Dominios\MotorFinanciero\Datos\CuotasCalculadas;
use App\Dominios\MotorFinanciero\Datos\MontoConcepto;
use App\Dominios\MotorFinanciero\Datos\ParametrosTabla;
use App\Dominios\MotorFinanciero\Datos\Periodo;
use App\Dominios\MotorFinanciero\Datos\TablaAmortizacion;
use App\Dominios\MotorFinanciero\Datos\TotalesTabla;
use App\Dominios\MotorFinanciero\Enums\BaseCalculoConcepto;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Enums\PeriodicidadConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoGracia;
use App\Dominios\MotorFinanciero\Enums\TratamientoCargoInicial;
use App\Dominios\MotorFinanciero\Enums\TratamientoInteresGracia;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Generador de tablas de amortización (función pura, sin BD ni fachadas).
 *
 * Puntos de redondeo (ver docs/motor-financiero.md):
 *  1. Tasa del periodo: escala 20 HalfEven.
 *  2. Interés del periodo = saldo × tasa → redondeo "interes".
 *  3. Cuota nivelada (anualidad generalizada, escala 20) → redondeo "cuota".
 *  4. Capital constante = saldo / periodos (escala 20) → redondeo "capital".
 *  5. IVA = base redondeada × tasa IVA → redondeo "iva".
 *  6. Conceptos → redondeo propio del concepto.
 *  La última cuota toma como capital todo el saldo pendiente: Σ capital = principal + capitalizado, exacto.
 */
final readonly class GeneradorTablaAmortizacion
{
    public const MENSAJE_AMORTIZACION_NEGATIVA = 'La cuota nivelada no cubre el interés de un periodo (amortización negativa): use convención Periodica, menor plazo o revise la tasa.';

    private GeneradorCalendario $generadorCalendario;

    public function __construct(?GeneradorCalendario $generadorCalendario = null)
    {
        $this->generadorCalendario = $generadorCalendario ?? new GeneradorCalendario;
    }

    public function generar(ParametrosTabla $p): TablaAmortizacion
    {
        $periodos = $this->generadorCalendario->generar($p->calendario);

        $cargos = $this->cargosIniciales($p);
        $principal = $p->monto;
        $neto = $p->monto;
        foreach ($cargos as $cargo) {
            if ($cargo->tratamiento === TratamientoCargoInicial::Financiado) {
                $principal = $principal->plus($cargo->concepto->total());
            } else {
                $neto = $neto->minus($cargo->concepto->total());
            }
        }
        if (! $neto->isPositive()) {
            throw new ExcepcionMotorFinanciero('Los cargos descontados del desembolso igualan o superan el monto solicitado.');
        }

        $calculo = $this->calcularCuotas($p, $periodos, $principal, $p->periodosGracia());

        return new TablaAmortizacion(
            $p->monto,
            $principal,
            $neto,
            $calculo->cuotas,
            $cargos,
            $calculo->cuotaNivelada,
            $calculo->capitalPorPeriodo,
            TotalesTabla::desde($calculo->cuotas, $cargos),
        );
    }

    /**
     * Calcula las cuotas sobre periodos dados. Uso interno del motor (también para recálculos
     * por pago anticipado). Si se pasa $cuotaFija o $capitalFijo se trabaja en modo
     * "reducción de plazo": la tabla se corta cuando el saldo llega a cero.
     *
     * @param  list<Periodo>  $periodos
     */
    public function calcularCuotas(
        ParametrosTabla $p,
        array $periodos,
        BigDecimal $principal,
        int $periodosGracia,
        ?BigDecimal $cuotaFija = null,
        ?BigDecimal $capitalFijo = null,
        ?BigDecimal $interesAdicionalPrimera = null,
    ): CuotasCalculadas {
        $n = count($periodos);
        if ($n === 0) {
            throw new ExcepcionMotorFinanciero('No hay periodos para calcular.');
        }
        if ($periodosGracia >= $n) {
            throw new ExcepcionMotorFinanciero('Los periodos de gracia deben ser menores al número de periodos.');
        }
        $gracia = $p->gracia;
        if ($p->metodo === MetodoAmortizacion::InteresGlobal && $gracia !== null && $periodosGracia > 0 && $gracia->tipo === TipoGracia::CapitalEInteres) {
            throw new ExcepcionMotorFinanciero('El método de interés global solo admite gracia de capital.');
        }
        if ($p->cuotaIncluyeIva && $p->metodo !== MetodoAmortizacion::CuotaNivelada) {
            throw new ExcepcionMotorFinanciero('La cuota con IVA incluido solo aplica al método de cuota nivelada.');
        }

        $truncar = $cuotaFija !== null || $capitalFijo !== null;
        $red = $p->redondeo;
        $cero = Montos::cero();

        /** @var list<BigDecimal> $tasas */
        $tasas = [];
        foreach ($periodos as $periodo) {
            $tasas[] = CalculadoraTasa::tasaPeriodo($p->tasaAnual, $p->convencion, $p->calendario->frecuencia, $periodo->fechaInicio, $periodo->fechaVencimiento, $periodo->fraccion);
        }

        // Interés global: total sobre el principal original por todo el plazo, repartido en partes iguales.
        $interesGlobalTotal = $cero;
        $interesGlobalCuota = $cero;
        if ($p->metodo === MetodoAmortizacion::InteresGlobal) {
            $sumaTasas = BigDecimal::zero();
            foreach ($tasas as $t) {
                $sumaTasas = $sumaTasas->plus($t);
            }
            $interesGlobalTotal = $red->interes->aplicar($principal->multipliedBy($sumaTasas));
            $interesGlobalCuota = $red->interes->aplicar($interesGlobalTotal->dividedBy($n, Decimal::ESCALA_INTERMEDIA, RoundingMode::HalfEven));
            if ($interesGlobalCuota->multipliedBy($n - 1)->isGreaterThan($interesGlobalTotal)) {
                throw new ExcepcionMotorFinanciero('El redondeo del interés global deja negativa la última cuota.');
            }
        }

        $factorIvaCuota = ($p->cuotaIncluyeIva && $p->ivaSobreInteres) ? BigDecimal::one()->plus($p->tasaIva) : BigDecimal::one();

        $cuotas = [];
        $saldo = $principal->toScale(Decimal::ESCALA_MONTO);
        $diferido = $cero;
        $cuotaNivelada = $cuotaFija;
        $capitalPeriodo = $capitalFijo;
        $interesGlobalAcumulado = $cero;

        foreach ($periodos as $i => $periodo) {
            $ultima = $i === $n - 1;
            $esGracia = $i < $periodosGracia;
            $saldoInicial = $saldo;

            if ($p->metodo === MetodoAmortizacion::InteresGlobal) {
                $interesPeriodo = $ultima ? $interesGlobalTotal->minus($interesGlobalAcumulado) : $interesGlobalCuota;
                $interesGlobalAcumulado = $interesGlobalAcumulado->plus($interesPeriodo);
            } else {
                $interesPeriodo = $red->interes->aplicar($saldo->multipliedBy($tasas[$i]));
            }

            $capital = $cero;
            $interesExigible = $interesPeriodo;
            $capitalizado = $cero;
            $terminar = false;

            if ($esGracia) {
                if ($gracia !== null && $gracia->tipo === TipoGracia::CapitalEInteres) {
                    $interesExigible = $cero;
                    if ($gracia->tratamientoInteres === TratamientoInteresGracia::Capitalizar) {
                        $capitalizado = $interesPeriodo;
                    } else {
                        $diferido = $diferido->plus($interesPeriodo);
                    }
                }
            } else {
                if ($i === $periodosGracia) {
                    $restantes = $n - $periodosGracia;
                    if ($p->metodo === MetodoAmortizacion::CuotaNivelada && $cuotaNivelada === null) {
                        $cuotaNivelada = $red->cuota->aplicar(
                            self::anualidad($saldo, array_slice($tasas, $periodosGracia), $factorIvaCuota)
                        );
                    }
                    if (in_array($p->metodo, [MetodoAmortizacion::CapitalConstante, MetodoAmortizacion::InteresGlobal], true) && $capitalPeriodo === null) {
                        $capitalPeriodo = $red->capital->aplicar($saldo->dividedBy($restantes, Decimal::ESCALA_INTERMEDIA, RoundingMode::HalfEven));
                    }
                }

                $capital = match ($p->metodo) {
                    MetodoAmortizacion::CuotaNivelada => $this->capitalCuotaNivelada($p, $cuotaNivelada ?? $cero, $interesPeriodo),
                    MetodoAmortizacion::CapitalConstante, MetodoAmortizacion::InteresGlobal => $capitalPeriodo ?? $cero,
                    MetodoAmortizacion::AlVencimiento => $cero,
                };

                if ($ultima) {
                    $capital = $saldo;
                } elseif ($capital->isGreaterThanOrEqualTo($saldo)) {
                    if (! $truncar) {
                        throw new ExcepcionMotorFinanciero(sprintf(
                            'La configuración de redondeo liquida el saldo antes de la última cuota (cuota %d). Revise el redondeo de la cuota/capital.',
                            $periodo->numero,
                        ));
                    }
                    $capital = $saldo;
                    $terminar = true;
                }

                $interesExigible = $interesExigible->plus($diferido);
                $diferido = $cero;
            }

            if ($i === 0 && $interesAdicionalPrimera !== null) {
                $interesExigible = $interesExigible->plus($interesAdicionalPrimera);
            }

            $ivaInteres = $p->ivaSobreInteres ? $red->iva->aplicar($interesExigible->multipliedBy($p->tasaIva)) : $cero;
            $conceptos = $this->conceptosDeCuota($p, $saldoInicial);

            $total = $capital->plus($interesExigible)->plus($ivaInteres);
            foreach ($conceptos as $mc) {
                $total = $total->plus($mc->total());
            }

            $saldo = $saldo->minus($capital)->plus($capitalizado);

            $cuotas[] = new Cuota(
                $periodo->numero,
                $periodo->fechaInicio,
                $periodo->fechaVencimiento,
                CalculadoraTasa::dias($p->convencion, $periodo->fechaInicio, $periodo->fechaVencimiento),
                $saldoInicial,
                $capital,
                $interesExigible,
                $ivaInteres,
                $conceptos,
                $total,
                $saldo,
                $capitalizado,
                $esGracia,
            );

            if ($terminar) {
                break;
            }
        }

        if (! $saldo->isZero()) {
            throw new ExcepcionMotorFinanciero('Invariante violado: el saldo final de la tabla no es cero.');
        }

        return new CuotasCalculadas($cuotas, $cuotaNivelada, $capitalPeriodo);
    }

    /**
     * Pago nivelado de una anualidad con tasas por periodo posiblemente distintas:
     *   S · Π(1+r_j) = C · Σ_{k=1..m} Π_{j=k+1..m} (1+r_j)
     * Con tasas iguales se reduce a C = S·r / (1 − (1+r)^−m). Con tasas cero, C = S/m.
     * $factor multiplica la tasa (1+IVA cuando la cuota incluye IVA del interés).
     *
     * @param  list<BigDecimal>  $tasas
     */
    public static function anualidad(BigDecimal $saldo, array $tasas, ?BigDecimal $factor = null): BigDecimal
    {
        $factor ??= BigDecimal::one();
        $escala = Decimal::ESCALA_INTERMEDIA;
        $producto = BigDecimal::one();
        $denominador = BigDecimal::zero();
        for ($k = count($tasas) - 1; $k >= 0; $k--) {
            $denominador = $denominador->plus($producto);
            $producto = $producto
                ->multipliedBy(BigDecimal::one()->plus($tasas[$k]->multipliedBy($factor)))
                ->toScale($escala, RoundingMode::HalfEven);
        }

        return $saldo->multipliedBy($producto)->dividedBy($denominador, $escala, RoundingMode::HalfEven);
    }

    private function capitalCuotaNivelada(ParametrosTabla $p, BigDecimal $cuota, BigDecimal $interesPeriodo): BigDecimal
    {
        $porCubrir = $interesPeriodo;
        if ($p->cuotaIncluyeIva && $p->ivaSobreInteres) {
            $porCubrir = $porCubrir->plus($p->redondeo->iva->aplicar($interesPeriodo->multipliedBy($p->tasaIva)));
        }
        // Falla cerrado: con convención por días reales, tasa muy alta y plazo largo, el interés de
        // un periodo largo (31 días) puede exceder la cuota nivelada. Cualquier salida (capitalizar
        // el faltante = anatocismo, o cobrar más que la cuota) es una decisión de producto/regulatoria.
        $capital = $cuota->minus($porCubrir);
        if ($capital->isNegative()) {
            throw new ExcepcionMotorFinanciero(self::MENSAJE_AMORTIZACION_NEGATIVA);
        }

        return $capital;
    }

    /**
     * @return list<MontoConcepto>
     */
    private function conceptosDeCuota(ParametrosTabla $p, BigDecimal $saldoInicial): array
    {
        $lineas = [];
        foreach ($p->conceptos as $c) {
            if ($c->periodicidad !== PeriodicidadConcepto::PorCuota) {
                continue;
            }
            $lineas[] = $this->montoConcepto($p, $c, $saldoInicial);
        }

        return $lineas;
    }

    /**
     * @return list<CargoInicialCalculado>
     */
    public function cargosIniciales(ParametrosTabla $p): array
    {
        $cargos = [];
        foreach ($p->conceptos as $c) {
            if ($c->periodicidad !== PeriodicidadConcepto::AlDesembolso) {
                continue;
            }
            $cargos[] = new CargoInicialCalculado($this->montoConcepto($p, $c, $p->monto), $c->tratamientoInicial);
        }

        return $cargos;
    }

    private function montoConcepto(ParametrosTabla $p, ConceptoConfigurado $c, BigDecimal $saldo): MontoConcepto
    {
        $exacto = match ($c->base) {
            BaseCalculoConcepto::MontoFijo => $c->valor,
            BaseCalculoConcepto::PorcentajeMonto => $p->monto->multipliedBy($c->valor),
            BaseCalculoConcepto::PorcentajeSaldoInsoluto => $saldo->multipliedBy($c->valor),
        };
        $monto = $c->redondeo->aplicar($exacto);
        $iva = $c->causaIva ? $p->redondeo->iva->aplicar($monto->multipliedBy($p->tasaIva)) : Montos::cero();

        return new MontoConcepto($c->codigo, $c->tipo, $monto, $iva);
    }
}
