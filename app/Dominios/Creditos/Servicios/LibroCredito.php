<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Datos\DatosMovimiento;
use App\Dominios\Creditos\Datos\RenglonLibro;
use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\EstadoCuota;
use App\Dominios\Creditos\Enums\TipoMovimientoCredito;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\HistorialEstadoCredito;
use App\Dominios\Creditos\Modelos\MovimientoCredito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Libro del crédito: ÚNICO punto que asienta movimientos y mueve la proyección
 * (conceptos_cuota → cuotas → saldos_credito / saldos_credito_conceptos).
 *
 * Contrato:
 *  - Se invoca dentro de una transacción con la fila del crédito bloqueada (bloquear()).
 *    Orden de bloqueo del sistema: 1) crédito (FOR UPDATE)  2) sesión de caja (dominio Caja)
 *    3) filas hijas. Varios créditos: por id ascendente.
 *  - Los movimientos y sus detalles son inmutables; el importe de cada detalle lleva signo
 *    (los reversos lo niegan), así Σ detalles = proyección (verificable con VerificadorIntegridad).
 *  - Idempotencia: (empresa, tipo, origen_tipo, origen_uuid) es único; existente() permite al
 *    llamador devolver el resultado original sin recalcular.
 */
final class LibroCredito
{
    private const COLUMNA_EFECTO = ['cargo' => 'exigible', 'pago' => 'pagado', 'condonacion' => 'condonado', 'ajuste' => 'ajustado'];

    public function __construct(
        private readonly FechaNegocio $fechas,
        private readonly CotizadorCredito $cotizador,
        private readonly ConciliadorDevengo $devengo,
    ) {}

    public function bloquear(string $creditoUuid): Credito
    {
        $this->exigirTransaccion();

        /** @var Credito|null $credito */
        $credito = Credito::query()->where('uuid', $creditoUuid)->lockForUpdate()->first();

        return $credito ?? throw ErrorCredito::noEncontrado();
    }

    public function bloquearPorId(int $creditoId): Credito
    {
        $this->exigirTransaccion();

        /** @var Credito|null $credito */
        $credito = Credito::query()->whereKey($creditoId)->lockForUpdate()->first();

        return $credito ?? throw ErrorCredito::noEncontrado();
    }

    public function existente(Credito $credito, TipoMovimientoCredito $tipo, string $origenTipo, string $origenUuid): ?MovimientoCredito
    {
        /** @var MovimientoCredito|null $m */
        $m = MovimientoCredito::query()
            ->where('credito_id', $credito->id)
            ->where('tipo', $tipo->value)
            ->where('origen_tipo', $origenTipo)
            ->where('origen_uuid', $origenUuid)
            ->first();

        return $m;
    }

    /**
     * @param  list<RenglonLibro>  $renglones
     */
    public function registrar(Credito $credito, DatosMovimiento $d, array $renglones): MovimientoCredito
    {
        $this->exigirTransaccion();

        $aplicado = Decimal::cero();
        foreach ($renglones as $r) {
            if (in_array($r->efecto, ['pago', 'condonacion'], true)) {
                $aplicado = $aplicado->plus($r->monto);
            }
        }

        $diasAtraso = SaldoCredito::query()->where('credito_id', $credito->id)->value('dias_atraso');

        // Devengo: un ajuste sobre el interés ordinario (reemplazo de calendario, liquidación anticipada,
        // capitalización) congela su devengo en la fecha valor; el reverso restaura lo congelado.
        $metadatos = $d->metadatos;
        if ($d->movimientoReversadoId !== null) {
            /** @var MovimientoCredito|null $original */
            $original = MovimientoCredito::query()->find($d->movimientoReversadoId);
            $previos = $original?->metadatos['devengo_congelado'] ?? null;
            if (is_array($previos) && $previos !== []) {
                $this->devengo->restaurar($previos);
            }
        } else {
            $congelados = [];
            foreach ($renglones as $r) {
                if ($r->efecto === 'ajuste' && $r->concepto !== null && $r->concepto->categoria === CategoriaConcepto::InteresOrdinario && ! isset($congelados[$r->concepto->id])) {
                    $previo = $this->devengo->congelar($r->concepto->id, $d->fechaValor);
                    if ($previo !== null) {
                        $congelados[$r->concepto->id] = $previo;
                    }
                }
            }
            if ($congelados !== []) {
                $metadatos = ($metadatos ?? []) + ['devengo_congelado' => $congelados];
            }
        }

        /** @var MovimientoCredito $movimiento */
        $movimiento = MovimientoCredito::query()->create([
            'credito_id' => $credito->id,
            'tipo' => $d->tipo,
            'clase_transaccion' => $d->clase,
            'operacion' => $d->operacion,
            'monto' => Decimal::monto($d->monto),
            'monto_aplicado' => Decimal::monto($aplicado->abs()),
            'excedente' => Decimal::monto($d->excedente ?? Decimal::cero()),
            'estrategia_excedente' => $d->estrategiaExcedente,
            'fecha_valor' => $d->fechaValor->toDateString(),
            'registrado_en' => Carbon::now(),
            'operado_por' => $d->operadoPor,
            'caja_id' => $d->cajaId,
            'sesion_caja_id' => $d->sesionCajaId,
            'ruta_id' => $d->rutaId ?? $credito->ruta_id,
            'cobertura_id' => $d->coberturaId,
            'origen_tipo' => $d->origenTipo,
            'origen_uuid' => $d->origenUuid,
            'movimiento_reversado_id' => $d->movimientoReversadoId,
            'motivo' => $d->motivo !== null ? mb_substr($d->motivo, 0, 500) : null,
            'autorizado_por' => $d->autorizadoPor,
            'dias_atraso_contrato' => $diasAtraso !== null ? (int) $diasAtraso : null,
            'metadatos' => $metadatos,
        ]);

        $filas = [];
        $cambios = [];
        $ahora = Carbon::now();
        foreach ($renglones as $r) {
            if ($r->monto->isZero()) {
                continue;
            }
            $concepto = $r->concepto;
            if ($r->efecto !== 'saldo_a_favor' && $concepto === null) {
                throw new LogicException("El efecto {$r->efecto} requiere concepto de cuota.");
            }
            $categoria = $concepto !== null ? $concepto->categoria->value : ($r->categoria ?? CategoriaConcepto::Capital)->value;
            $filas[] = [
                'empresa_id' => $credito->empresa_id,
                'movimiento_id' => $movimiento->id,
                'credito_id' => $credito->id,
                'cuota_id' => $concepto?->cuota_id,
                'concepto_cuota_id' => $concepto?->id,
                'categoria' => $r->efecto === 'saldo_a_favor' ? 'saldo_a_favor' : $categoria,
                'tipo_concepto' => $concepto?->tipo_concepto->value,
                'efecto' => $r->efecto,
                'monto' => (string) Decimal::monto($r->monto),
                'es_pago_adelantado' => $r->esPagoAdelantado,
                'dias_vencido_cuota' => $r->diasVencidoCuota,
                'created_at' => $ahora,
            ];
            if ($concepto !== null) {
                $columna = self::COLUMNA_EFECTO[$r->efecto] ?? throw new LogicException("Efecto desconocido {$r->efecto}");
                $cambios[$concepto->id][$columna] = ($cambios[$concepto->id][$columna] ?? Decimal::cero())->plus($r->monto);
            }
        }

        foreach (array_chunk($filas, 500) as $lote) {
            DB::table('detalles_movimiento_credito')->insert($lote);
        }

        foreach ($cambios as $conceptoId => $columnas) {
            $sets = [];
            $valores = [];
            foreach ($columnas as $columna => $delta) {
                $sets[] = "{$columna} = {$columna} + ?::numeric";
                $valores[] = (string) Decimal::monto($delta);
            }
            $valores[] = $ahora;
            $valores[] = $conceptoId;
            $valores[] = $credito->id;
            try {
                DB::update('UPDATE conceptos_cuota SET '.implode(', ', $sets).', updated_at = ? WHERE id = ? AND credito_id = ?', $valores);
            } catch (Throwable $e) {
                throw new ErrorCredito('saldo_negativo', 'La operación dejaría un concepto de cuota con saldo negativo o inválido.', ['concepto_cuota_id' => $conceptoId], 409);
            }
        }

        return $movimiento;
    }

    /**
     * Cuotas vigentes del crédito con sus conceptos (orden por número).
     *
     * @return Collection<int, Cuota>
     */
    public function cuotasVigentes(Credito $credito): Collection
    {
        return Cuota::query()->with('conceptos')
            ->where('credito_id', $credito->id)->where('vigente', true)
            ->orderBy('numero')->get();
    }

    /**
     * Recalcula estado de cuotas y la fotografía de saldos a la fecha de referencia.
     * $fechaValor: fecha que se registra como pagada_en en las cuotas que quedan liquidadas.
     */
    public function recalcularSaldos(Credito $credito, ?CarbonImmutable $fechaReferencia = null, ?CarbonImmutable $fechaValor = null): SaldoCredito
    {
        $this->exigirTransaccion();
        $fecha = $fechaReferencia ?? $this->fechaReferencia($credito);
        $f = $fecha->toDateString();
        $ahora = Carbon::now();

        // 1) Estado de cada cuota vigente.
        $cuotas = DB::select(
            "SELECT cu.id, cu.numero, cu.fecha_vencimiento, cu.fecha_limite, cu.estado, cu.pagada_en,
                    COALESCE(SUM(cc.saldo), 0) AS saldo, COALESCE(SUM(cc.pagado), 0) AS pagado, COALESCE(SUM(cc.condonado), 0) AS condonado,
                    COALESCE(SUM(CASE WHEN cc.categoria = 'capital' THEN cc.saldo ELSE 0 END), 0) AS saldo_capital
               FROM cuotas cu LEFT JOIN conceptos_cuota cc ON cc.cuota_id = cu.id
              WHERE cu.credito_id = ? AND cu.vigente
              GROUP BY cu.id ORDER BY cu.numero",
            [$credito->id]
        );

        $metricas = [];
        $totales = 0;
        $pagadas = 0;
        $vencidas = 0;
        $pendientes = 0;
        $siguiente = null;
        foreach ($cuotas as $c) {
            $totales++;
            $saldo = BigDecimal::of((string) $c->saldo);
            $venc = FechaNegocio::de((string) $c->fecha_vencimiento);
            $estado = $this->estadoCuota($saldo, BigDecimal::of((string) $c->pagado), BigDecimal::of((string) $c->condonado), $venc->lessThan($fecha));
            $pagadaEn = $c->pagada_en;
            if (in_array($estado, [EstadoCuota::Pagada, EstadoCuota::Condonada], true)) {
                $pagadas++;
                if ($estado === EstadoCuota::Pagada && $pagadaEn === null) {
                    $pagadaEn = ($fechaValor ?? $fecha)->toDateString();
                }
            } else {
                $pagadaEn = null;
                $pendientes++;
                $siguiente ??= $c;
                if ($estado === EstadoCuota::Vencida) {
                    $vencidas++;
                }
            }
            if ($estado->value !== $c->estado || $pagadaEn !== $c->pagada_en) {
                DB::update('UPDATE cuotas SET estado = ?, pagada_en = ?, updated_at = ? WHERE id = ?', [$estado->value, $pagadaEn, $ahora, $c->id]);
            }
            $metricas[] = [
                'fecha_vencimiento' => $venc,
                'fecha_limite' => FechaNegocio::de((string) $c->fecha_limite),
                'saldo' => $saldo,
                'saldo_capital' => BigDecimal::of((string) $c->saldo_capital),
            ];
        }

        // 2) Saldos por categoría.
        $porCategoria = DB::select(
            'SELECT cc.categoria, SUM(cc.exigible) AS total, SUM(cc.pagado) AS pagado, SUM(cc.condonado) AS condonado,
                    SUM(cc.ajustado) AS ajustado, SUM(cc.saldo) AS saldo, SUM(cc.devengado) AS devengado,
                    SUM(CASE WHEN cu.vigente AND cu.fecha_vencimiento < ?::date THEN cc.saldo ELSE 0 END) AS atrasado
               FROM conceptos_cuota cc JOIN cuotas cu ON cu.id = cc.cuota_id
              WHERE cc.credito_id = ?
              GROUP BY cc.categoria',
            [$f, $credito->id]
        );

        $cero = Decimal::monto(0);
        $h = array_fill_keys(SaldoCredito::MONTOS, $cero);
        $devengado = Decimal::acumulado(0);
        $filasCategoria = [];
        foreach ($porCategoria as $fila) {
            $cat = CategoriaConcepto::from((string) $fila->categoria);
            $total = BigDecimal::of((string) $fila->total);
            $saldo = BigDecimal::of((string) $fila->saldo);
            $atrasado = BigDecimal::of((string) $fila->atrasado);
            $pendiente = $saldo->minus($atrasado);
            $h['total_exigible'] = $h['total_exigible']->plus($total);
            $h['total_pagado'] = $h['total_pagado']->plus((string) $fila->pagado);
            $h['total_condonado'] = $h['total_condonado']->plus((string) $fila->condonado);
            $h['total_ajustado'] = $h['total_ajustado']->plus((string) $fila->ajustado);
            $h['saldo_total'] = $h['saldo_total']->plus($saldo);
            $h['saldo_'.$cat->grupoSaldo()] = $h['saldo_'.$cat->grupoSaldo()]->plus($saldo);
            $h['saldo_pendiente'] = $h['saldo_pendiente']->plus($pendiente);
            $h['saldo_atrasado'] = $h['saldo_atrasado']->plus($atrasado);
            if ($cat === CategoriaConcepto::Capital) {
                $h['capital_vigente'] = $pendiente;
                $h['capital_atrasado'] = $atrasado;
            }
            if (in_array($cat, [CategoriaConcepto::Capital, CategoriaConcepto::InteresOrdinario, CategoriaConcepto::IvaInteresOrdinario], true)) {
                $h['saldo_vencido_mora'] = $h['saldo_vencido_mora']->plus($atrasado);
            }
            if (in_array($cat, [CategoriaConcepto::InteresMoratorio, CategoriaConcepto::IvaInteresMoratorio], true)) {
                $h['saldo_vencido_mora'] = $h['saldo_vencido_mora']->plus($saldo);
            }
            if ($cat === CategoriaConcepto::InteresOrdinario) {
                $devengado = BigDecimal::of((string) $fila->devengado);
            }
            $filasCategoria[] = [
                'empresa_id' => $credito->empresa_id,
                'credito_id' => $credito->id,
                'categoria' => $cat->value,
                'total' => (string) $total->toScale(2),
                'pagado' => (string) BigDecimal::of((string) $fila->pagado)->toScale(2),
                'condonado' => (string) BigDecimal::of((string) $fila->condonado)->toScale(2),
                'ajustado' => (string) BigDecimal::of((string) $fila->ajustado)->toScale(2),
                'saldo' => (string) $saldo->toScale(2),
                'pendiente' => (string) $pendiente->toScale(2),
                'atrasado' => (string) $atrasado->toScale(2),
                'devengado' => (string) BigDecimal::of((string) $fila->devengado)->toScale(12),
                'updated_at' => $ahora,
            ];
        }
        if ($filasCategoria !== []) {
            DB::table('saldos_credito_conceptos')->upsert($filasCategoria, ['credito_id', 'categoria'], ['total', 'pagado', 'condonado', 'ajustado', 'saldo', 'pendiente', 'atrasado', 'devengado', 'updated_at']);
        }

        // 3) Pagos, saldo a favor y última transacción.
        $sinReverso = 'NOT EXISTS (SELECT 1 FROM movimientos_credito r WHERE r.movimiento_reversado_id = m.id)';
        $ultimoPago = DB::selectOne("SELECT m.fecha_valor, m.monto FROM movimientos_credito m WHERE m.credito_id = ? AND m.tipo = 'pago' AND {$sinReverso} ORDER BY m.fecha_valor DESC, m.id DESC LIMIT 1", [$credito->id]);
        $primerPago = DB::selectOne("SELECT MIN(m.fecha_valor) AS f, COALESCE(SUM(m.excedente), 0) AS excedente FROM movimientos_credito m WHERE m.credito_id = ? AND m.tipo = 'pago' AND {$sinReverso}", [$credito->id]);
        $ultimaTransaccion = DB::selectOne('SELECT MAX(fecha_valor) AS f FROM movimientos_credito WHERE credito_id = ?', [$credito->id]);
        $aFavor = DB::selectOne("SELECT COALESCE(SUM(monto), 0) AS s FROM detalles_movimiento_credito WHERE credito_id = ? AND efecto = 'saldo_a_favor'", [$credito->id]);
        $h['saldo_a_favor'] = BigDecimal::of((string) $aFavor->s);
        $h['excedente_pagado'] = BigDecimal::of((string) $primerPago->excedente);

        $dias = MetricasDias::calcular($metricas, $fecha);

        /** @var SaldoCredito|null $saldo */
        $saldo = SaldoCredito::query()->where('credito_id', $credito->id)->first();
        $saldo ??= new SaldoCredito(['credito_id' => $credito->id]);
        $atributos = [];
        foreach ($h as $columna => $valor) {
            $atributos[$columna] = Decimal::monto($valor);
        }
        $saldo->forceFill($atributos + [
            'version' => ($saldo->exists ? $saldo->version : 0) + 1,
            'calculado_al' => $f,
            'interes_devengado' => Decimal::acumulado($devengado),
            'cuotas_totales' => $totales,
            'cuotas_pagadas' => $pagadas,
            'cuotas_vencidas' => $vencidas,
            'cuotas_pendientes' => $pendientes,
            'numero_siguiente_pago' => $siguiente?->numero,
            'fecha_siguiente_pago' => $siguiente?->fecha_vencimiento,
            'fecha_primer_pago_realizado' => $primerPago->f,
            'fecha_ultimo_pago' => $ultimoPago?->fecha_valor,
            'monto_ultimo_pago' => $ultimoPago !== null ? Decimal::monto((string) $ultimoPago->monto) : null,
            'fecha_ultima_transaccion' => $ultimaTransaccion->f,
            'saldo_liquidar' => $credito->estado->esActivo() && $h['saldo_total']->isPositive() ? $this->cotizador->totalLiquidacion($credito, $fecha) : ($credito->estado === EstadoCredito::PendienteDesembolso ? null : $cero),
        ] + $dias);
        $saldo->save();

        return $saldo;
    }

    /**
     * Transición de estado validada por la máquina de estados + historial inmutable.
     *
     * @param  array<string, mixed>  $cambios  columnas adicionales del crédito
     * @param  array<string, mixed>|null  $metadatos
     */
    public function cambiarEstado(Credito $credito, EstadoCredito $destino, string $motivo, ?int $usuarioId = null, ?CarbonImmutable $fechaValor = null, array $cambios = [], ?array $metadatos = null): void
    {
        $origen = $credito->estado;
        if (! $origen->puedePasarA($destino)) {
            throw ErrorCredito::transicionInvalida($origen->value, $destino->value);
        }
        $credito->forceFill($cambios + ['estado' => $destino, 'estado_cambiado_en' => Carbon::now()])->save();

        HistorialEstadoCredito::query()->create([
            'credito_id' => $credito->id,
            'estado_anterior' => $origen->value,
            'estado_nuevo' => $destino->value,
            'subestatus' => $credito->subestatus,
            'motivo' => mb_substr($motivo, 0, 500),
            'usuario_id' => $usuarioId,
            'fecha_valor' => $fechaValor?->toDateString(),
            'metadatos' => $metadatos,
            'ocurrido_en' => Carbon::now(),
        ]);
    }

    /** Primer renglón del historial (alta en pendiente_desembolso). */
    public function cambiarEstadoInicial(Credito $credito, ?int $usuarioId): void
    {
        HistorialEstadoCredito::query()->create([
            'credito_id' => $credito->id,
            'estado_anterior' => null,
            'estado_nuevo' => $credito->estado->value,
            'motivo' => 'Alta desde originación',
            'usuario_id' => $usuarioId,
            'ocurrido_en' => Carbon::now(),
        ]);
    }

    /** Fecha de referencia por defecto: hoy (zona de la empresa), nunca antes del desembolso. */
    public function fechaReferencia(Credito $credito): CarbonImmutable
    {
        $hoy = $this->fechas->hoy();
        $desembolso = $credito->fecha_desembolso;

        return $desembolso !== null && $desembolso->greaterThan($hoy) ? $desembolso : $hoy;
    }

    private function estadoCuota(BigDecimal $saldo, BigDecimal $pagado, BigDecimal $condonado, bool $vencida): EstadoCuota
    {
        if (! $saldo->isPositive()) {
            return $pagado->isPositive() || ! $condonado->isPositive() ? EstadoCuota::Pagada : EstadoCuota::Condonada;
        }
        if ($vencida) {
            return EstadoCuota::Vencida;
        }

        return $pagado->isPositive() || $condonado->isPositive() ? EstadoCuota::Parcial : EstadoCuota::Pendiente;
    }

    private function exigirTransaccion(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Las operaciones del libro del crédito deben ejecutarse dentro de una transacción.');
        }
    }
}
