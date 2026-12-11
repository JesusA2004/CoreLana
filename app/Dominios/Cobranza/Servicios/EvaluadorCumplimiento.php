<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Enums\EstadoConvenio;
use App\Dominios\Cobranza\Enums\EstadoPromesa;
use App\Dominios\Cobranza\Enums\TipoAlertaCobranza;
use App\Dominios\Cobranza\Modelos\ConvenioPago;
use App\Dominios\Cobranza\Modelos\PagoConvenio;
use App\Dominios\Cobranza\Modelos\PromesaPago;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Evalúa el cumplimiento de promesas y convenios contra los pagos REALES del crédito (fuente de verdad:
 * movimientos_credito de Créditos), nunca sumando importes de eventos (los eventos solo disparan la
 * reevaluación: pagos.pago_aplicado y creditos.pago_aplicado_credito del mismo pago no cuentan doble).
 *
 * Pagado en ventana [desde, hasta] = Σ movimientos tipo `pago` clase PAGO con fecha_valor en la ventana que
 * no hayan sido reversados.
 *
 * Promesa (ventana [fecha_registro, fecha_compromiso + dias_tolerancia]):
 *   pagado ≥ monto → cumplida (en cuanto ocurra, aunque falten días);
 *   al pasar la fecha límite: 0 < pagado < monto → parcial; pagado = 0 → incumplida (ambas alertan).
 * Convenio (ventana desde fecha_inicio): cobertura ACUMULADA en orden de calendario: el pago i está cubierto
 *   si Σ pagado ≥ Σ montos 1..i; un pago no cubierto cuya fecha + tolerancia ya pasó ⇒ incumplido y el
 *   convenio queda ROTO (alerta); todos cubiertos ⇒ CUMPLIDO.
 */
final class EvaluadorCumplimiento
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ServicioAlertasCobranza $alertas,
        private readonly FechaNegocio $fechas,
    ) {}

    public function pagadoEnVentana(int $creditoId, CarbonImmutable $desde, CarbonImmutable $hasta): BigDecimal
    {
        $fila = DB::selectOne(
            "SELECT COALESCE(SUM(m.monto), 0) AS total
               FROM movimientos_credito m
              WHERE m.credito_id = ? AND m.tipo = 'pago' AND COALESCE(m.clase_transaccion, 'PAGO') = 'PAGO'
                AND m.fecha_valor BETWEEN ? AND ?
                AND NOT EXISTS (SELECT 1 FROM movimientos_credito r WHERE r.movimiento_reversado_id = m.id)",
            [$creditoId, $desde->toDateString(), $hasta->toDateString()]
        );

        return Decimal::monto((string) ($fila->total ?? '0'));
    }

    /** Reevalúa promesas pendientes y convenios vigentes de un crédito (al llegar un pago). */
    public function evaluarCredito(int $creditoId, ?CarbonImmutable $hoy = null): void
    {
        $hoy ??= $this->fechas->hoy();
        foreach (PromesaPago::query()->where('credito_id', $creditoId)->where('estado', EstadoPromesa::Pendiente->value)->pluck('id') as $id) {
            $this->evaluarPromesa((int) $id, $hoy);
        }
        foreach (ConvenioPago::query()->where('credito_id', $creditoId)->where('estado', EstadoConvenio::Vigente->value)->pluck('id') as $id) {
            $this->evaluarConvenio((int) $id, $hoy);
        }
    }

    /**
     * Evaluación diaria: promesas cuya fecha límite ya pasó y todos los convenios vigentes.
     *
     * @return array{promesas: int, convenios: int}
     */
    public function evaluarVencidas(?CarbonImmutable $hoy = null): array
    {
        $hoy ??= $this->fechas->hoy();
        $promesas = 0;
        PromesaPago::query()->where('estado', EstadoPromesa::Pendiente->value)
            ->whereRaw('(fecha_compromiso + dias_tolerancia) < ?::date', [$hoy->toDateString()])
            ->orderBy('id')->select('id')->chunkById(200, function ($lote) use ($hoy, &$promesas): void {
                foreach ($lote as $p) {
                    $promesas += $this->evaluarPromesa((int) $p->id, $hoy) !== null ? 1 : 0;
                }
            });

        $convenios = 0;
        ConvenioPago::query()->where('estado', EstadoConvenio::Vigente->value)->orderBy('id')->select('id')
            ->chunkById(200, function ($lote) use ($hoy, &$convenios): void {
                foreach ($lote as $c) {
                    $convenios += $this->evaluarConvenio((int) $c->id, $hoy) !== null ? 1 : 0;
                }
            });

        return ['promesas' => $promesas, 'convenios' => $convenios];
    }

    /** @return EstadoPromesa|null estado nuevo si hubo transición */
    public function evaluarPromesa(int $promesaId, CarbonImmutable $hoy): ?EstadoPromesa
    {
        return DB::transaction(function () use ($promesaId, $hoy): ?EstadoPromesa {
            /** @var PromesaPago|null $p */
            $p = PromesaPago::query()->whereKey($promesaId)->lockForUpdate()->first();
            if ($p === null || $p->estado !== EstadoPromesa::Pendiente) {
                return null;
            }
            $limite = $p->fechaLimite();
            $pagado = $this->pagadoEnVentana($p->credito_id, $p->fecha_registro, $limite);

            $nuevo = match (true) {
                $pagado->isGreaterThanOrEqualTo($p->monto) => EstadoPromesa::Cumplida,
                $hoy->greaterThan($limite) && $pagado->isPositive() => EstadoPromesa::Parcial,
                $hoy->greaterThan($limite) => EstadoPromesa::Incumplida,
                default => null,
            };
            if ($nuevo === null) {
                return null;
            }

            $p->forceFill(['estado' => $nuevo, 'monto_pagado' => $pagado, 'evaluada_en' => Carbon::now()])->save();
            ServicioPromesas::historial($p, EstadoPromesa::Pendiente, $nuevo, null, 'Evaluación automática contra pagos');
            $this->auditoria->registrar('cobranza.promesa.evaluada', $p, ['estado' => 'pendiente'], ['estado' => $nuevo->value, 'monto_pagado' => (string) $pagado]);
            $carga = [
                'version' => 1,
                'promesa_uuid' => $p->uuid,
                'credito_uuid' => (string) DB::table('creditos')->where('id', $p->credito_id)->value('uuid'),
                'estado' => $nuevo->value,
                'monto' => (string) $p->monto,
                'monto_pagado' => (string) $pagado,
                'fecha_compromiso' => $p->fecha_compromiso->toDateString(),
            ];
            $this->outbox->registrar($nuevo === EstadoPromesa::Cumplida ? 'cobranza.promesa_cumplida' : 'cobranza.promesa_incumplida', 'promesa_pago', $p->id, $carga);

            if ($nuevo !== EstadoPromesa::Cumplida) {
                $faltante = $p->monto->minus($pagado);
                $this->alertas->registrar(
                    TipoAlertaCobranza::PromesaIncumplida,
                    'promesa:'.$p->id,
                    ($nuevo === EstadoPromesa::Parcial ? 'Promesa de pago cumplida parcialmente' : 'Promesa de pago incumplida')
                        ." (comprometido {$p->monto}, pagado {$pagado}, faltan {$faltante})",
                    $p->credito_id,
                    $p->registrada_por,
                    $p->sucursal_id,
                    null,
                    ['promesa_uuid' => $p->uuid, 'estado' => $nuevo->value, 'monto' => (string) $p->monto, 'monto_pagado' => (string) $pagado],
                );
            }

            return $nuevo;
        });
    }

    /** @return EstadoConvenio|null estado nuevo si hubo transición */
    public function evaluarConvenio(int $convenioId, CarbonImmutable $hoy): ?EstadoConvenio
    {
        return DB::transaction(function () use ($convenioId, $hoy): ?EstadoConvenio {
            /** @var ConvenioPago|null $c */
            $c = ConvenioPago::query()->whereKey($convenioId)->lockForUpdate()->first();
            if ($c === null || $c->estado !== EstadoConvenio::Vigente) {
                return null;
            }
            $pagado = $this->pagadoEnVentana($c->credito_id, $c->fecha_inicio, CarbonImmutable::parse('2999-12-31'));
            $acumulado = Decimal::cero();
            $roto = false;
            $todos = true;
            /** @var PagoConvenio $pago */
            foreach (PagoConvenio::query()->where('convenio_id', $c->id)->orderBy('numero')->lockForUpdate()->get() as $pago) {
                $disponible = Decimal::max(Decimal::cero(), $pagado->minus($acumulado));
                $cubierto = Decimal::min($pago->monto, $disponible);
                $acumulado = $acumulado->plus($pago->monto);
                $cumplido = $cubierto->isEqualTo($pago->monto);
                $vencido = $hoy->greaterThan($pago->fecha->addDays($c->dias_tolerancia));

                if ($pago->estado === 'pendiente' && ($cumplido || $vencido)) {
                    $pago->forceFill(['estado' => $cumplido ? 'cumplido' : 'incumplido', 'monto_cubierto' => $cubierto, 'evaluado_en' => Carbon::now()])->save();
                }
                $roto = $roto || $pago->estado === 'incumplido';
                $todos = $todos && $pago->estado === 'cumplido';
            }

            $nuevo = $roto ? EstadoConvenio::Roto : ($todos ? EstadoConvenio::Cumplido : null);
            if ($nuevo === null) {
                return null;
            }

            $c->forceFill(['estado' => $nuevo, $nuevo === EstadoConvenio::Roto ? 'roto_en' : 'cumplido_en' => Carbon::now()])->save();
            ServicioConvenios::historial($c, EstadoConvenio::Vigente, $nuevo, null, 'Evaluación automática contra pagos');
            $this->auditoria->registrar('cobranza.convenio.evaluado', $c, ['estado' => 'vigente'], ['estado' => $nuevo->value, 'pagado' => (string) $pagado]);
            $this->outbox->registrar($nuevo === EstadoConvenio::Roto ? 'cobranza.convenio_roto' : 'cobranza.convenio_cumplido', 'convenio_pago', $c->id, [
                'version' => 1, 'convenio_uuid' => $c->uuid, 'folio' => $c->folio,
                'credito_uuid' => (string) DB::table('creditos')->where('id', $c->credito_id)->value('uuid'),
                'estado' => $nuevo->value, 'monto_total' => (string) $c->monto_total, 'pagado' => (string) $pagado,
            ]);
            if ($nuevo === EstadoConvenio::Roto) {
                $this->alertas->registrar(
                    TipoAlertaCobranza::ConvenioRoto,
                    'convenio:'.$c->id,
                    "Convenio de pago {$c->folio} roto (pagado {$pagado} de {$c->monto_total})",
                    $c->credito_id,
                    $c->creado_por,
                    $c->sucursal_id,
                    null,
                    ['convenio_uuid' => $c->uuid, 'folio' => $c->folio, 'pagado' => (string) $pagado],
                );
            }

            return $nuevo;
        });
    }
}
