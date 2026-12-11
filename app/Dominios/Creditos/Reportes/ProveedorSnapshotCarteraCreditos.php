<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Reportes;

use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\MetricasDias;
use App\Dominios\Reportes\Contratos\ProveedorSnapshotCorte;
use App\Dominios\Reportes\Datos\ResultadoSnapshot;
use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Modelos\Corte;
use App\Dominios\Reportes\Servicios\EscritorSnapshotCartera;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Snapshot de cartera de un corte (Analítico de Saldos Lendus, docs/analisis-lendus-reportes.md B.3): una
 * fila por crédito en snapshots_cartera vía EscritorSnapshotCartera::reemplazar (idempotente).
 *
 * Foto «al cierre» (ADR 0005), reconstruida desde el LIBRO y no desde la proyección vigente:
 *  - Solo cuentan los movimientos con corte_id de un corte de cartera de la empresa con secuencia <= la del
 *    corte (un movimiento registrado después del cierre, aunque su fecha_valor sea anterior, no entra).
 *  - Por cuota × categoría: exigible/pagado/condonado/ajustado = Σ detalles por efecto (misma identidad que
 *    conceptos_cuota: saldo = exigible − pagado − condonado + ajustado).
 *  - Plan vigente al corte: para cada número de cuota, la del calendario más reciente que ya tenía cargos
 *    asentados en esos movimientos (un recálculo posterior al cierre no altera la foto).
 *  - Días y tramo con MetricasDias (misma fórmula que saldos_credito) a la fecha de corte; atrasado =
 *    saldo de cuotas con vencimiento < fecha de corte; pendiente = saldo − atrasado.
 *  - Estado/subestatus: último renglón de historial_estado_credito con ocurrido_en <= cerrado_en.
 *  - Gestor: asignación titular vigente en cerrado_en; promotor: creditos.promotor_usuario_id
 *    (colaborador ligado al usuario).
 * Seguros (sin columna Lendus propia) se suman a «Cargos calendario» y su IVA al impuesto correspondiente;
 * el desglose queda en datos_extra. Domicilio, teléfonos y aval no se copian al snapshot (PII).
 * Excluye créditos sin saldo cuya última transacción es anterior al rango del corte (`desde`).
 */
final class ProveedorSnapshotCarteraCreditos implements ProveedorSnapshotCorte
{
    public const LOTE = 500;

    /** Categoría de concepto → prefijo de columnas Lendus. */
    private const COLUMNAS = [
        'capital' => 'capital',
        'interes_ordinario' => 'interes',
        'iva_interes_ordinario' => 'impuesto',
        'cargo_inicial' => 'cargos_primer_pago',
        'iva_cargo_inicial' => 'impuesto_cargos_primer_pago',
        'cargo_calendario' => 'cargos_calendario',
        'iva_cargo_calendario' => 'impuesto_cargos_calendario',
        'seguro' => 'cargos_calendario',
        'iva_seguro' => 'impuesto_cargos_calendario',
        'interes_moratorio' => 'interes_moratorio',
        'iva_interes_moratorio' => 'impuesto_interes_moratorio',
        'cargo_vencimiento' => 'otros_cargos_vencimiento',
        'iva_cargo_vencimiento' => 'impuesto_otros_cargos_vencimiento',
        'cargo_evento' => 'cargos_evento',
        'iva_cargo_evento' => 'impuesto_cargos_evento',
    ];

    /** Prefijos sin columna «ajustado» en Lendus (114-125). */
    private const SIN_AJUSTE = ['otros_cargos_vencimiento', 'impuesto_otros_cargos_vencimiento', 'cargos_evento', 'impuesto_cargos_evento'];

    /** Prefijos con columnas pendiente/atrasado (128-140). */
    private const CON_PENDIENTE = ['capital', 'interes', 'impuesto', 'cargos_calendario', 'impuesto_cargos_calendario'];

    public function __construct(private readonly EscritorSnapshotCartera $escritor) {}

    public function clave(): string
    {
        return 'creditos.cartera';
    }

    public function tiposCorte(): array
    {
        return [TipoCorte::Cartera];
    }

    public function generar(Corte $corte): ResultadoSnapshot
    {
        $r = $this->escritor->reemplazar($corte, $this->filas($corte));

        return new ResultadoSnapshot($r['filas'], $r['sumas']);
    }

    /**
     * Filas del snapshot (generador perezoso por lotes de créditos).
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function filas(Corte $corte): Generator
    {
        $instante = ($corte->cerrado_en ?? CarbonImmutable::now())->toIso8601String();
        $fecha = FechaNegocio::de($corte->fecha_corte->toDateString());
        $ultimo = 0;
        do {
            $creditos = DB::table('creditos as c')
                ->join('sucursales as s', 's.id', '=', 'c.sucursal_id')
                ->join('personas as p', 'p.id', '=', 'c.persona_id')
                ->join('clientes as cl', 'cl.id', '=', 'c.cliente_id')
                ->join('productos_crediticios as pr', 'pr.id', '=', 'c.producto_crediticio_id')
                ->leftJoin('personas_fisicas as pf', 'pf.persona_id', '=', 'c.persona_id')
                ->leftJoin('zonas as z', 'z.id', '=', DB::raw('COALESCE(c.zona_id, s.zona_id)'))
                ->leftJoin('nodos_operativos as n', 'n.id', '=', 'c.nodo_id')
                ->where('c.empresa_id', $corte->empresa_id)
                ->where('c.id', '>', $ultimo)
                ->whereExists(fn (Builder $q) => $q->from('movimientos_credito as m')->whereColumn('m.credito_id', 'c.id')
                    ->whereIn('m.corte_id', $this->cortesHasta($corte)))
                ->orderBy('c.id')->limit(self::LOTE)
                ->get([
                    'c.id', 'c.uuid', 'c.numero_contrato', 'c.cliente_id', 'c.sucursal_id', 'c.nodo_id', 'c.producto_crediticio_id',
                    'c.promotor_usuario_id', 'c.coordinador_usuario_id', 'c.fuente_fondeo_id', 'c.estado', 'c.subestatus', 'c.ciclo',
                    'c.tipo_cliente', 'c.origen_credito', 'c.fecha_desembolso', 'c.fecha_primer_pago', 'c.comentario', 'c.etiquetas',
                    'c.adquisicion_bienes', 'c.tasa_anual as c_tasa_anual', 'c.tasa_moratoria_anual as c_tasa_moratoria', 'c.frecuencia as c_frecuencia',
                    'c.plazo as c_plazo', 's.region_id', DB::raw('COALESCE(c.zona_id, s.zona_id) AS zona_id'), 's.nombre as sucursal_nombre',
                    'n.nombre as nodo_nombre', 'z.nombre as zona_nombre', 'p.nombre_completo', 'pf.nombres', 'pf.primer_apellido', 'pf.segundo_apellido',
                    'pf.actividad_economica', 'cl.numero_cliente', 'pr.clave as producto_clave', 'pr.tipo as producto_tipo',
                ]);
            if ($creditos->isEmpty()) {
                break;
            }
            $ultimo = (int) $creditos->last()->id;
            yield from $this->lote($corte, array_values($creditos->all()), $fecha, $instante);
        } while ($creditos->count() === self::LOTE);
    }

    /**
     * @param  list<stdClass>  $creditos
     * @return Generator<int, array<string, mixed>>
     */
    private function lote(Corte $corte, array $creditos, CarbonImmutable $fecha, string $instante): Generator
    {
        $ids = array_map(fn ($c) => (int) $c->id, $creditos);
        $cortes = $this->cortesHasta($corte);

        // Σ detalles por cuota × categoría (solo movimientos de cortes <= este).
        $conceptos = [];
        foreach (DB::table('detalles_movimiento_credito as d')->join('movimientos_credito as m', 'm.id', '=', 'd.movimiento_id')
            ->whereIn('d.credito_id', $ids)->whereIn('m.corte_id', $cortes)->where('d.efecto', '<>', 'saldo_a_favor')
            ->groupBy('d.credito_id', 'd.cuota_id', 'd.categoria')
            ->selectRaw("d.credito_id, d.cuota_id, d.categoria,
                SUM(CASE WHEN d.efecto = 'cargo' THEN d.monto ELSE 0 END) AS exigible,
                SUM(CASE WHEN d.efecto = 'pago' THEN d.monto ELSE 0 END) AS pagado,
                SUM(CASE WHEN d.efecto = 'condonacion' THEN d.monto ELSE 0 END) AS condonado,
                SUM(CASE WHEN d.efecto = 'ajuste' THEN d.monto ELSE 0 END) AS ajustado")
            ->get() as $f) {
            $conceptos[(int) $f->credito_id][(int) $f->cuota_id][(string) $f->categoria] = $f;
        }

        $cuotasPorCredito = [];
        foreach (DB::table('cuotas as cu')->join('calendarios_pago as cp', 'cp.id', '=', 'cu.calendario_pago_id')->whereIn('cu.credito_id', $ids)
            ->orderBy('cu.credito_id')->orderBy('cu.numero')->orderBy('cp.numero_version')
            ->get(['cu.id', 'cu.credito_id', 'cu.numero', 'cu.fecha_vencimiento', 'cu.fecha_limite', 'cu.calendario_pago_id',
                'cp.numero_version', 'cp.desde_cuota', 'cp.version_condiciones_id']) as $cu) {
            $cuotasPorCredito[(int) $cu->credito_id][] = $cu;
        }

        $libro = [];
        $sinReverso = fn (Builder $q) => $q->from('movimientos_credito as r')->whereColumn('r.movimiento_reversado_id', 'm.id')->whereIn('r.corte_id', $cortes);
        foreach (DB::table('movimientos_credito as m')->whereIn('m.credito_id', $ids)->whereIn('m.corte_id', $cortes)->groupBy('m.credito_id')
            ->selectRaw('m.credito_id, MAX(m.fecha_valor) AS ultima_transaccion')->get() as $f) {
            $libro[(int) $f->credito_id] = ['ultima_transaccion' => $f->ultima_transaccion];
        }
        foreach (DB::table('movimientos_credito as m')->whereIn('m.credito_id', $ids)->whereIn('m.corte_id', $cortes)->where('m.tipo', 'pago')
            ->whereNotExists($sinReverso)->groupBy('m.credito_id')
            ->selectRaw('m.credito_id, MIN(m.fecha_valor) AS primer_pago, MAX(m.fecha_valor) AS ultimo_pago, SUM(m.excedente) AS excedente')->get() as $f) {
            $libro[(int) $f->credito_id] += ['primer_pago' => $f->primer_pago, 'ultimo_pago' => $f->ultimo_pago, 'excedente' => (string) $f->excedente];
        }

        $versiones = DB::table('versiones_condiciones_credito')->whereIn('credito_id', $ids)->get()->keyBy('id');
        $estados = $this->ultimoPorCredito(DB::table('historial_estado_credito')->whereIn('credito_id', $ids)->where('ocurrido_en', '<=', $instante)
            ->orderBy('credito_id')->orderBy('ocurrido_en')->orderBy('id')->get(['credito_id', 'estado_nuevo', 'subestatus']));
        $titulares = $this->ultimoPorCredito(DB::table('asignaciones_cartera')->whereIn('credito_id', $ids)->where('rol', 'titular')
            ->where('vigente_desde', '<=', $instante)->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', $instante))
            ->orderBy('credito_id')->orderBy('vigente_desde')->orderBy('id')->get(['credito_id', 'usuario_id']));
        $devengos = DB::table('devengos')->whereIn('credito_id', $ids)->where('fecha', '<=', $fecha->toDateString())
            ->groupBy('credito_id')->selectRaw('credito_id, SUM(monto) AS s')->pluck('s', 'credito_id');
        $dispersion = DB::table('desembolsos')->whereIn('credito_id', $ids)->where('registrado_en', '<=', $instante)
            ->groupBy('credito_id')->selectRaw('credito_id, MIN(fecha_valor) AS f')->pluck('f', 'credito_id');

        $usuarios = [];
        foreach ($creditos as $c) {
            $usuarios[] = (int) $c->promotor_usuario_id;
            if ($c->coordinador_usuario_id !== null) {
                $usuarios[] = (int) $c->coordinador_usuario_id;
            }
        }
        foreach ($titulares as $t) {
            $usuarios[] = (int) $t->usuario_id;
        }
        $colaboradores = DB::table('colaboradores as co')->join('personas as pc', 'pc.id', '=', 'co.persona_id')
            ->where('co.empresa_id', $corte->empresa_id)->whereIn('co.usuario_id', array_values(array_unique($usuarios)))
            ->orderBy('co.id')->get(['co.id', 'co.usuario_id', 'co.numero_empleado', 'pc.nombre_completo'])->keyBy('usuario_id');

        foreach ($creditos as $c) {
            $id = (int) $c->id;
            $fila = $this->fila($c, $conceptos[$id] ?? [], $cuotasPorCredito[$id] ?? [], $libro[$id] ?? [], $fecha, $versiones->all());
            $ultimaTransaccion = $libro[$id]['ultima_transaccion'] ?? null;
            if (! Decimal::de((string) $fila['saldo_actual'])->isPositive() && $corte->desde !== null
                && ($ultimaTransaccion === null || (string) $ultimaTransaccion < $corte->desde->toDateString())) {
                continue; // terminado antes del rango de este corte
            }

            $estado = $estados[$id] ?? null;
            $estadoCredito = $estado !== null ? (string) $estado->estado_nuevo : (string) $c->estado;
            $gestor = isset($titulares[$id]) ? $colaboradores->get((int) $titulares[$id]->usuario_id) : null;
            $promotor = $colaboradores->get((int) $c->promotor_usuario_id);
            $coordinador = $c->coordinador_usuario_id !== null ? $colaboradores->get((int) $c->coordinador_usuario_id) : null;
            $etiquetas = json_decode((string) $c->etiquetas, true);
            $fechaDispersion = $dispersion[$id] ?? null;

            yield $fila + [
                'credito_id' => $id,
                'credito_uuid' => (string) $c->uuid,
                'cliente_id' => (int) $c->cliente_id,
                'region_id' => $c->region_id !== null ? (int) $c->region_id : null,
                'zona_id' => $c->zona_id !== null ? (int) $c->zona_id : null,
                'sucursal_id' => (int) $c->sucursal_id,
                'nodo_id' => $c->nodo_id !== null ? (int) $c->nodo_id : null,
                'producto_id' => (int) $c->producto_crediticio_id,
                'promotor_colaborador_id' => $promotor !== null ? (int) $promotor->id : null,
                'gestor_colaborador_id' => $gestor !== null ? (int) $gestor->id : null,
                'fuente_fondeo_id' => $c->fuente_fondeo_id !== null ? (int) $c->fuente_fondeo_id : null,
                'estado_credito' => $estadoCredito,
                'interes_devengado_acumulado' => (string) Decimal::acumulado((string) ($devengos[$id] ?? '0')),
                'moratorio_devengado_acumulado' => (string) Decimal::acumulado($fila['interes_moratorio']),
                'cliente' => (string) $c->numero_cliente,
                'nombre_cliente' => (string) $c->nombre_completo,
                'acreditado' => (string) $c->numero_cliente,
                'apellido_paterno' => $c->primer_apellido,
                'apellido_materno' => $c->segundo_apellido,
                'nombres' => $c->nombres,
                'nombre_completo' => (string) $c->nombre_completo,
                'ciclo_acreditado' => (string) $c->ciclo,
                'actividad' => $c->actividad_economica,
                'oficina' => (string) ($c->nodo_nombre ?? $c->sucursal_nombre),
                'zona' => $c->zona_nombre,
                'coordinador' => $coordinador?->numero_empleado,
                'nombre_coordinador' => $coordinador?->nombre_completo,
                'promotor' => $promotor?->numero_empleado,
                'nombre_promotor' => $promotor?->nombre_completo,
                'gestor_cobranza' => $gestor?->numero_empleado,
                'nombre_gestor_cobranza' => $gestor?->nombre_completo,
                'tipo_cliente' => mb_strtoupper((string) $c->tipo_cliente),
                'tipo_credito' => mb_strtoupper((string) $c->producto_tipo),
                'producto_credito' => (string) $c->producto_clave,
                'origen_credito' => mb_strtoupper((string) $c->origen_credito),
                'ciclo' => (int) $c->ciclo,
                'contrato' => (string) $c->numero_contrato,
                'estatus' => mb_strtoupper($estadoCredito),
                'substatus' => $estado !== null ? $estado->subestatus : $c->subestatus,
                'fecha_desembolso' => $c->fecha_desembolso,
                'fecha_primer_pago' => $c->fecha_primer_pago,
                'comentario' => $c->comentario,
                'etiquetas_contrato' => is_array($etiquetas) && $etiquetas !== [] ? implode(', ', array_map('strval', $etiquetas)) : null,
                'adquisicion_bienes' => (bool) $c->adquisicion_bienes,
                'dispersado' => $fechaDispersion !== null,
                'fecha_dispersion' => $fechaDispersion,
            ];
        }
    }

    /**
     * Columnas monetarias, de conteo, fechas y días calculadas desde el libro al corte.
     *
     * @param  array<int, array<string, stdClass>>  $conceptos  cuota_id => categoria => sumas
     * @param  list<stdClass>  $cuotas
     * @param  array<string, mixed>  $libro
     * @param  array<int|string, stdClass>  $versiones
     * @return array<string, mixed>
     */
    private function fila(stdClass $c, array $conceptos, array $cuotas, array $libro, CarbonImmutable $fecha, array $versiones): array
    {
        $cero = Decimal::cero();
        $tot = $this->acumuladores();
        $seguros = ['seguro' => $cero, 'iva_seguro' => $cero];

        // Plan al corte: por número, la cuota del calendario más reciente con cargos asentados.
        $calendariosConCargo = [];
        foreach ($cuotas as $cu) {
            foreach ($conceptos[(int) $cu->id] ?? [] as $s) {
                if (! BigDecimal::of((string) $s->exigible)->isZero()) {
                    $calendariosConCargo[(int) $cu->calendario_pago_id] = true;
                }
            }
        }
        $plan = [];
        foreach ($cuotas as $cu) {
            if (isset($calendariosConCargo[(int) $cu->calendario_pago_id]) && (int) $cu->numero >= (int) $cu->desde_cuota) {
                $plan[(int) $cu->numero] = $cu; // ordenadas por numero_version: la última gana
            }
        }
        ksort($plan);

        $saldoCuota = [];
        $capitalCuota = [];
        foreach ($cuotas as $cu) {
            $vencida = FechaNegocio::de((string) $cu->fecha_vencimiento)->lessThan($fecha);
            foreach ($conceptos[(int) $cu->id] ?? [] as $categoria => $s) {
                $p = self::COLUMNAS[$categoria] ?? null;
                if ($p === null) {
                    continue;
                }
                $saldo = BigDecimal::of((string) $s->exigible)->minus((string) $s->pagado)->minus((string) $s->condonado)->plus((string) $s->ajustado);
                $a = $tot[$p];
                $tot[$p] = [
                    'total' => $a['total']->plus((string) $s->exigible),
                    'pagado' => $a['pagado']->plus((string) $s->pagado),
                    'condonado' => $a['condonado']->plus((string) $s->condonado),
                    'ajustado' => $a['ajustado']->plus((string) $s->ajustado),
                    'saldo' => $a['saldo']->plus($saldo),
                    'atrasado' => $vencida ? $a['atrasado']->plus($saldo) : $a['atrasado'],
                ];
                if (isset($seguros[$categoria])) {
                    $seguros[$categoria] = $seguros[$categoria]->plus($saldo);
                }
                $saldoCuota[(int) $cu->id] = ($saldoCuota[(int) $cu->id] ?? $cero)->plus($saldo);
                if ($categoria === CategoriaConcepto::Capital->value) {
                    $capitalCuota[(int) $cu->id] = ($capitalCuota[(int) $cu->id] ?? $cero)->plus($saldo);
                }
            }
        }

        $r = [];
        $sumas = ['total' => $cero, 'pagado' => $cero, 'condonado' => $cero, 'ajustado' => $cero, 'saldo' => $cero];
        foreach ($tot as $p => $v) {
            $r[$p] = Decimal::texto($v['total']);
            $r[$p.'_pagado'] = Decimal::texto($v['pagado']);
            $r[$p.'_condonado'] = Decimal::texto($v['condonado']);
            if (! in_array($p, self::SIN_AJUSTE, true)) {
                $r[$p.'_ajustado'] = Decimal::texto($v['ajustado']);
            }
            $r['saldo_'.$p] = Decimal::texto($v['saldo']);
            foreach ($sumas as $k => $acumulado) {
                $sumas[$k] = $acumulado->plus($v[$k]);
            }
        }
        $r['total_a_pagar'] = Decimal::texto($sumas['total']);
        $r['total_pagado'] = Decimal::texto($sumas['pagado']);
        $r['total_condonado'] = Decimal::texto($sumas['condonado']);
        $r['total_ajustado'] = Decimal::texto($sumas['ajustado']);
        $r['saldo_actual'] = Decimal::texto($sumas['saldo']);

        $totalPendiente = $cero;
        $totalAtrasado = $cero;
        foreach (self::CON_PENDIENTE as $p) {
            $pendiente = $tot[$p]['saldo']->minus($tot[$p]['atrasado']);
            $r[$p.'_pendiente'] = Decimal::texto($pendiente);
            $r[$p.'_atrasado'] = Decimal::texto($tot[$p]['atrasado']);
            $totalPendiente = $totalPendiente->plus($pendiente);
            $totalAtrasado = $totalAtrasado->plus($tot[$p]['atrasado']);
        }
        $r['total_pendiente'] = Decimal::texto($totalPendiente);
        $r['total_atrasado'] = Decimal::texto($totalAtrasado);

        // Conteos, siguiente pago y días sobre el plan al corte.
        $metricas = [];
        $realizados = 0;
        $pendientes = 0;
        $atrasados = 0;
        $siguiente = null;
        $ultimaCuota = null;
        foreach ($plan as $cu) {
            $saldo = $saldoCuota[(int) $cu->id] ?? $cero;
            $venc = FechaNegocio::de((string) $cu->fecha_vencimiento);
            $ultimaCuota = $cu;
            if ($saldo->isPositive()) {
                $pendientes++;
                $siguiente ??= $cu;
                if ($venc->lessThan($fecha)) {
                    $atrasados++;
                }
            } else {
                $realizados++;
            }
            $metricas[] = [
                'fecha_vencimiento' => $venc,
                'fecha_limite' => FechaNegocio::de((string) $cu->fecha_limite),
                'saldo' => $saldo,
                'saldo_capital' => $capitalCuota[(int) $cu->id] ?? $cero,
            ];
        }
        $dias = MetricasDias::calcular($metricas, $fecha);

        $version = $ultimaCuota !== null ? ($versiones[(int) $ultimaCuota->version_condiciones_id] ?? null) : null;
        $tasaAnual = $version !== null ? (string) $version->tasa_anual : (string) $c->c_tasa_anual;

        $carteraVencida = $dias['dias_vencido'] > 0
            ? $tot['capital']['atrasado']->plus($tot['interes']['atrasado'])->plus($tot['impuesto']['atrasado'])
                ->plus($tot['interes_moratorio']['saldo'])->plus($tot['impuesto_interes_moratorio']['saldo'])
            : $cero;

        return $r + [
            'tasa_anual' => (string) Decimal::tasa($tasaAnual),
            'tasa_mensual' => (string) Decimal::dividir($tasaAnual, 12, 12),
            'tasa_moratoria' => (string) Decimal::tasa($version !== null ? (string) $version->tasa_moratoria_anual : (string) $c->c_tasa_moratoria),
            'plazo_meses' => $version !== null ? (string) $version->plazo_meses : null,
            'periodicidad' => mb_strtoupper($version !== null ? (string) $version->frecuencia : (string) $c->c_frecuencia),
            'cuota' => $version?->cuota !== null ? (string) $version->cuota : null,
            'cuota_cargos_calendario' => $version !== null ? (string) $version->cuota_cargos_calendario : null,
            'cuota_total' => $version?->cuota_total !== null ? (string) $version->cuota_total : null,
            'fecha_vencimiento' => $ultimaCuota?->fecha_vencimiento,
            'pagos' => count($plan),
            'pagos_realizados' => $realizados,
            'pagos_pendientes' => $pendientes,
            'pagos_atrasados' => $atrasados,
            'numero_siguiente_pago' => $siguiente !== null ? (int) $siguiente->numero : null,
            'fecha_siguiente_pago' => $siguiente?->fecha_vencimiento,
            'excedente_pagado' => Decimal::texto((string) ($libro['excedente'] ?? '0')),
            'fecha_primer_pago_realizado' => $libro['primer_pago'] ?? null,
            'fecha_ultimo_pago_realizado' => $libro['ultimo_pago'] ?? null,
            'fecha_ultima_transaccion' => $libro['ultima_transaccion'] ?? null,
            'dias_mora' => $dias['dias_mora'],
            'dias_atraso' => $dias['dias_atraso'],
            'dias_vencido' => $dias['dias_vencido'],
            'bucket' => $dias['tramo_mora'] === '0' ? 'vigente' : $dias['tramo_mora'],
            'cartera_vencida' => Decimal::texto($carteraVencida),
            'datos_extra' => ['tramo_mora' => $dias['tramo_mora'], 'saldo_seguro' => Decimal::texto($seguros['seguro']), 'saldo_iva_seguro' => Decimal::texto($seguros['iva_seguro'])],
        ];
    }

    /**
     * Acumuladores en cero por prefijo de columnas Lendus.
     *
     * @return array<string, array{total: BigDecimal, pagado: BigDecimal, condonado: BigDecimal, ajustado: BigDecimal, saldo: BigDecimal, atrasado: BigDecimal}>
     */
    private function acumuladores(): array
    {
        $cero = Decimal::cero();
        $r = [];
        foreach (array_unique(self::COLUMNAS) as $p) {
            $r[$p] = ['total' => $cero, 'pagado' => $cero, 'condonado' => $cero, 'ajustado' => $cero, 'saldo' => $cero, 'atrasado' => $cero];
        }

        return $r;
    }

    /** Ids de los cortes del mismo tipo de la empresa con secuencia <= la del corte (subconsulta). */
    private function cortesHasta(Corte $corte): Builder
    {
        return DB::table('cortes')->select('id')->where('empresa_id', $corte->empresa_id)
            ->where('tipo', $corte->tipo->value)->where('secuencia', '<=', $corte->secuencia);
    }

    /**
     * Último renglón por credito_id de una colección ordenada.
     *
     * @param  iterable<stdClass>  $filas
     * @return array<int, stdClass>
     */
    private function ultimoPorCredito(iterable $filas): array
    {
        $r = [];
        foreach ($filas as $f) {
            $r[(int) $f->credito_id] = $f;
        }

        return $r;
    }
}
