<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Procesadores;

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Migracion\Enums\TipoMapeo;
use App\Dominios\Migracion\Modelos\FilaMigracion;
use App\Dominios\Migracion\Modelos\LoteMigracion;
use App\Dominios\Migracion\Servicios\Normalizador;
use App\Dominios\Migracion\Servicios\Plantillas;
use App\Dominios\Migracion\Servicios\ResolutorMapeos;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fuentes de REFERENCIA (no tocan el libro de créditos):
 *  - colocacion → colocaciones_migracion (originación histórica: fechas, montos, descuentos). La cartera
 *    usa «$ Desembolsado» como desembolso neto del crédito migrado si se cargó antes.
 *  - cobranza → pagos_historicos_migracion (Ingresos Cobranza de Lendus) para reportes y KPIs
 *    históricos. Nunca se re-aplican: los saldos de apertura ya los incluyen.
 * Se ligan al crédito de CoreLana por número de contrato (ahora o cuando se migre la cartera).
 * Revertir borra las filas de referencia del lote (no son movimientos financieros).
 */
final class ProcesadorReferencia extends BaseProcesador
{
    public const TRANSACCIONES = ['PAGO', 'DESCUENTO', 'CONDONACION', 'AJUSTE', 'BONIFICACION', 'CASTIGO', 'REVERSO', 'SALDO_FAVOR'];

    public function __construct(private readonly string $tipo) {}

    public function tipoPrincipal(): string
    {
        return $this->tipo;
    }

    private function tabla(): string
    {
        return $this->tipo === 'colocacion' ? 'colocaciones_migracion' : 'pagos_historicos_migracion';
    }

    public function validar(LoteMigracion $lote, ResolutorMapeos $mapeos): void
    {
        $duplicados = $this->tipo === 'colocacion'
            ? FilaMigracion::query()->where('lote_id', $lote->id)->where('tipo_registro', 'colocacion')->whereNotNull('clave')->groupBy('clave')->havingRaw('count(*) > 1')->pluck('clave')->all()
            : [];
        foreach ($this->filas($lote, $this->tipo) as $fila) {
            $d = $fila->datos;
            $err = [];
            $adv = [];
            $n = ['contrato' => $fila->clave];
            if ($fila->clave === null) {
                self::nota($err, 'contrato', 'requerido', 'Falta el número de contrato.');
            } elseif (in_array($fila->clave, $duplicados, true)) {
                self::nota($err, 'contrato', 'contrato_duplicado', 'El contrato aparece más de una vez en el archivo.');
            }
            $n['sucursal_id'] = $mapeos->id(TipoMapeo::Sucursal, $d['oficina'] ?? null);
            $n['usuario_id'] = $mapeos->id(TipoMapeo::Usuario, $d['promotor'] ?? null);
            if (($d['promotor'] ?? null) !== null && $n['usuario_id'] === null) {
                self::nota($adv, 'promotor', 'promotor_sin_mapeo', 'El promotor no tiene usuario mapeado: el KPI histórico queda sin persona.');
            }
            $montos = $this->tipo === 'colocacion'
                ? ['monto_desembolsado' => true, 'desembolsado' => false, 'interes' => false, 'impuesto' => false, 'adeudo_total' => false, 'garantia' => false, 'seguro' => false, 'apertura' => false, 'descuento_refinanciamiento' => false, 'descuento_subproductos' => false, 'descuento_personalizado' => false]
                : array_fill_keys(Plantillas::COMPONENTES_COBRANZA, false) + ['total' => true];
            foreach ($montos as $campo => $obligatorio) {
                $v = $obligatorio ? Normalizador::monto($d[$campo] ?? null) : (($d[$campo] ?? null) === null ? null : Normalizador::monto($d[$campo]));
                if (($obligatorio && $v === null) || (($d[$campo] ?? null) !== null && $v === null)) {
                    self::nota($err, $campo, 'formato', 'Monto inválido.');
                }
                $n[$campo] = $v;
            }
            if ($this->tipo === 'colocacion') {
                $n['fecha_desembolso'] = Normalizador::fecha($d['fecha_desembolso'] ?? null);
                if ($n['fecha_desembolso'] === null) {
                    self::nota($err, 'fecha_desembolso', 'formato', 'Fecha de desembolso inválida.');
                }
                $n['fecha_primer_pago'] = Normalizador::fecha($d['fecha_primer_pago'] ?? null);
                $n['fecha_vencimiento'] = Normalizador::fecha($d['fecha_vencimiento'] ?? null);
                $n['numero_pagos'] = Normalizador::entero($d['no_pagos'] ?? null);
                $n['periodicidad'] = $mapeos->valor(TipoMapeo::Frecuencia, $d['periodicidad'] ?? null);
                [$n['tasa_anual']] = Normalizador::tasa($d['tasa_anual'] ?? null);
                $n['producto'] = Normalizador::codigo($d['producto'] ?? null);
                $n['origen_credito'] = Normalizador::codigo($d['origen_credito'] ?? null);
                $n['metodo_desembolso'] = Normalizador::codigo($d['metodo_desembolso'] ?? null);
                $neto = $n['desembolsado'] ?? null;
                $bruto = $n['monto_desembolsado'] ?? null;
                if (is_string($neto) && is_string($bruto) && BigDecimal::of($neto)->isGreaterThan($bruto)) {
                    self::nota($adv, 'desembolsado', 'neto_mayor', '«$ Desembolsado» es mayor que el monto desembolsado.');
                }
            } else {
                $n['fecha_transaccion'] = Normalizador::fecha($d['fecha_transaccion'] ?? null);
                if ($n['fecha_transaccion'] === null) {
                    self::nota($err, 'fecha_transaccion', 'formato', 'Fecha de transacción inválida.');
                }
                $n['fecha_cuota'] = Normalizador::fecha($d['fecha_cuota'] ?? null);
                $n['numero_cuota'] = Normalizador::entero($d['numero_cuota'] ?? null);
                $n['transaccion'] = Normalizador::codigo($d['transaccion'] ?? null);
                if (! in_array($n['transaccion'], self::TRANSACCIONES, true)) {
                    self::nota($adv, 'transaccion', 'transaccion_desconocida', 'Clase de transacción no reconocida: se conserva tal cual.');
                }
                $n['operacion'] = Normalizador::codigo($d['operacion'] ?? null);
                $n['concepto'] = Normalizador::codigo($d['concepto'] ?? null);
                $n['estatus_pago'] = Normalizador::codigo($d['estatus_pago'] ?? null);
                $n['dias_atraso'] = Normalizador::entero($d['dias_atraso'] ?? null);
                $n['dias_vencidos_pago'] = Normalizador::entero($d['dias_vencidos_pago'] ?? null);
                $suma = Decimal::monto(0);
                foreach (Plantillas::COMPONENTES_COBRANZA as $c) {
                    if (is_string($n[$c] ?? null)) {
                        $suma = $suma->plus($n[$c]);
                    }
                }
                $total = $n['total'] ?? null;
                if (is_string($total) && ! $suma->isEqualTo($total)) {
                    self::nota($err, 'total', 'suma_componentes', "La suma de los componentes ({$suma}) no es igual al Total ({$total}).");
                }
            }
            $this->guardar($fila, $n, $err, $adv);
        }
    }

    public function aplicarFila(LoteMigracion $lote, FilaMigracion $fila, User $usuario, ResolutorMapeos $mapeos): void
    {
        $n = $fila->normalizado;
        $creditoId = DB::table('creditos')->where('empresa_id', $lote->empresa_id)->where('numero_contrato', $fila->clave)
            ->where('estado', '<>', EstadoCredito::Cancelado->value)->value('id');
        $m = fn (string $c): string => (string) ($n[$c] ?? '0.00');
        $comun = [
            'empresa_id' => $lote->empresa_id, 'lote_id' => $lote->id, 'fila_id' => $fila->id,
            'numero_contrato' => (string) $fila->clave, 'credito_id' => $creditoId, 'sucursal_id' => $n['sucursal_id'] ?? null,
            'created_at' => Carbon::now(),
        ];
        if ($this->tipo === 'colocacion') {
            $fila_ = $comun + [
                'promotor_usuario_id' => $n['usuario_id'] ?? null,
                'producto' => $n['producto'] ?? null, 'origen_credito' => $n['origen_credito'] ?? null,
                'fecha_desembolso' => $n['fecha_desembolso'], 'fecha_primer_pago' => $n['fecha_primer_pago'] ?? null, 'fecha_vencimiento' => $n['fecha_vencimiento'] ?? null,
                'numero_pagos' => $n['numero_pagos'] ?? null, 'periodicidad' => $n['periodicidad'] ?? null, 'tasa_anual' => $n['tasa_anual'] ?? null,
                'monto_desembolsado' => $m('monto_desembolsado'), 'desembolsado_neto' => $n['desembolsado'] ?? null,
                'interes' => $m('interes'), 'impuesto' => $m('impuesto'), 'adeudo_total' => $m('adeudo_total'), 'garantia' => $m('garantia'),
                'seguro' => $m('seguro'), 'apertura' => $m('apertura'), 'descuento_refinanciamiento' => $m('descuento_refinanciamiento'),
                'descuento_subproductos' => $m('descuento_subproductos'), 'descuento_personalizado' => $m('descuento_personalizado'),
                'metodo_desembolso' => $n['metodo_desembolso'] ?? null,
            ];
        } else {
            $fila_ = $comun + [
                'gestor_usuario_id' => $n['usuario_id'] ?? null,
                'fecha_transaccion' => $n['fecha_transaccion'], 'fecha_cuota' => $n['fecha_cuota'] ?? null, 'numero_cuota' => $n['numero_cuota'] ?? null,
                'operacion' => isset($n['operacion']) ? mb_substr((string) $n['operacion'], 0, 80) : null,
                'concepto' => isset($n['concepto']) ? mb_substr((string) $n['concepto'], 0, 80) : null,
                'transaccion' => mb_substr((string) ($n['transaccion'] ?? 'PAGO'), 0, 20),
                'capital' => $m('capital'), 'interes' => $m('interes'), 'impuesto' => $m('impuesto'), 'cargos_inicio' => $m('cargos_inicio'),
                'cargos_calendario' => $m('cargos_calendario'), 'cargos_vencimiento' => $m('cargos_vencimiento'), 'cargos_evento' => $m('cargos_evento'),
                'pago_adelantado' => $m('pago_adelantado'), 'excedente' => $m('excedente'), 'total' => $m('total'),
                'dias_atraso' => $n['dias_atraso'] ?? null, 'dias_vencidos_pago' => $n['dias_vencidos_pago'] ?? null,
                'estatus_pago' => isset($n['estatus_pago']) ? mb_substr((string) $n['estatus_pago'], 0, 30) : null,
            ];
        }
        DB::table($this->tabla())->insertOrIgnore($fila_);
        $this->marcarAplicada($fila, $this->tabla(), null, null);
    }

    public function finalizar(LoteMigracion $lote, User $usuario): array
    {
        $q = DB::table($this->tabla())->where('empresa_id', $lote->empresa_id)->where('lote_id', $lote->id);
        $columna = $this->tipo === 'colocacion' ? 'monto_desembolsado' : 'total';

        return [
            'filas' => (clone $q)->count(),
            'ligadas_a_credito' => (clone $q)->whereNotNull('credito_id')->count(),
            'total' => Decimal::texto((string) ((clone $q)->sum($columna) ?: '0')),
        ];
    }

    public function bloqueosReversion(LoteMigracion $lote): array
    {
        return [];
    }

    public function revertir(LoteMigracion $lote, User $usuario, string $motivo): void
    {
        DB::table($this->tabla())->where('empresa_id', $lote->empresa_id)->where('lote_id', $lote->id)->delete();
    }
}
