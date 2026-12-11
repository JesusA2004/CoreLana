<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Datos\DatosMovimiento;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\TipoMovimientoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;

/**
 * Corrida diaria del crédito (job en cola «devengos»): devengo del interés ordinario, moratorio,
 * traspaso a cartera vencida y evaluación del pago sostenido / regreso a vigente.
 *
 *  - Interés: lineal por concepto (ObjetivoDevengo) vía ConciliadorDevengo: una fila de `devengos` por
 *    cuota y día; antes de los días nuevos concilia cada concepto (vigente o reemplazado) a su objetivo
 *    al último día devengado, así un abono a capital, una reestructura o un movimiento con fecha valor
 *    anterior nunca devengan doble ni dejan huecos. Idempotente desde saldos_credito.ultimo_devengo.
 *  - Contabilidad: un evento neto por crédito y corrida (interes.devengado, o interes.devengo_ajustado
 *    si el neto es negativo), con interes | interes_cartera_vencida e iva_interes.
 *  - Moratorio: se recalcula a la fecha desde el vencimiento (CalculoMoratorioCredito) y se asienta la
 *    diferencia.
 */
final class ServicioDevengo
{
    public function __construct(
        private readonly LibroCredito $libro,
        private readonly ServicioCredito $creditos,
        private readonly ContabilizadorCreditos $contabilizador,
        private readonly Outbox $outbox,
        private readonly ConciliadorDevengo $conciliador,
        private readonly PoliticasCartera $politicas,
        private readonly ServicioPagoSostenido $pagoSostenido,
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

            $r = $this->conciliador->devengarDias($credito, $desde, $fecha);

            $this->creditos->asentarMoratorio($credito, $this->creditos->versionVigente($credito), $fecha);
            $saldo = $this->libro->recalcularSaldos($credito, $fecha);
            $saldo->forceFill(['ultimo_devengo' => $fecha->toDateString()])->save();

            $this->conciliador->contabilizarNeto($credito, $fecha, $r['contable'], $r['iva'], $r['uuid'], 'Devengo de interés');

            return ['dias' => $r['dias'], 'interes' => Decimal::texto($r['contable'])];
        });
    }

    /**
     * Traspaso automático a cartera vencida cuando dias_vencido ≥ días de la política de cartera del
     * producto (o de la empresa; 90 por omisión). Cambia el estado con historial, asienta el movimiento
     * traspaso_vencida, contabiliza cartera.traspasada_vencida, emite creditos.credito_vencido y, si la
     * política exige pago sostenido para regresar, abre la observación desde la fecha del traspaso.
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
            $politica = $this->politicas->para($credito);
            if ($saldo->dias_vencido < $politica->dias_traspaso_vencida) {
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
                metadatos: array_map(fn ($v) => (string) $v, $importes) + ['dias_vencido' => $saldo->dias_vencido, 'dias_traspaso_vencida' => $politica->dias_traspaso_vencida],
            ), []);
            $this->contabilizador->contabilizar($credito, 'cartera.traspasada_vencida', $mov->uuid, $fecha, $importes, 'Traspaso a cartera vencida');
            $this->outbox->registrar('creditos.credito_vencido', 'credito', $credito->id, [
                'credito_uuid' => $credito->uuid,
                'numero_contrato' => $credito->numero_contrato,
                'fecha' => $fecha->toDateString(),
                'dias_vencido' => $saldo->dias_vencido,
                'dias_traspaso_vencida' => $politica->dias_traspaso_vencida,
                'saldo_capital' => (string) $saldo->saldo_capital,
            ]);
            if ($politica->regreso_vigente_requiere_pago_sostenido) {
                $this->pagoSostenido->iniciar($credito, 'cartera_vencida', $fecha, $mov->uuid);
            }

            return true;
        });
    }

    /**
     * Evaluación diaria de un crédito activo: traspaso a vencida o, si ya no tiene atraso, pago
     * sostenido y regreso a vigente (las cuotas pagadas por adelantado cuentan al llegar su vencimiento).
     */
    public function evaluarCartera(int $creditoId, CarbonImmutable $fecha): void
    {
        if ($this->marcarVencido($creditoId, $fecha)) {
            return;
        }
        DB::transaction(function () use ($creditoId, $fecha): void {
            $credito = $this->libro->bloquearPorId($creditoId);
            if (! $credito->estado->esActivo() || ! $credito->pago_sostenido_requerido || $credito->pago_sostenido_alcanzado_en !== null) {
                return;
            }
            $saldo = $this->libro->recalcularSaldos($credito, $fecha);
            $this->creditos->evaluarRegresoVigente($credito, $saldo, null);
        });
    }

    /** Días para el traspaso a cartera vencida (política del producto / empresa; 90 por omisión). */
    public function umbralVencida(Credito $credito): int
    {
        return $this->politicas->para($credito)->dias_traspaso_vencida;
    }

    /** @return LazyCollection<int, int> ids de créditos activos de la empresa en contexto */
    public function activos(): LazyCollection
    {
        return Credito::query()->whereIn('estado', [EstadoCredito::Vigente->value, EstadoCredito::Vencido->value])
            ->orderBy('id')->select('id')->lazyById(500)->map(fn (Credito $c) => $c->id);
    }
}
