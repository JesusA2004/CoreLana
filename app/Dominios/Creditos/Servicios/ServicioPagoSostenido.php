<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Pago sostenido (criterio CNBV) tras una reestructura o un traspaso a cartera vencida.
 *
 *  - iniciar(): abre la observación desde la fecha efectiva (pago_sostenido_desde) y fija el capital
 *    base. Solo cuentan las cuotas con vencimiento POSTERIOR a esa fecha.
 *  - evaluar(F): racha = cuotas consecutivas (por vencimiento ≤ F) totalmente pagadas a tiempo
 *    (pagada_en ≤ fecha_limite = vencimiento + tolerancia). Una cuota cuya fecha límite pasó sin pagarse
 *    completa (o condonada) reinicia la racha. Criterios de la política (PoliticasCartera):
 *      periodos   : racha ≥ pago_sostenido_periodos            (0 = no se exige)
 *      % capital  : (capital_base − saldo_capital) / capital_base ≥ porcentaje (0 = no se exige)
 *      modo       : todos | cualquiera de los criterios habilitados
 *    y además sin atraso (dias_vencido = 0). Al cumplirse: pago_sostenido_alcanzado_en = F y outbox
 *    creditos.pago_sostenido_alcanzado (una sola vez). La bandera se expone en la API y la consumen
 *    Regulatorio/Riesgos; ServicioCredito la exige para regresar de cartera vencida a vigente.
 */
final class ServicioPagoSostenido
{
    public function __construct(
        private readonly PoliticasCartera $politicas,
        private readonly Outbox $outbox,
        private readonly Auditoria $auditoria,
    ) {}

    /** Requiere el crédito bloqueado y la fotografía de saldos al día. */
    public function iniciar(Credito $credito, string $motivo, CarbonImmutable $desde, ?string $origenUuid = null): void
    {
        $capital = SaldoCredito::query()->where('credito_id', $credito->id)->value('saldo_capital');
        $credito->forceFill([
            'pago_sostenido_requerido' => true,
            'pago_sostenido_motivo' => $motivo,
            'pago_sostenido_desde' => $desde->toDateString(),
            'pago_sostenido_capital_base' => Decimal::monto((string) ($capital ?? '0')),
            'pagos_sostenidos_consecutivos' => 0,
            'pago_sostenido_alcanzado_en' => null,
        ])->save();
        $politica = $this->politicas->para($credito);
        $this->auditoria->registrar('creditos.pago_sostenido.iniciado', $credito, null, ['motivo' => $motivo, 'desde' => $desde->toDateString()], ['origen_uuid' => $origenUuid]);
        $this->outbox->registrar('creditos.pago_sostenido_iniciado', 'credito', $credito->id, [
            'credito_uuid' => $credito->uuid,
            'numero_contrato' => $credito->numero_contrato,
            'motivo' => $motivo,
            'desde' => $desde->toDateString(),
            'periodos_requeridos' => $politica->pago_sostenido_periodos,
            'porcentaje_capital_requerido' => (string) $politica->pago_sostenido_porcentaje_capital,
            'modo' => $politica->pago_sostenido_modo,
            'origen_uuid' => $origenUuid,
        ]);
    }

    /** Evalúa a la fecha F. Devuelve true si el pago sostenido está alcanzado (ahora o antes). */
    public function evaluar(Credito $credito, CarbonImmutable $fecha, SaldoCredito $saldo): bool
    {
        if (! $credito->pago_sostenido_requerido || $credito->pago_sostenido_desde === null) {
            return false;
        }
        if ($credito->pago_sostenido_alcanzado_en !== null) {
            return true;
        }
        $r = $this->medir($credito, $fecha, $saldo);
        if ($r['racha'] !== $credito->pagos_sostenidos_consecutivos) {
            $credito->forceFill(['pagos_sostenidos_consecutivos' => $r['racha']])->save();
        }
        if (! $r['cumple']) {
            return false;
        }
        $credito->forceFill(['pago_sostenido_alcanzado_en' => $fecha->toDateString()])->save();
        $this->auditoria->registrar('creditos.pago_sostenido.alcanzado', $credito, null, ['fecha' => $fecha->toDateString(), 'consecutivos' => $r['racha']]);
        $this->outbox->registrar('creditos.pago_sostenido_alcanzado', 'credito', $credito->id, [
            'credito_uuid' => $credito->uuid,
            'numero_contrato' => $credito->numero_contrato,
            'motivo' => $credito->pago_sostenido_motivo,
            'desde' => $credito->pago_sostenido_desde->toDateString(),
            'fecha' => $fecha->toDateString(),
            'pagos_consecutivos' => $r['racha'],
            'porcentaje_capital_pagado' => $r['porcentaje'],
            'estado_credito' => $credito->estado->value,
            'sucursal_id' => $credito->sucursal_id,
        ]);

        return true;
    }

    /** @return array<string, mixed> bandera para API / reportes regulatorios y de riesgo */
    public function estado(Credito $credito): array
    {
        $politica = $this->politicas->para($credito);

        return [
            'requerido' => $credito->pago_sostenido_requerido,
            'motivo' => $credito->pago_sostenido_motivo,
            'desde' => $credito->pago_sostenido_desde?->toDateString(),
            'periodos_requeridos' => $politica->pago_sostenido_periodos,
            'porcentaje_capital_requerido' => (string) $politica->pago_sostenido_porcentaje_capital,
            'modo' => $politica->pago_sostenido_modo,
            'pagos_consecutivos' => $credito->pagos_sostenidos_consecutivos,
            'alcanzado' => $credito->pago_sostenido_alcanzado_en !== null,
            'alcanzado_en' => $credito->pago_sostenido_alcanzado_en?->toDateString(),
            'pendiente' => $credito->pago_sostenido_requerido && $credito->pago_sostenido_alcanzado_en === null,
        ];
    }

    /** @return array{racha: int, porcentaje: string, cumple: bool} */
    private function medir(Credito $credito, CarbonImmutable $fecha, SaldoCredito $saldo): array
    {
        $desde = $credito->pago_sostenido_desde;
        $cuotas = DB::select(
            'SELECT cu.fecha_vencimiento, cu.fecha_limite, cu.estado, cu.pagada_en, COALESCE(SUM(cc.saldo), 0) AS saldo
               FROM cuotas cu LEFT JOIN conceptos_cuota cc ON cc.cuota_id = cu.id
              WHERE cu.credito_id = ? AND cu.vigente AND cu.fecha_vencimiento > ?::date AND cu.fecha_vencimiento <= ?::date
              GROUP BY cu.id ORDER BY cu.fecha_vencimiento, cu.numero',
            [$credito->id, $desde?->toDateString(), $fecha->toDateString()]
        );
        $racha = 0;
        foreach ($cuotas as $c) {
            $aTiempo = ! BigDecimal::of((string) $c->saldo)->isPositive() && $c->estado === 'pagada'
                && $c->pagada_en !== null && (string) $c->pagada_en <= (string) $c->fecha_limite;
            if ($aTiempo) {
                $racha++;
            } elseif ((string) $c->fecha_limite < $fecha->toDateString()) {
                $racha = 0;
            } else {
                break;
            }
        }
        $politica = $this->politicas->para($credito);
        $base = $credito->pago_sostenido_capital_base ?? Decimal::monto(0);
        $porcentaje = $base->isPositive()
            ? Decimal::max($base->minus($saldo->saldo_capital), Decimal::cero())->dividedBy($base, 12, RoundingMode::Down)
            : BigDecimal::zero()->toScale(12);
        $criterios = [];
        if ($politica->pago_sostenido_periodos > 0) {
            $criterios[] = $racha >= $politica->pago_sostenido_periodos;
        }
        if ($politica->pago_sostenido_porcentaje_capital->isPositive()) {
            $criterios[] = ! $porcentaje->isLessThan($politica->pago_sostenido_porcentaje_capital);
        }
        $cumple = $criterios !== [] && ($politica->pago_sostenido_modo === 'cualquiera' ? in_array(true, $criterios, true) : ! in_array(false, $criterios, true));

        return ['racha' => $racha, 'porcentaje' => (string) $porcentaje, 'cumple' => $cumple && $saldo->dias_vencido === 0];
    }
}
