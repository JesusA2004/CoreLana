<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Servicios;

use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Consultas de reportes de gastos (las usa Reportes). Se filtran por rango de fechas de negocio
 * (fecha_gasto, inclusivo): los periodos configurables (P01–P13) los traduce Reportes a rangos.
 * Conexión inyectable: `app()->makeWith(ConsultasGastos::class, ['conexion' => 'reportes'])`.
 *
 * Importes: SUM de NUMERIC en PostgreSQL (exacto) devuelto como cadena. «Monto empresa» es lo que
 * paga la empresa (total − parte del empleado) y es la base de OPEX/EBITDA. Por omisión solo cuentan
 * los gastos APLICADOS (pagado, comprobado); cancelados, rechazados y reversados nunca cuentan.
 */
/**
 * @phpstan-type FiltrosCosto array{sucursales?: list<int>|null, usuarios?: list<int>|null, rutas?: list<int>|null, clasificaciones?: list<string>|null, solo_opex?: bool, agrupar?: list<string>}
 */
final class ConsultasGastos
{
    /** Encabezados de la hoja «Gastos» de Lendus, texto idéntico (docs/analisis-lendus-reportes.md B.4). */
    public const ENCABEZADOS_LENDUS = [
        'Empleado', 'Categoría', 'Concepto', 'Estatus', 'Fecha Creación', 'Monto Gasto', 'Monto pagado empleado',
        'Monto pagado empresa', 'Fecha de autorización', 'Monto aplicado en caja', 'Autorizado por', 'Observación', 'Justificación',
    ];

    /** Columnas extra (solo a la derecha de las de Lendus, sin colisión de nombres). */
    public const ENCABEZADOS_EXTRA = ['Sucursal', 'Folio', 'UUID gasto', 'Clasificación KPI', 'Tipo KPI', 'Subtotal', 'IVA', 'Medio de pago', 'Fecha pago', 'Registrado en'];

    private const AGRUPACIONES = [
        'sucursal' => ['s.id', 's.codigo', 's.nombre'],
        'categoria' => ['c.id', 'c.clave', 'c.nombre'],
        'clasificacion' => ['cl.id', 'cl.clave', 'cl.nombre', 'cl.tipo_kpi', 'cl.cuenta_para_opex', 'cl.cuenta_para_ebitda'],
    ];

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ?string $conexion = null,
    ) {}

    /**
     * Totales agrupados por cualquier combinación de sucursal, categoría y clasificación.
     *
     * @param  list<string>  $agrupar  subconjunto de ['sucursal', 'categoria', 'clasificacion']
     * @param  list<int>|null  $sucursales  null = todas (el llamador aplica el alcance del usuario)
     * @return list<array<string, mixed>>
     */
    public function resumen(CarbonImmutable $desde, CarbonImmutable $hasta, array $agrupar, ?array $sucursales = null, bool $soloAplicados = true): array
    {
        $columnas = [];
        foreach ($agrupar as $grupo) {
            $columnas = array_merge($columnas, self::AGRUPACIONES[$grupo] ?? throw new InvalidArgumentException("Agrupación inválida: {$grupo}"));
        }

        $q = $this->base($desde, $hasta, $sucursales, $soloAplicados);
        $select = array_map(fn (string $c) => $c.' as '.str_replace('.', '_', $c), $columnas);
        $filas = $q->select($select)
            ->selectRaw('COUNT(*) AS gastos, SUM(g.subtotal)::text AS subtotal, SUM(g.iva)::text AS iva, SUM(g.total)::text AS total, SUM(g.monto_empresa)::text AS monto_empresa, SUM(g.monto_empleado)::text AS monto_empleado')
            ->when($columnas !== [], fn (Builder $b) => $b->groupBy($columnas)->orderBy($columnas[0]))
            ->get();

        return array_values($filas->map(fn ($f) => (array) $f)->map(function (array $f) {
            $f['gastos'] = (int) $f['gastos'];
            foreach (['subtotal', 'iva', 'total', 'monto_empresa', 'monto_empleado'] as $m) {
                $f[$m] = Decimal::texto($f[$m] ?? '0');
            }

            return $f;
        })->all());
    }

    /**
     * OPEX / EBITDA del rango según las banderas configurables de cada clasificación.
     *
     * @param  list<int>|null  $sucursales
     * @return array{opex: string, ebitda: string, excluido_opex: string, total: string, por_tipo_kpi: array<string, string>}
     */
    public function totalesKpi(CarbonImmutable $desde, CarbonImmutable $hasta, ?array $sucursales = null): array
    {
        $f = $this->base($desde, $hasta, $sucursales, true)
            ->selectRaw('COALESCE(SUM(g.monto_empresa) FILTER (WHERE cl.cuenta_para_opex), 0)::text AS opex')
            ->selectRaw('COALESCE(SUM(g.monto_empresa) FILTER (WHERE cl.cuenta_para_ebitda), 0)::text AS ebitda')
            ->selectRaw('COALESCE(SUM(g.monto_empresa) FILTER (WHERE NOT cl.cuenta_para_opex), 0)::text AS excluido')
            ->selectRaw('COALESCE(SUM(g.monto_empresa), 0)::text AS total')
            ->first();

        $porTipo = [];
        foreach ($this->base($desde, $hasta, $sucursales, true)->selectRaw('cl.tipo_kpi, SUM(g.monto_empresa)::text AS monto')->groupBy('cl.tipo_kpi')->orderBy('cl.tipo_kpi')->get() as $t) {
            $porTipo[(string) $t->tipo_kpi] = Decimal::texto((string) $t->monto);
        }

        return [
            'opex' => Decimal::texto((string) ($f->opex ?? '0')),
            'ebitda' => Decimal::texto((string) ($f->ebitda ?? '0')),
            'excluido_opex' => Decimal::texto((string) ($f->excluido ?? '0')),
            'total' => Decimal::texto((string) ($f->total ?? '0')),
            'por_tipo_kpi' => $porTipo,
        ];
    }

    /**
     * Filas 1-3 del layout Lendus (razón social, sucursales, título con el rango).
     *
     * @param  list<int>|null  $sucursales
     * @return array{0: string, 1: string, 2: string}
     */
    public function encabezadoLendus(CarbonImmutable $desde, CarbonImmutable $hasta, ?array $sucursales = null): array
    {
        $empresaId = $this->contexto->idRequerido();
        $razon = (string) $this->db()->table('empresas')->where('id', $empresaId)->value('razon_social');
        $nombres = $this->db()->table('sucursales')->where('empresa_id', $empresaId)
            ->when($sucursales !== null, fn (Builder $q) => $q->whereIn('id', $sucursales === [] ? [0] : $sucursales))
            ->orderBy('nombre')->pluck('nombre')->all();

        return [
            $razon,
            'Sucursal: '.implode(', ', $nombres),
            'REPORTE DE GASTOS DEL PERIODO: DEL '.$desde->toDateString().' AL '.$hasta->toDateString(),
        ];
    }

    /**
     * Filas de la exportación compatible Lendus (una por solicitud de gasto; se excluyen borradores),
     * con las 13 columnas de Lendus en orden y las columnas extra a la derecha. Generador por cursor
     * (no carga el rango en memoria). Fechas ISO Y-m-d; montos como cadena decimal (el escritor de
     * Reportes los convierte a celdas de fecha/número).
     *
     * @param  list<int>|null  $sucursales
     * @return Generator<int, array<string, string|null>>
     */
    public function filasLendus(CarbonImmutable $desde, CarbonImmutable $hasta, ?array $sucursales = null): Generator
    {
        $empresaId = $this->contexto->idRequerido();
        $zona = (string) ($this->db()->table('empresas')->where('id', $empresaId)->value('zona_horaria') ?: config('app.timezone'));

        $q = $this->base($desde, $hasta, $sucursales, false)
            ->where('g.estado', '<>', EstadoGasto::Borrador->value)
            ->leftJoin('categorias_gasto as cp', 'cp.id', '=', 'c.padre_id')
            ->leftJoin('users as us', 'us.id', '=', 'g.solicitado_por')
            ->leftJoin('users as ua', 'ua.id', '=', 'g.autorizado_por')
            ->leftJoin('movimientos_caja as mc', 'mc.id', '=', 'g.movimiento_caja_id')
            ->select([
                'g.id', 'g.uuid', 'g.folio', 'g.estado', 'g.concepto', 'g.observacion', 'g.justificacion', 'g.medio_pago',
                'g.fecha_gasto', 'g.fecha_pago', 'g.registrado_en', 'g.autorizado_en',
                'g.subtotal', 'g.iva', 'g.total', 'g.monto_empleado', 'g.monto_empresa',
                's.nombre as sucursal', 'c.nombre as categoria', 'c.nombre_lendus as categoria_lendus', 'c.padre_id',
                'cp.nombre as padre', 'cp.nombre_lendus as padre_lendus', 'cl.nombre as clasificacion', 'cl.tipo_kpi',
                'us.name as empleado', 'ua.name as autorizador', 'mc.monto as monto_caja',
            ])
            ->orderBy('s.nombre')->orderBy('g.fecha_gasto')->orderBy('g.id');

        foreach ($q->cursor() as $f) {
            $estado = EstadoGasto::from((string) $f->estado);
            $esSubcategoria = $f->padre_id !== null;
            $categoria = $esSubcategoria ? ($f->padre_lendus ?? $f->padre) : ($f->categoria_lendus ?? $f->categoria);
            $concepto = $esSubcategoria ? ($f->categoria_lendus ?? $f->categoria) : $f->concepto;
            $aplicadoCaja = $f->monto_caja !== null && $estado->estaAplicado() ? Decimal::texto((string) $f->monto_caja) : '0.00';

            yield [
                'Empleado' => $f->empleado !== null ? (string) $f->empleado : null,
                'Categoría' => self::seguro((string) $categoria),
                'Concepto' => self::seguro((string) $concepto),
                'Estatus' => $estado->estatusLendus(),
                'Fecha Creación' => substr((string) $f->fecha_gasto, 0, 10),
                'Monto Gasto' => Decimal::texto((string) $f->total),
                'Monto pagado empleado' => Decimal::texto((string) $f->monto_empleado),
                'Monto pagado empresa' => Decimal::texto((string) $f->monto_empresa),
                'Fecha de autorización' => $f->autorizado_en !== null ? CarbonImmutable::parse((string) $f->autorizado_en)->setTimezone($zona)->toDateString() : null,
                'Monto aplicado en caja' => $aplicadoCaja,
                'Autorizado por' => $f->autorizador !== null ? (string) $f->autorizador : null,
                'Observación' => $f->observacion !== null ? self::seguro((string) $f->observacion) : null,
                'Justificación' => $f->justificacion !== null ? self::seguro((string) $f->justificacion) : null,
                'Sucursal' => (string) $f->sucursal,
                'Folio' => (string) $f->folio,
                'UUID gasto' => (string) $f->uuid,
                'Clasificación KPI' => (string) $f->clasificacion,
                'Tipo KPI' => (string) $f->tipo_kpi,
                'Subtotal' => Decimal::texto((string) $f->subtotal),
                'IVA' => Decimal::texto((string) $f->iva),
                'Medio de pago' => (string) $f->medio_pago,
                'Fecha pago' => $f->fecha_pago !== null ? substr((string) $f->fecha_pago, 0, 10) : null,
                'Registrado en' => CarbonImmutable::parse((string) $f->registrado_en)->setTimezone($zona)->toIso8601String(),
            ];
        }
    }

    // ------------------------------------------------------------------ atribución de costos

    /**
     * Costo por colaborador («cuánto me cuesta este gestor»): gastos atribuidos directamente
     * (alcance individual) + su parte de los gastos prorrateados. Base: monto_empresa de gastos aplicados.
     *
     * @param  FiltrosCosto  $filtros
     * @return Generator<int, array<string, mixed>>
     */
    public function costoPorColaborador(CarbonImmutable $desde, CarbonImmutable $hasta, array $filtros = []): Generator
    {
        $usuarios = $filtros['usuarios'] ?? null;
        $q = $this->costos($desde, $hasta, $filtros)
            ->whereNotNull('a.usuario_id')
            ->join('users as u', 'u.id', '=', 'a.usuario_id')
            ->when($usuarios !== null, fn (Builder $b) => $b->whereIn('a.usuario_id', $usuarios === [] ? [0] : $usuarios));

        yield from $this->agrupado($q, ['u.id as usuario_id', 'u.uuid as usuario_uuid', 'u.name as usuario_nombre'], ['u.id', 'u.uuid', 'u.name'], $filtros);
    }

    /**
     * Costo por ruta: gastos atribuidos a la ruta (alcance ruta o individual con ruta) + prorrateos a rutas.
     *
     * @param  FiltrosCosto  $filtros
     * @return Generator<int, array<string, mixed>>
     */
    public function costoPorRuta(CarbonImmutable $desde, CarbonImmutable $hasta, array $filtros = []): Generator
    {
        $rutas = $filtros['rutas'] ?? null;
        $q = $this->costos($desde, $hasta, $filtros)
            ->whereNotNull('a.ruta_id')
            ->join('rutas as r', 'r.id', '=', 'a.ruta_id')
            ->when($rutas !== null, fn (Builder $b) => $b->whereIn('a.ruta_id', $rutas === [] ? [0] : $rutas));

        yield from $this->agrupado($q, ['r.id as ruta_id', 'r.uuid as ruta_uuid', 'r.clave as ruta_clave', 'r.nombre as ruta_nombre'], ['r.id', 'r.uuid', 'r.clave', 'r.nombre'], $filtros);
    }

    /**
     * Costo por sucursal: todos los gastos aplicados en la sucursal atribuida (la del gasto, la de la
     * ruta o la del renglón de prorrateo). `alcance_superior` = parte registrada con alcance zona,
     * región o empresa (gasto corporativo cargado a la sucursal que lo registró).
     *
     * @param  FiltrosCosto  $filtros
     * @return Generator<int, array<string, mixed>>
     */
    public function costoPorSucursal(CarbonImmutable $desde, CarbonImmutable $hasta, array $filtros = []): Generator
    {
        $q = $this->costos($desde, $hasta, $filtros)->join('sucursales as sa', 'sa.id', '=', 'a.sucursal_id');

        yield from $this->agrupado($q, ['sa.id as sucursal_id', 'sa.uuid as sucursal_uuid', 'sa.codigo as sucursal_codigo', 'sa.nombre as sucursal_nombre'], ['sa.id', 'sa.uuid', 'sa.codigo', 'sa.nombre'], $filtros, true);
    }

    /**
     * Detalle de gastos con todas las columnas útiles para reportes (ver docs/gastos.md «Columnas
     * para reportes»). Cursor; incluye todos los estados salvo borrador (o solo aplicados con
     * `solo_aplicados`). Datos sensibles enmascarados (cuenta bancaria, RFC).
     *
     * @param  array{sucursales?: list<int>|null, estados?: list<string>|null, solo_aplicados?: bool}  $filtros
     * @return Generator<int, array<string, string|int|bool|null>>
     */
    public function gastosDetallados(CarbonImmutable $desde, CarbonImmutable $hasta, array $filtros = []): Generator
    {
        $empresaId = $this->contexto->idRequerido();
        $zona = (string) ($this->db()->table('empresas')->where('id', $empresaId)->value('zona_horaria') ?: config('app.timezone'));

        $autorizadores = "(SELECT string_agg(ua2.name || ' (N' || ag.nivel || ', ' || ag.decision || ')', '; ' ORDER BY ag.id)
                             FROM autorizaciones_gasto ag JOIN users ua2 ON ua2.id = ag.usuario_id WHERE ag.gasto_id = g.id)";
        $prorrateo = "(SELECT string_agg(pg.destino_tipo || ':' || coalesce(pu.name, pr.clave, ps.nombre) || ' ' || pg.porcentaje::text || '% = ' || pg.monto::text, '; ' ORDER BY pg.id)
                         FROM prorrateos_gasto pg LEFT JOIN users pu ON pu.id = pg.usuario_id LEFT JOIN rutas pr ON pr.id = pg.ruta_id
                         LEFT JOIN sucursales ps ON ps.id = pg.sucursal_id WHERE pg.gasto_id = g.id)";

        $estados = $filtros['estados'] ?? null;
        $q = $this->base($desde, $hasta, $filtros['sucursales'] ?? null, (bool) ($filtros['solo_aplicados'] ?? false))
            ->where('g.estado', '<>', EstadoGasto::Borrador->value)
            ->when($estados !== null, fn (Builder $b) => $b->whereIn('g.estado', $estados ?? []))
            ->leftJoin('categorias_gasto as cp', 'cp.id', '=', 'c.padre_id')
            ->leftJoin('zonas as z', 'z.id', '=', 'g.zona_id')
            ->leftJoin('regiones as rg', 'rg.id', '=', 'g.region_id')
            ->leftJoin('cajas as cj', 'cj.id', '=', 'g.caja_id')
            ->leftJoin('sesiones_caja as sc', 'sc.id', '=', 'g.sesion_caja_id')
            ->leftJoin('movimientos_caja as mc', 'mc.id', '=', 'g.movimiento_caja_id')
            ->leftJoin('cuentas_bancarias as cb', 'cb.id', '=', 'g.cuenta_bancaria_id')
            ->leftJoin('proveedores_gasto as pv', 'pv.id', '=', 'g.proveedor_id')
            ->leftJoin('centros_costos as cc', 'cc.id', '=', 'g.centro_costo_id')
            ->leftJoin('users as us', 'us.id', '=', 'g.solicitado_por')
            ->leftJoin('users as ua', 'ua.id', '=', 'g.autorizado_por')
            ->leftJoin('users as up', 'up.id', '=', 'g.pagado_por')
            ->leftJoin('users as uat', 'uat.id', '=', 'g.atribuido_usuario_id')
            ->leftJoin('rutas as rt', 'rt.id', '=', 'g.atribuido_ruta_id')
            ->leftJoin('polizas as pzr', 'pzr.id', '=', 'g.poliza_reconocimiento_id')
            ->leftJoin('polizas as pzp', 'pzp.id', '=', 'g.poliza_pago_id')
            ->leftJoin('sucursales as sd', 'sd.id', '=', 'g.sucursal_destino_id')
            ->select([
                'g.id', 'g.uuid', 'g.folio', 'g.estado', 'g.fecha_gasto', 'g.registrado_en', 'g.concepto', 'g.observacion', 'g.justificacion',
                'g.subtotal', 'g.iva', 'g.total', 'g.monto_empleado', 'g.monto_empresa', 'g.moneda', 'g.medio_pago', 'g.referencia_pago',
                'g.fecha_pago', 'g.autorizado_en', 'g.pagado_en', 'g.alcance_atribucion', 'g.prorrateado', 'g.periodo_recurrente', 'g.motivo_cierre',
                's.codigo as sucursal_codigo', 's.nombre as sucursal', 'z.nombre as zona', 'rg.nombre as region',
                'c.clave as categoria_clave', 'c.nombre as categoria', 'cp.nombre as categoria_padre',
                'cl.clave as clasificacion_clave', 'cl.nombre as clasificacion', 'cl.tipo_kpi', 'cl.cuenta_para_opex', 'cl.cuenta_para_ebitda',
                'cj.codigo as caja_codigo', 'cj.nombre as caja_nombre', 'sc.folio as sesion_folio', 'sc.numero_ciclo as sesion_ciclo',
                'sc.fecha_operativa as sesion_fecha_operativa', 'mc.monto as monto_caja',
                'cb.alias as cuenta_alias', 'cb.numero_cuenta_ultimos4 as cuenta_ultimos4',
                'pv.nombre as proveedor', 'pv.rfc_mascara as proveedor_rfc', 'cc.clave as centro_costo_clave', 'cc.nombre as centro_costo',
                'us.name as solicitado_por', 'ua.name as autorizado_por', 'up.name as pagado_por',
                'uat.name as atribuido_colaborador', 'uat.uuid as atribuido_colaborador_uuid', 'rt.clave as atribuido_ruta_clave', 'rt.nombre as atribuido_ruta',
                'pzr.folio as poliza_reconocimiento', 'pzp.folio as poliza_pago', 'sd.nombre as sucursal_destino',
            ])
            ->selectRaw("{$autorizadores} AS autorizaciones")
            ->selectRaw("{$prorrateo} AS prorrateo")
            ->selectRaw('cf.uuid_fiscal, cf.rfc_emisor_mascara, cf.n_comprobantes')
            ->leftJoinSub(
                $this->db()->table('comprobantes_gasto')
                    ->selectRaw('gasto_id, (array_agg(uuid_fiscal ORDER BY id DESC) FILTER (WHERE uuid_fiscal IS NOT NULL))[1] AS uuid_fiscal')
                    ->selectRaw('(array_agg(rfc_emisor_mascara ORDER BY id DESC) FILTER (WHERE uuid_fiscal IS NOT NULL))[1] AS rfc_emisor_mascara, count(*) AS n_comprobantes')
                    ->where('empresa_id', $empresaId)->groupBy('gasto_id'),
                'cf', 'cf.gasto_id', '=', 'g.id'
            )
            ->orderBy('g.fecha_gasto')->orderBy('g.id');

        foreach ($q->cursor() as $f) {
            $fecha = static fn (mixed $v): ?string => $v !== null ? CarbonImmutable::parse((string) $v)->setTimezone($zona)->toIso8601String() : null;
            yield [
                'folio' => (string) $f->folio,
                'uuid' => (string) $f->uuid,
                'estado' => (string) $f->estado,
                'estatus_lendus' => EstadoGasto::from((string) $f->estado)->estatusLendus(),
                'fecha_gasto' => substr((string) $f->fecha_gasto, 0, 10),
                'registrado_en' => $fecha($f->registrado_en),
                'sucursal_codigo' => (string) $f->sucursal_codigo,
                'sucursal' => (string) $f->sucursal,
                'zona' => $f->zona !== null ? (string) $f->zona : null,
                'region' => $f->region !== null ? (string) $f->region : null,
                'caja_codigo' => $f->caja_codigo !== null ? (string) $f->caja_codigo : null,
                'caja' => $f->caja_nombre !== null ? (string) $f->caja_nombre : null,
                'sesion_caja_folio' => $f->sesion_folio !== null ? (string) $f->sesion_folio : null,
                'sesion_caja_ciclo' => $f->sesion_ciclo !== null ? (int) $f->sesion_ciclo : null,
                'sesion_fecha_operativa' => $f->sesion_fecha_operativa !== null ? substr((string) $f->sesion_fecha_operativa, 0, 10) : null,
                'monto_aplicado_caja' => $f->monto_caja !== null ? Decimal::texto((string) $f->monto_caja) : null,
                'medio_pago' => (string) $f->medio_pago,
                'cuenta_bancaria' => $f->cuenta_alias !== null ? $f->cuenta_alias.' ****'.$f->cuenta_ultimos4 : null,
                'referencia_pago' => $f->referencia_pago !== null ? self::seguro((string) $f->referencia_pago) : null,
                'categoria_clave' => (string) $f->categoria_clave,
                'categoria' => (string) $f->categoria,
                'categoria_padre' => $f->categoria_padre !== null ? (string) $f->categoria_padre : null,
                'clasificacion_clave' => (string) $f->clasificacion_clave,
                'clasificacion' => (string) $f->clasificacion,
                'tipo_kpi' => (string) $f->tipo_kpi,
                'cuenta_para_opex' => (bool) $f->cuenta_para_opex,
                'cuenta_para_ebitda' => (bool) $f->cuenta_para_ebitda,
                'concepto' => self::seguro((string) $f->concepto),
                'descripcion' => $f->observacion !== null ? self::seguro((string) $f->observacion) : null,
                'justificacion' => $f->justificacion !== null ? self::seguro((string) $f->justificacion) : null,
                'proveedor' => $f->proveedor !== null ? self::seguro((string) $f->proveedor) : null,
                'proveedor_rfc' => $f->proveedor_rfc !== null ? (string) $f->proveedor_rfc : null,
                'subtotal' => Decimal::texto((string) $f->subtotal),
                'iva' => Decimal::texto((string) $f->iva),
                'total' => Decimal::texto((string) $f->total),
                'monto_empleado' => Decimal::texto((string) $f->monto_empleado),
                'monto_empresa' => Decimal::texto((string) $f->monto_empresa),
                'moneda' => (string) $f->moneda,
                'alcance_atribucion' => (string) $f->alcance_atribucion,
                'atribuido_colaborador' => $f->atribuido_colaborador !== null ? (string) $f->atribuido_colaborador : null,
                'atribuido_colaborador_uuid' => $f->atribuido_colaborador_uuid !== null ? (string) $f->atribuido_colaborador_uuid : null,
                'atribuido_ruta_clave' => $f->atribuido_ruta_clave !== null ? (string) $f->atribuido_ruta_clave : null,
                'atribuido_ruta' => $f->atribuido_ruta !== null ? (string) $f->atribuido_ruta : null,
                'prorrateado' => (bool) $f->prorrateado,
                'prorrateo' => $f->prorrateo !== null ? (string) $f->prorrateo : null,
                'solicitado_por' => $f->solicitado_por !== null ? (string) $f->solicitado_por : null,
                'autorizado_por' => $f->autorizado_por !== null ? (string) $f->autorizado_por : null,
                'autorizaciones' => $f->autorizaciones !== null ? (string) $f->autorizaciones : null,
                'autorizado_en' => $fecha($f->autorizado_en),
                'pagado_por' => $f->pagado_por !== null ? (string) $f->pagado_por : null,
                'pagado_en' => $fecha($f->pagado_en),
                'fecha_pago' => $f->fecha_pago !== null ? substr((string) $f->fecha_pago, 0, 10) : null,
                'comprobantes' => (int) ($f->n_comprobantes ?? 0),
                'uuid_fiscal' => $f->uuid_fiscal !== null ? (string) $f->uuid_fiscal : null,
                'rfc_emisor' => $f->rfc_emisor_mascara !== null ? (string) $f->rfc_emisor_mascara : null,
                'centro_costo_clave' => $f->centro_costo_clave !== null ? (string) $f->centro_costo_clave : null,
                'centro_costo' => $f->centro_costo !== null ? (string) $f->centro_costo : null,
                'poliza_reconocimiento' => $f->poliza_reconocimiento !== null ? (string) $f->poliza_reconocimiento : null,
                'poliza_pago' => $f->poliza_pago !== null ? (string) $f->poliza_pago : null,
                'sucursal_destino' => $f->sucursal_destino !== null ? (string) $f->sucursal_destino : null,
                'periodo_recurrente' => $f->periodo_recurrente !== null ? (string) $f->periodo_recurrente : null,
                'motivo_cierre' => $f->motivo_cierre !== null ? self::seguro((string) $f->motivo_cierre) : null,
            ];
        }
    }

    /**
     * Renglones de atribución (uno por gasto directo o por renglón de prorrateo) unidos a gasto,
     * categoría y clasificación, con los filtros comunes.
     *
     * @param  FiltrosCosto  $filtros
     */
    private function costos(CarbonImmutable $desde, CarbonImmutable $hasta, array $filtros): Builder
    {
        if ($hasta->lessThan($desde)) {
            throw new InvalidArgumentException('El rango de fechas es inválido.');
        }
        $empresaId = $this->contexto->idRequerido();
        $directos = $this->db()->table('gastos as gd')
            ->where('gd.empresa_id', $empresaId)->where('gd.prorrateado', false)
            ->selectRaw("gd.id AS gasto_id, 'directo' AS origen, gd.atribuido_usuario_id AS usuario_id, gd.atribuido_ruta_id AS ruta_id, gd.sucursal_id, gd.monto_empresa AS monto");
        $prorrateos = $this->db()->table('prorrateos_gasto as p')
            ->join('gastos as gp', 'gp.id', '=', 'p.gasto_id')
            ->leftJoin('rutas as rp', 'rp.id', '=', 'p.ruta_id')
            ->where('p.empresa_id', $empresaId)
            ->selectRaw("p.gasto_id, 'prorrateo' AS origen, p.usuario_id, p.ruta_id, COALESCE(p.sucursal_id, rp.sucursal_id, gp.sucursal_id) AS sucursal_id, p.monto");

        $sucursales = $filtros['sucursales'] ?? null;
        $clasificaciones = $filtros['clasificaciones'] ?? null;

        return $this->db()->table($directos->unionAll($prorrateos), 'a')
            ->join('gastos as g', 'g.id', '=', 'a.gasto_id')
            ->join('categorias_gasto as c', 'c.id', '=', 'g.categoria_id')
            ->join('clasificaciones_gasto as cl', 'cl.id', '=', 'g.clasificacion_id')
            ->where('g.empresa_id', $empresaId)
            ->whereBetween('g.fecha_gasto', [$desde->toDateString(), $hasta->toDateString()])
            ->whereIn('g.estado', EstadoGasto::valoresAplicados())
            ->when($sucursales !== null, fn (Builder $b) => $b->whereIn('a.sucursal_id', $sucursales === [] ? [0] : $sucursales))
            ->when($clasificaciones !== null, fn (Builder $b) => $b->whereIn('cl.clave', $clasificaciones === [] ? [''] : $clasificaciones))
            ->when((bool) ($filtros['solo_opex'] ?? false), fn (Builder $b) => $b->where('cl.cuenta_para_opex', true));
    }

    /**
     * @param  list<string>  $select
     * @param  list<string>  $grupo
     * @param  FiltrosCosto  $filtros
     * @return Generator<int, array<string, mixed>>
     */
    private function agrupado(Builder $q, array $select, array $grupo, array $filtros, bool $conAlcance = false): Generator
    {
        $extra = [];
        foreach ($filtros['agrupar'] ?? [] as $g) {
            $extra = array_merge($extra, match ($g) {
                'categoria' => ['c.clave', 'c.nombre'],
                'clasificacion' => ['cl.clave', 'cl.nombre', 'cl.tipo_kpi', 'cl.cuenta_para_opex'],
                default => throw new InvalidArgumentException("Agrupación inválida: {$g}"),
            });
        }
        $columnas = array_merge($grupo, $extra);
        $q->select(array_merge($select, array_map(fn (string $c) => $c.' as '.str_replace('.', '_', $c), $extra)))
            ->selectRaw('COUNT(DISTINCT a.gasto_id) AS gastos')
            ->selectRaw("COALESCE(SUM(a.monto) FILTER (WHERE a.origen = 'directo'), 0)::text AS directo")
            ->selectRaw("COALESCE(SUM(a.monto) FILTER (WHERE a.origen = 'prorrateo'), 0)::text AS prorrateado")
            ->selectRaw('COALESCE(SUM(a.monto), 0)::text AS total')
            ->selectRaw('COALESCE(SUM(a.monto) FILTER (WHERE cl.cuenta_para_opex), 0)::text AS opex')
            ->selectRaw('COALESCE(SUM(a.monto) FILTER (WHERE cl.cuenta_para_ebitda), 0)::text AS ebitda')
            ->when($conAlcance, fn (Builder $b) => $b->selectRaw("COALESCE(SUM(a.monto) FILTER (WHERE g.alcance_atribucion IN ('zona','region','empresa')), 0)::text AS alcance_superior"))
            ->groupBy($columnas)
            ->orderBy($columnas[0]);
        foreach ($extra as $c) {
            $q->orderBy($c);
        }

        foreach ($q->cursor() as $f) {
            $fila = (array) $f;
            $fila['gastos'] = (int) $fila['gastos'];
            foreach (['directo', 'prorrateado', 'total', 'opex', 'ebitda', 'alcance_superior'] as $m) {
                if (array_key_exists($m, $fila)) {
                    $fila[$m] = Decimal::texto((string) $fila[$m]);
                }
            }
            yield $fila;
        }
    }

    /**
     * @param  list<int>|null  $sucursales
     */
    private function base(CarbonImmutable $desde, CarbonImmutable $hasta, ?array $sucursales, bool $soloAplicados): Builder
    {
        if ($hasta->lessThan($desde)) {
            throw new InvalidArgumentException('El rango de fechas es inválido.');
        }

        return $this->db()->table('gastos as g')
            ->join('sucursales as s', 's.id', '=', 'g.sucursal_id')
            ->join('categorias_gasto as c', 'c.id', '=', 'g.categoria_id')
            ->join('clasificaciones_gasto as cl', 'cl.id', '=', 'g.clasificacion_id')
            ->where('g.empresa_id', $this->contexto->idRequerido())
            ->whereBetween('g.fecha_gasto', [$desde->toDateString(), $hasta->toDateString()])
            ->when($soloAplicados, fn (Builder $q) => $q->whereIn('g.estado', EstadoGasto::valoresAplicados()))
            ->when($sucursales !== null, fn (Builder $q) => $q->whereIn('g.sucursal_id', $sucursales === [] ? [0] : $sucursales));
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->conexion);
    }

    /** Anti-inyección de fórmulas: texto que empieza con = + - @ tab o CR se antepone con apóstrofo. */
    public static function seguro(string $texto): string
    {
        return preg_match('/^[=+\-@\t\r]/', $texto) ? "'".$texto : $texto;
    }
}
