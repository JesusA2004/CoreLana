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
