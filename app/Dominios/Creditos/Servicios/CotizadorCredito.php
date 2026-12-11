<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\VersionCondicionesCredito;
use App\Dominios\Productos\Enums\LiquidacionIntereses;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cotización de liquidación total a una fecha F (lectura; no asienta nada).
 *
 * Fórmula (docs/creditos.md §6):
 *   total = Σ saldo de cuotas vencidas (vencimiento < F, todos los conceptos)
 *         + moratorio no asentado a F (CalculoMoratorioCredito)
 *         + capital pendiente de las cuotas no vencidas
 *         + cuota en curso (inicio < F ≤ vencimiento): interés devengado lineal a F
 *           (o el del periodo completo si la política es periodo_completo) − interés ya pagado/condonado
 *           de esa cuota, su IVA, y los cargos/seguros de esa cuota con saldo
 *         + penalización por liquidación anticipada (fracción × capital pendiente, si la política la define).
 *   Las cuotas futuras (inicio ≥ F) solo aportan capital: su interés no se ha devengado.
 */
final class CotizadorCredito
{
    public function __construct(
        private readonly ConfiguracionMotorCredito $configuracion,
        private readonly CalculoMoratorioCredito $moratorio,
    ) {}

    public function totalLiquidacion(Credito $credito, CarbonImmutable $fecha): BigDecimal
    {
        return BigDecimal::of($this->cotizar($credito, $fecha)['total']);
    }

    /**
     * Interés (e IVA) devengado y no pagado de la cuota en curso a la fecha F: lineal por días
     * (o el periodo completo si la política del producto es periodo_completo).
     *
     * @return array{interes: BigDecimal, iva: BigDecimal}
     */
    public function pendienteEnCurso(Credito $credito, VersionCondicionesCredito $version, Cuota $cuota, CarbonImmutable $fecha): array
    {
        $cero = Decimal::monto(0);
        $programado = $pagado = $cero;
        foreach ($cuota->conceptos as $cc) {
            if ($cc->categoria === CategoriaConcepto::InteresOrdinario) {
                $programado = $programado->plus($cc->exigible)->plus($cc->ajustado);
                $pagado = $pagado->plus($cc->pagado)->plus($cc->condonado);
            }
        }
        $politica = $this->configuracion->versionProducto($credito)->politica;
        if ($politica?->liquidacion_intereses === LiquidacionIntereses::PeriodoCompleto || ! $fecha->lessThan($cuota->fecha_vencimiento)) {
            $devengado = $programado;
        } elseif (! $fecha->greaterThan($cuota->fecha_inicio)) {
            $devengado = $cero;
        } else {
            // Lineal por días (ObjetivoDevengo): si la cuota sustituyó a otra en curso, lo heredado
            // (devengado por la reemplazada hasta la fecha efectiva) más lo propio a F.
            $acumulado = BigDecimal::zero();
            foreach ($cuota->conceptos as $cc) {
                if ($cc->categoria === CategoriaConcepto::InteresOrdinario) {
                    $obj = ObjetivoDevengo::deFila((object) [
                        'exigible' => (string) $cc->exigible, 'ajustado' => (string) $cc->ajustado,
                        'devengo_base' => (string) $cc->devengo_base, 'devengo_monto' => $cc->devengo_monto !== null ? (string) $cc->devengo_monto : null,
                        'devengo_inicio' => $cc->devengo_inicio?->toDateString(), 'devengo_fin' => $cc->devengo_fin?->toDateString(),
                        'fecha_inicio' => $cuota->fecha_inicio->toDateString(), 'fecha_vencimiento' => $cuota->fecha_vencimiento->toDateString(),
                    ]);
                    $acumulado = $acumulado->plus($obj->base)->plus($obj->en($fecha));
                }
            }
            $devengado = $this->configuracion->redondeo($credito)->aplicar($acumulado);
        }
        $interes = Decimal::max($devengado->minus($pagado), $cero);
        $iva = $version->iva_sobre_interes ? Decimal::monto($interes->multipliedBy($version->iva_tasa)) : $cero;

        return ['interes' => $interes, 'iva' => $iva];
    }

    /**
     * @return array{fecha: string, total: string, vencido: string, moratorio: string, iva_moratorio: string, capital_pendiente: string, interes_en_curso: string, iva_interes_en_curso: string, cargos_en_curso: string, penalizacion: string, saldo_a_favor: string, cuota_en_curso: int|null}
     */
    public function cotizar(Credito $credito, CarbonImmutable $fecha): array
    {
        $version = VersionCondicionesCredito::query()->findOrFail($credito->version_condiciones_vigente_id);
        $cuotas = Cuota::query()->with('conceptos')->where('credito_id', $credito->id)->where('vigente', true)->orderBy('numero')->get();
        $politica = $this->configuracion->versionProducto($credito)->politica;

        $cero = Decimal::monto(0);
        $vencido = $capital = $interes = $iva = $cargos = $morat = $ivaMorat = $cero;
        $enCurso = null;

        foreach ($cuotas as $cuota) {
            if ($cuota->fecha_vencimiento->lessThan($fecha)) {
                foreach ($cuota->conceptos as $cc) {
                    $vencido = $vencido->plus($cc->saldo);
                }

                continue;
            }
            $esEnCurso = $enCurso === null && $cuota->fecha_inicio->lessThanOrEqualTo($fecha);
            foreach ($cuota->conceptos as $cc) {
                if ($cc->categoria === CategoriaConcepto::Capital) {
                    $capital = $capital->plus($cc->saldo);
                }
            }
            if (! $esEnCurso) {
                continue;
            }
            $enCurso = $cuota;
            foreach ($cuota->conceptos as $cc) {
                if (! in_array($cc->categoria, [CategoriaConcepto::Capital, CategoriaConcepto::InteresOrdinario, CategoriaConcepto::IvaInteresOrdinario], true)) {
                    $cargos = $cargos->plus($cc->saldo);
                }
            }
            ['interes' => $interes, 'iva' => $iva] = $this->pendienteEnCurso($credito, $version, $cuota, $fecha);
        }

        foreach ($this->moratorio->pendiente($credito, $version, $cuotas, $fecha) as $m) {
            $morat = $morat->plus($m['moratorio']->interes);
            $ivaMorat = $ivaMorat->plus($m['moratorio']->iva);
        }

        $penalizacion = $cero;
        if ($politica !== null && $politica->penalizacion_liquidacion->isPositive() && $capital->isPositive()) {
            $penalizacion = Decimal::monto($capital->multipliedBy($politica->penalizacion_liquidacion));
        }

        $aFavor = BigDecimal::of((string) (DB::table('detalles_movimiento_credito')->where('credito_id', $credito->id)->where('efecto', 'saldo_a_favor')->sum('monto') ?: '0'));
        $total = $vencido->plus($morat)->plus($ivaMorat)->plus($capital)->plus($interes)->plus($iva)->plus($cargos)->plus($penalizacion)->minus($aFavor);
        $total = Decimal::max($total, $cero);

        return [
            'fecha' => $fecha->toDateString(),
            'total' => Decimal::texto($total),
            'vencido' => Decimal::texto($vencido),
            'moratorio' => Decimal::texto($morat),
            'iva_moratorio' => Decimal::texto($ivaMorat),
            'capital_pendiente' => Decimal::texto($capital),
            'interes_en_curso' => Decimal::texto($interes),
            'iva_interes_en_curso' => Decimal::texto($iva),
            'cargos_en_curso' => Decimal::texto($cargos),
            'penalizacion' => Decimal::texto($penalizacion),
            'saldo_a_favor' => Decimal::texto($aFavor),
            'cuota_en_curso' => $enCurso?->numero,
        ];
    }
}
