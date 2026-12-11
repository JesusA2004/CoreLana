<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Datos\DatosMovimiento;
use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\TipoMovimientoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\MotorFinanciero\Servicios\CalculadoraDevengo;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

/**
 * Devengo diario del interés ordinario y del moratorio (job en cola «devengos»).
 *
 *  - Interés: lineal por cuota (CalculadoraDevengo::devengarLineal): el acumulado al vencimiento es
 *    EXACTAMENTE el interés de la tabla. Una fila de `devengos` por crédito y día (UNIQUE crédito +
 *    fecha + tipo ⇒ idempotente); se pone al corriente desde saldos_credito.ultimo_devengo.
 *  - monto_contable del día = round2(acumulado del día) − round2(acumulado del día anterior); así
 *    Σ monto_contable de la cuota = interés de la tabla al centavo.
 *  - Contabilidad: un evento interes.devengado por crédito y corrida (uuid = última fila), con
 *    interes (o interes_cartera_vencida si el crédito está en cartera vencida) e iva_interes.
 *  - Moratorio: se asienta hasta la fecha (movimiento «moratorio» + moratorio.devengado).
 */
final class ServicioDevengo
{
    public function __construct(
        private readonly LibroCredito $libro,
        private readonly ServicioCredito $creditos,
        private readonly ContabilizadorCreditos $contabilizador,
        private readonly Outbox $outbox,
        private readonly CalculadoraDevengo $calculadora = new CalculadoraDevengo,
    ) {}

    /** @return array{dias: int, interes: string} */
    public function devengarCredito(int $creditoId, CarbonImmutable $fecha): array
    {
        return DB::transaction(function () use ($creditoId, $fecha): array {
            $credito = $this->libro->bloquearPorId($creditoId);
            if (! $credito->estado->esActivo() || $credito->fecha_desembolso === null) {
                return ['dias' => 0, 'interes' => '0.00'];
            }
            /** @var SaldoCredito $saldo */
            $saldo = SaldoCredito::query()->where('credito_id', $credito->id)->firstOrFail();
            $desde = $saldo->ultimo_devengo ?? $credito->fecha_desembolso;
            if (! $desde->lessThan($fecha)) {
                return ['dias' => 0, 'interes' => '0.00'];
            }

            $version = $this->creditos->versionVigente($credito);
            $vencida = $credito->estado === EstadoCredito::Vencido;
            $tasaIva = $version->iva_sobre_interes ? $version->iva_tasa : Decimal::cero();
            $conceptos = DB::table('conceptos_cuota as cc')->join('cuotas as cu', 'cu.id', '=', 'cc.cuota_id')
                ->where('cc.credito_id', $credito->id)->where('cu.vigente', true)->where('cc.categoria', CategoriaConcepto::InteresOrdinario->value)
                ->where('cu.fecha_vencimiento', '>', $desde->toDateString())->where('cu.fecha_inicio', '<', $fecha->toDateString())
                ->orderBy('cu.numero')
                ->get(['cc.id', 'cc.cuota_id', 'cc.exigible', 'cc.ajustado', 'cc.devengado', 'cu.fecha_inicio', 'cu.fecha_vencimiento']);

            $filas = [];
            $contable = Decimal::monto(0);
            $iva = Decimal::monto(0);
            $ahora = Carbon::now();
            $ultimoUuid = null;
            foreach ($conceptos as $c) {
                $inicio = FechaNegocio::de((string) $c->fecha_inicio);
                $venc = FechaNegocio::de((string) $c->fecha_vencimiento);
                $interes = BigDecimal::of((string) $c->exigible)->plus((string) $c->ajustado);
                if ($inicio->greaterThanOrEqualTo($venc)) {
                    continue;
                }
                $previo = BigDecimal::of((string) $c->devengado);
                $d = $desde->greaterThan($inicio) ? $desde : $inicio;
                $hasta = $fecha->lessThan($venc) ? $fecha : $venc;
                $acumuladoCuota = $previo;
                while ($d->lessThan($hasta)) {
                    $d = $d->addDay();
                    $acum = $this->calculadora->devengarLineal($interes, $inicio->toDateTimeImmutable(), $venc->toDateTimeImmutable(), $d->toDateTimeImmutable())->acumulado;
                    $diario = $acum->minus($acumuladoCuota);
                    $montoContable = Decimal::monto($acum)->minus(Decimal::monto($acumuladoCuota));
                    $ivaDia = Decimal::monto(Decimal::monto($acum)->multipliedBy($tasaIva))->minus(Decimal::monto(Decimal::monto($acumuladoCuota)->multipliedBy($tasaIva)));
                    $ultimoUuid = (string) Str::uuid7();
                    $filas[] = [
                        'uuid' => $ultimoUuid,
                        'empresa_id' => $credito->empresa_id,
                        'credito_id' => $credito->id,
                        'cuota_id' => $c->cuota_id,
                        'fecha' => $d->toDateString(),
                        'tipo' => 'interes',
                        'monto' => (string) Decimal::acumulado($diario),
                        'acumulado_cuota' => (string) Decimal::acumulado($acum),
                        'monto_contable' => (string) $montoContable,
                        'iva_contable' => (string) $ivaDia,
                        'cartera_vencida' => $vencida,
                        'created_at' => $ahora,
                    ];
                    $contable = $contable->plus($montoContable);
                    $iva = $iva->plus($ivaDia);
                    $acumuladoCuota = $acum;
                }
                if (! $acumuladoCuota->isEqualTo($previo)) {
                    DB::update('UPDATE conceptos_cuota SET devengado = ?::numeric, updated_at = ? WHERE id = ?', [(string) Decimal::acumulado($acumuladoCuota), $ahora, $c->id]);
                }
            }
            foreach (array_chunk($filas, 500) as $lote) {
                DB::table('devengos')->insertOrIgnore($lote);
            }

            $this->creditos->asentarMoratorio($credito, $version, $fecha);
            $saldo = $this->libro->recalcularSaldos($credito, $fecha);
            $saldo->forceFill(['ultimo_devengo' => $fecha->toDateString()])->save();

            if ($ultimoUuid !== null) {
                $this->contabilizador->contabilizar($credito, 'interes.devengado', $ultimoUuid, $fecha, [
                    $vencida ? 'interes_cartera_vencida' : 'interes' => $contable,
                    'iva_interes' => $vencida ? Decimal::monto(0) : $iva,
                ], 'Devengo de interés al '.$fecha->toDateString());
            }

            return ['dias' => count($filas), 'interes' => Decimal::texto($contable)];
        });
    }

    /**
     * Traspaso a cartera vencida de los créditos con dias_vencido ≥ umbral (config
     * creditos.dias_traspaso_vencida, 90 por defecto; PENDIENTE DE CONFIRMAR por producto/CNBV).
     */
    public function marcarVencido(int $creditoId, CarbonImmutable $fecha): bool
    {
        return DB::transaction(function () use ($creditoId, $fecha): bool {
            $credito = $this->libro->bloquearPorId($creditoId);
            if ($credito->estado !== EstadoCredito::Vigente) {
                return false;
            }
            $this->creditos->asentarMoratorio($credito, $this->creditos->versionVigente($credito), $fecha);
            $saldo = $this->libro->recalcularSaldos($credito, $fecha);
            if ($saldo->dias_vencido < self::umbralVencida()) {
                return false;
            }
            $importes = [
                'capital' => $saldo->saldo_capital,
                'interes' => Decimal::monto($saldo->saldo_interes),
                'iva_interes' => $saldo->saldo_iva_interes,
                'moratorio' => $saldo->saldo_moratorio,
            ];
            $credito->forceFill(['fecha_traspaso_vencida' => $fecha->toDateString()]);
            $this->libro->cambiarEstado($credito, EstadoCredito::Vencido, "Traspaso a cartera vencida ({$saldo->dias_vencido} días)", null, $fecha);
            $mov = $this->libro->registrar($credito, new DatosMovimiento(
                tipo: TipoMovimientoCredito::TraspasoVencida,
                monto: $saldo->saldo_total,
                fechaValor: $fecha,
                origenTipo: 'traspaso',
                origenUuid: (string) Str::uuid7(),
                metadatos: array_map(fn ($v) => (string) $v, $importes) + ['dias_vencido' => $saldo->dias_vencido],
            ), []);
            $this->contabilizador->contabilizar($credito, 'cartera.traspasada_vencida', $mov->uuid, $fecha, $importes, 'Traspaso a cartera vencida');
            $this->outbox->registrar('creditos.credito_vencido', 'credito', $credito->id, [
                'credito_uuid' => $credito->uuid,
                'numero_contrato' => $credito->numero_contrato,
                'fecha' => $fecha->toDateString(),
                'dias_vencido' => $saldo->dias_vencido,
                'saldo_capital' => (string) $saldo->saldo_capital,
            ]);

            return true;
        });
    }

    public static function umbralVencida(): int
    {
        return (int) config('creditos.dias_traspaso_vencida', 90);
    }

    /** @return LazyCollection<int, int> ids de créditos activos de la empresa en contexto */
    public function activos(): LazyCollection
    {
        return Credito::query()->whereIn('estado', [EstadoCredito::Vigente->value, EstadoCredito::Vencido->value])
            ->orderBy('id')->select('id')->lazyById(500)->map(fn (Credito $c) => $c->id);
    }
}
