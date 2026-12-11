<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Modelos\VersionCondicionesCredito;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Devengo del interés ordinario por concepto (ObjetivoDevengo) — ÚNICO que escribe `devengos` y
 * conceptos_cuota.devengado. Requiere el crédito bloqueado (FOR UPDATE) y una transacción.
 *
 *  - devengarDias(P, X): una fila «diario» por concepto y día en (P, X] con objetivo(d) − objetivo(d−1).
 *  - conciliar(P): para cada concepto (vigente o reemplazado) asienta una fila «ajuste» (con signo) por
 *    objetivo(P) − devengado. Corrige, sin UPDATE de filas previas, lo devengado de más/de menos tras un
 *    reemplazo de calendario (abono a capital, reestructura), una liquidación anticipada o un movimiento
 *    con fecha valor anterior al último devengo. Determinista e idempotente: sin cambios no asienta nada.
 *  - Contabilidad neta por corrida: neto ≥ 0 → interes.devengado; neto < 0 → interes.devengo_ajustado.
 *  - monto_contable = round2(objetivo) − round2(anterior): Σ por cuota cuadra al centavo con la tabla.
 */
final class ConciliadorDevengo
{
    public const EVENTO_AJUSTE = 'interes.devengo_ajustado';

    public function __construct(private readonly ContabilizadorCreditos $contabilizador) {}

    /**
     * Fila base de los conceptos de interés del crédito (todas las cuotas, también reemplazadas).
     *
     * @return list<\stdClass>
     */
    public function conceptos(Credito $credito): array
    {
        return array_values(DB::table('conceptos_cuota as cc')->join('cuotas as cu', 'cu.id', '=', 'cc.cuota_id')
            ->where('cc.credito_id', $credito->id)->where('cc.categoria', CategoriaConcepto::InteresOrdinario->value)
            ->orderBy('cu.fecha_inicio')->orderBy('cu.id')
            ->get(['cc.id', 'cc.cuota_id', 'cc.exigible', 'cc.ajustado', 'cc.devengado', 'cc.devengo_base', 'cc.devengo_monto', 'cc.devengo_inicio', 'cc.devengo_fin', 'cu.fecha_inicio', 'cu.fecha_vencimiento'])
            ->all());
    }

    /**
     * Ajuste a objetivo(P) + filas diarias de (P, X]. No contabiliza (devuelve los totales).
     *
     * @return array{dias: int, contable: BigDecimal, iva: BigDecimal, uuid: string|null}
     */
    public function devengarDias(Credito $credito, CarbonImmutable $p, CarbonImmutable $x, ?string $movimientoUuid = null): array
    {
        $tasaIva = $this->tasaIva($credito);
        $vencida = $credito->estado === EstadoCredito::Vencido;
        $filas = [];
        $contable = Decimal::monto(0);
        $iva = Decimal::monto(0);
        $dias = 0;
        $ahora = Carbon::now();
        $uuid = null;

        foreach ($this->conceptos($credito) as $c) {
            $obj = ObjetivoDevengo::deFila($c);
            $actual = BigDecimal::of((string) $c->devengado);
            $alP = $obj->en($p);
            if (! $alP->isEqualTo($actual)) {
                $filas[] = $this->fila($credito, (int) $c->cuota_id, $p, 'ajuste', $actual, $alP, $tasaIva, $vencida, $ahora, $movimientoUuid);
                $actual = $alP;
            }
            $d = $p->greaterThan($obj->inicio) ? $p : $obj->inicio;
            $hasta = $x->lessThan($obj->fin) ? $x : $obj->fin;
            while ($d->lessThan($hasta)) {
                $d = $d->addDay();
                $acum = $obj->en($d);
                $filas[] = $this->fila($credito, (int) $c->cuota_id, $d, 'diario', $actual, $acum, $tasaIva, $vencida, $ahora, null);
                $dias++;
                $actual = $acum;
            }
            if (! $actual->isEqualTo(BigDecimal::of((string) $c->devengado))) {
                DB::update('UPDATE conceptos_cuota SET devengado = ?::numeric, updated_at = ? WHERE id = ?', [(string) Decimal::acumulado($actual), $ahora, $c->id]);
            }
        }
        foreach ($filas as $f) {
            $contable = $contable->plus($f['monto_contable']);
            $iva = $iva->plus($f['iva_contable']);
            $uuid = $f['uuid'];
        }
        foreach (array_chunk($filas, 500) as $lote) {
            DB::table('devengos')->insert($lote);
        }

        return ['dias' => $dias, 'contable' => $contable, 'iva' => $iva, 'uuid' => $uuid];
    }

    /**
     * Lleva el devengado de cada concepto a su objetivo al último día devengado (sin días nuevos) y
     * contabiliza el neto. Sin devengo previo no hace nada (el job diario lo pondrá al corriente).
     *
     * @return array{contable: string, iva: string}
     */
    public function conciliar(Credito $credito, ?string $movimientoUuid = null): array
    {
        $p = SaldoCredito::query()->where('credito_id', $credito->id)->value('ultimo_devengo');
        if ($p === null) {
            return ['contable' => '0.00', 'iva' => '0.00'];
        }
        $fecha = FechaNegocio::de((string) $p);
        $r = $this->devengarDias($credito, $fecha, $fecha, $movimientoUuid);
        $this->contabilizarNeto($credito, $fecha, $r['contable'], $r['iva'], $r['uuid'], 'Ajuste de devengo');

        return ['contable' => Decimal::texto($r['contable']), 'iva' => Decimal::texto($r['iva'])];
    }

    /**
     * Póliza neta: positivo = interes.devengado; negativo = interes.devengo_ajustado (importes en valor absoluto).
     */
    public function contabilizarNeto(Credito $credito, CarbonImmutable $fecha, BigDecimal $contable, BigDecimal $iva, ?string $uuid, string $concepto): void
    {
        if ($uuid === null || ($contable->isZero() && $iva->isZero())) {
            return;
        }
        $vencida = $credito->estado === EstadoCredito::Vencido;
        $negativo = $contable->isNegative() || ($contable->isZero() && $iva->isNegative());
        $importes = [
            $vencida ? 'interes_cartera_vencida' : 'interes' => $contable->abs(),
            'iva_interes' => $vencida ? Decimal::monto(0) : $iva->abs(),
        ];
        $this->contabilizador->contabilizar($credito, $negativo ? self::EVENTO_AJUSTE : 'interes.devengado', $uuid, $fecha, $importes, $concepto.' al '.$fecha->toDateString());
    }

    /**
     * Congela el devengo de un concepto en la fecha efectiva F (antes de aplicar el ajuste que lo
     * reemplaza o liquida). Devuelve los parámetros previos para poder restaurarlos en un reverso.
     *
     * @return array{devengo_monto: string|null, devengo_fin: string|null}|null null si no aplica (no es interés o ya estaba congelado)
     */
    public function congelar(int $conceptoId, CarbonImmutable $f): ?array
    {
        $fila = DB::table('conceptos_cuota as cc')->join('cuotas as cu', 'cu.id', '=', 'cc.cuota_id')->where('cc.id', $conceptoId)
            ->first(['cc.categoria', 'cc.exigible', 'cc.ajustado', 'cc.devengo_base', 'cc.devengo_monto', 'cc.devengo_inicio', 'cc.devengo_fin', 'cu.fecha_inicio', 'cu.fecha_vencimiento']);
        if ($fila === null || $fila->categoria !== CategoriaConcepto::InteresOrdinario->value || $fila->devengo_monto !== null) {
            return null;
        }
        $previo = ['devengo_monto' => null, 'devengo_fin' => $fila->devengo_fin !== null ? (string) $fila->devengo_fin : null];
        DB::table('conceptos_cuota')->where('id', $conceptoId)->update(ObjetivoDevengo::deFila($fila)->congeladoEn($f) + ['updated_at' => Carbon::now()]);

        return $previo;
    }

    /** @param  array<string, array{devengo_monto: string|null, devengo_fin: string|null}>  $previos */
    public function restaurar(array $previos): void
    {
        foreach ($previos as $id => $p) {
            DB::table('conceptos_cuota')->where('id', (int) $id)->update(['devengo_monto' => $p['devengo_monto'], 'devengo_fin' => $p['devengo_fin'], 'updated_at' => Carbon::now()]);
        }
    }

    /**
     * La primera cuota de un calendario nuevo hereda lo que devengaron (hasta F) las cuotas en curso
     * reemplazadas y solo devenga el resto de F a su vencimiento.
     *
     * @param  list<int>  $cuotasReemplazadas
     */
    public function heredar(int $cuotaNuevaId, array $cuotasReemplazadas, CarbonImmutable $f): void
    {
        if ($cuotasReemplazadas === []) {
            return;
        }
        $heredado = BigDecimal::of((string) (DB::table('conceptos_cuota as cc')->join('cuotas as cu', 'cu.id', '=', 'cc.cuota_id')
            ->whereIn('cc.cuota_id', $cuotasReemplazadas)->where('cc.categoria', CategoriaConcepto::InteresOrdinario->value)
            ->where('cu.fecha_vencimiento', '>=', $f->toDateString())->sum(DB::raw('COALESCE(cc.devengo_monto, 0)')) ?: '0'));
        $inicio = DB::table('cuotas')->where('id', $cuotaNuevaId)->value('fecha_inicio');
        $cambios = ['devengo_base' => (string) Decimal::acumulado($heredado), 'updated_at' => Carbon::now()];
        if ($inicio !== null && FechaNegocio::de((string) $inicio)->lessThan($f)) {
            $cambios['devengo_inicio'] = $f->toDateString();
        }
        DB::table('conceptos_cuota')->where('cuota_id', $cuotaNuevaId)->where('categoria', CategoriaConcepto::InteresOrdinario->value)->update($cambios);
    }

    private function tasaIva(Credito $credito): BigDecimal
    {
        /** @var VersionCondicionesCredito|null $v */
        $v = $credito->version_condiciones_vigente_id !== null ? VersionCondicionesCredito::query()->find($credito->version_condiciones_vigente_id) : null;

        return $v !== null && $v->iva_sobre_interes ? $v->iva_tasa : Decimal::cero();
    }

    /** @return array<string, mixed> */
    private function fila(Credito $credito, int $cuotaId, CarbonImmutable $fecha, string $origen, BigDecimal $anterior, BigDecimal $acum, BigDecimal $tasaIva, bool $vencida, Carbon $ahora, ?string $movimientoUuid): array
    {
        $contable = Decimal::monto($acum)->minus(Decimal::monto($anterior));
        $iva = Decimal::monto(Decimal::monto($acum)->multipliedBy($tasaIva))->minus(Decimal::monto(Decimal::monto($anterior)->multipliedBy($tasaIva)));

        return [
            'uuid' => (string) Str::uuid7(),
            'empresa_id' => $credito->empresa_id,
            'credito_id' => $credito->id,
            'cuota_id' => $cuotaId,
            'fecha' => $fecha->toDateString(),
            'tipo' => 'interes',
            'monto' => (string) Decimal::acumulado($acum->minus($anterior)),
            'acumulado_cuota' => (string) Decimal::acumulado($acum),
            'monto_contable' => (string) $contable,
            'iva_contable' => (string) $iva,
            'cartera_vencida' => $vencida,
            'origen' => $origen,
            'movimiento_uuid' => $origen === 'ajuste' ? $movimientoUuid : null,
            'created_at' => $ahora,
        ];
    }
}
