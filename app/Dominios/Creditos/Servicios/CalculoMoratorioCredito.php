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
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Servicios\CalculadoraMoratorio;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Interés moratorio por cuota calculado DESDE EL VENCIMIENTO con la historia del libro, menos lo ya
 * asentado (exigible del concepto moratorio). Determinista: no depende de cuántas veces corra el job
 * ni del orden en que lleguen los movimientos.
 *
 * Reglas (docs/creditos.md «Fórmulas a confirmar con Lendus»):
 *  - Solo cuotas vigentes con fecha_limite (vencimiento + tolerancia) < F; durante la tolerancia no
 *    corre y, pasada, se cobra desde el día siguiente al vencimiento (regla del Motor).
 *  - Base del día t (capital vencido o cuota vencida, según la versión) = saldo de la cuota tras los
 *    movimientos con fecha_valor < max(t, fecha_limite + 1): lo pagado dentro de la tolerancia reduce
 *    la base desde el vencimiento; después, cada fecha valor parte el rango (un pago en t cuenta a
 *    partir de t + 1). Cada tramo se calcula y redondea con CalculadoraMoratorio (real/360 por omisión).
 *  - Un movimiento con fecha valor anterior a lo ya calculado (pago sincronizado días después, reverso)
 *    cambia la historia: la diferencia sale NEGATIVA y ServicioCredito::asentarMoratorio la compensa
 *    con un movimiento nuevo (nunca UPDATE del libro).
 *  - Crédito migrado: lo asentado como saldo inicial de migración (moratorio de Lendus al corte) es
 *    parte de lo debido; el saldo inicial tiene fecha valor = corte, así que la base anterior al corte
 *    es cero y CoreLana solo calcula del corte en adelante.
 */
final class CalculoMoratorioCredito
{
    public function __construct(
        private readonly ConfiguracionMotorCredito $configuracion,
        private readonly CalculadoraMoratorio $calculadora = new CalculadoraMoratorio,
    ) {}

    /**
     * Diferencia (con signo) entre el moratorio debido a F y el asentado, por cuota.
     *
     * @param  iterable<Cuota>  $cuotas  vigentes con conceptos
     * @return list<array{cuota: Cuota, moratorio: MoratorioCuota}>
     */
    public function pendiente(Credito $credito, VersionCondicionesCredito $version, iterable $cuotas, CarbonImmutable $fecha): array
    {
        $resultado = [];
        foreach ($cuotas as $cuota) {
            $asentado = $asentadoIva = Decimal::monto(0);
            foreach ($cuota->conceptos as $cc) {
                if ($cc->categoria === CategoriaConcepto::InteresMoratorio) {
                    $asentado = $asentado->plus($cc->exigible);
                } elseif ($cc->categoria === CategoriaConcepto::IvaInteresMoratorio) {
                    $asentadoIva = $asentadoIva->plus($cc->exigible);
                }
            }
            [$interes, $iva] = $this->debido($credito, $version, $cuota, $fecha);
            $dInteres = $interes->minus($asentado);
            $dIva = $iva->minus($asentadoIva);
            if ($dInteres->isZero() && $dIva->isZero()) {
                continue;
            }
            $dias = $cuota->fecha_vencimiento->lessThan($fecha) ? (int) $cuota->fecha_vencimiento->diffInDays($fecha) : 0;
            $resultado[] = ['cuota' => $cuota, 'moratorio' => new MoratorioCuota(
                $cuota->numero,
                Decimal::monto(0),
                $cuota->fecha_vencimiento->toDateTimeImmutable(),
                $fecha->toDateTimeImmutable(),
                $dias,
                $dInteres,
                $dIva,
            )];
        }

        return $resultado;
    }

    /**
     * Moratorio total debido de una cuota a F (interés, IVA), recalculado desde el vencimiento.
     *
     * @return array{0: BigDecimal, 1: BigDecimal}
     */
    public function debido(Credito $credito, VersionCondicionesCredito $version, Cuota $cuota, CarbonImmutable $fecha): array
    {
        $cero = Decimal::monto(0);
        // Crédito migrado: el moratorio generado en el sistema anterior hasta la fecha de corte es
        // debido tal cual; el de CoreLana corre después del corte sobre la base asentada en el corte.
        [$migrado, $migradoIva] = $credito->esMigrado() ? $this->migrado($cuota) : [$cero, $cero];
        if (! $version->tasa_moratoria_anual->isPositive() || ! $cuota->fecha_limite->lessThan($fecha)) {
            return [$migrado, $migradoIva];
        }
        $limite = $cuota->fecha_limite;
        // Historia de la base: deltas de saldo por concepto (sin moratorio) y fecha valor < F.
        $deltas = DB::select(
            "SELECT d.concepto_cuota_id AS id, cc.tipo_concepto, cc.codigo, m.fecha_valor,
                    SUM(CASE WHEN d.efecto IN ('cargo','ajuste') THEN d.monto ELSE -d.monto END) AS delta
               FROM detalles_movimiento_credito d
               JOIN movimientos_credito m ON m.id = d.movimiento_id
               JOIN conceptos_cuota cc ON cc.id = d.concepto_cuota_id
              WHERE d.credito_id = ? AND d.cuota_id = ? AND d.efecto <> 'saldo_a_favor'
                AND cc.categoria NOT IN ('interes_moratorio','iva_interes_moratorio') AND m.fecha_valor < ?::date
              GROUP BY d.concepto_cuota_id, cc.tipo_concepto, cc.codigo, m.fecha_valor
              ORDER BY m.fecha_valor",
            [$credito->id, $cuota->id, $fecha->toDateString()]
        );
        /** @var array<int, array{tipo: string, codigo: string, saldo: BigDecimal}> $base */
        $base = [];
        /** @var array<string, list<object>> $cambios fecha valor (> límite) => deltas */
        $cambios = [];
        foreach ($deltas as $f) {
            $base[(int) $f->id] ??= ['tipo' => (string) $f->tipo_concepto, 'codigo' => (string) $f->codigo, 'saldo' => $cero];
            $fv = FechaNegocio::de((string) $f->fecha_valor);
            if ($fv->greaterThan($limite)) {
                $cambios[$fv->toDateString()][] = $f;
            } else {
                $base[(int) $f->id]['saldo'] = $base[(int) $f->id]['saldo']->plus((string) $f->delta);
            }
        }
        $parametros = $this->configuracion->parametrosMoratorio($credito, $version);
        $interes = $iva = $cero;
        $desde = $cuota->fecha_vencimiento;
        $tramo = function (CarbonImmutable $hasta) use (&$base, &$interes, &$iva, &$desde, $cuota, $parametros): void {
            $conceptos = [];
            foreach ($base as $id => $b) {
                if ($b['saldo']->isPositive()) {
                    $conceptos[] = new AdeudoConcepto(TipoConcepto::from($b['tipo']), $b['saldo'], (string) $id);
                }
            }
            if ($conceptos !== [] && $hasta->greaterThan($desde)) {
                $r = $this->calculadora->calcular(
                    [new AdeudoCuota($cuota->numero, $cuota->fecha_vencimiento->toDateTimeImmutable(), $conceptos)],
                    $parametros,
                    $desde->toDateTimeImmutable(),
                    $hasta->toDateTimeImmutable(),
                );
                $interes = $interes->plus($r->interes);
                $iva = $iva->plus($r->iva);
            }
            $desde = $hasta;
        };
        foreach ($cambios as $fv => $lista) {
            $tramo(FechaNegocio::de($fv));
            foreach ($lista as $f) {
                $base[(int) $f->id]['saldo'] = $base[(int) $f->id]['saldo']->plus((string) $f->delta);
            }
        }
        $tramo($fecha);

        return [$interes->plus($migrado), $iva->plus($migradoIva)];
    }

    /**
     * Moratorio (interés, IVA) asentado como saldo inicial de migración en la cuota, neto de su reverso.
     *
     * @return array{0: BigDecimal, 1: BigDecimal}
     */
    private function migrado(Cuota $cuota): array
    {
        $filas = DB::select(
            "SELECT d.categoria, COALESCE(SUM(d.monto), 0) AS monto
               FROM detalles_movimiento_credito d
               JOIN movimientos_credito m ON m.id = d.movimiento_id
              WHERE d.cuota_id = ? AND d.efecto = 'cargo' AND d.categoria IN ('interes_moratorio','iva_interes_moratorio')
                AND (m.tipo = 'saldo_inicial_migracion'
                     OR m.movimiento_reversado_id IN (SELECT o.id FROM movimientos_credito o WHERE o.credito_id = m.credito_id AND o.tipo = 'saldo_inicial_migracion'))
              GROUP BY d.categoria",
            [$cuota->id]
        );
        $interes = $iva = Decimal::monto(0);
        foreach ($filas as $f) {
            $f->categoria === 'interes_moratorio' ? $interes = Decimal::monto((string) $f->monto) : $iva = Decimal::monto((string) $f->monto);
        }

        return [$interes, $iva];
    }
}
