<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Enums\TipoColumna as T;
use App\Dominios\Reportes\Permisos;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\Rule;

/**
 * Detalle de gastos (una fila por gasto) con todas sus columnas: sucursal, ruta/nodo, caja y sesión,
 * fechas, concepto, categoría, clasificación OPEX, proveedor, montos, atribuido a, autorizado por,
 * comprobación. Personalizable (columnas, agrupación con subtotales, orden, PDF).
 */
final class GastosDetallado extends DefinicionReporteBase
{
    private const ORDEN = [
        'sucursal' => 's.nombre', 'nodo' => 'n.nombre', 'caja' => 'cj.nombre', 'categoria' => 'c.nombre', 'categoria_padre' => 'cp.nombre',
        'clasificacion' => 'cl.nombre', 'tipo_kpi' => 'cl.tipo_kpi', 'fecha_gasto' => 'g.fecha_gasto', 'folio' => 'g.folio',
        'estado' => 'g.estado', 'atribuido_a' => 'COALESCE(uat.name, rt.nombre)', 'solicitado_por' => 'us.name', 'proveedor' => 'pv.nombre', 'medio_pago' => 'g.medio_pago', 'total' => 'g.total',
        'monto_empresa' => 'g.monto_empresa', 'centro_costo' => 'cc.nombre',
    ];

    public function clave(): string
    {
        return 'gastos_detallado';
    }

    public function nombre(): string
    {
        return 'Gastos detallado';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_GASTOS_DETALLADO;
    }

    public function reglas(): array
    {
        return RangoReporte::reglas() + [
            'solo_aplicados' => ['nullable', 'boolean'],
            'estados' => ['nullable', 'array'],
            'estados.*' => [Rule::in(array_map(fn (EstadoGasto $e) => $e->value, EstadoGasto::cases()))],
            'tipo_kpi' => ['nullable', 'string', 'max:40'],
        ];
    }

    public function columnas(): array
    {
        return [
            new Columna('folio', 'Folio', T::Codigo), new Columna('fecha_gasto', 'Fecha gasto', T::Fecha),
            new Columna('registrado_en', 'Registrado en', T::Texto), new Columna('estado', 'Estado', T::Codigo),
            new Columna('sucursal', 'Sucursal'), new Columna('nodo', 'Ruta / nodo'), new Columna('centro_costo', 'Centro de costos'),
            new Columna('caja', 'Caja'), new Columna('sesion_caja', 'Sesión de caja', T::Codigo),
            new Columna('concepto', 'Concepto'), new Columna('observacion', 'Observación'), new Columna('justificacion', 'Justificación'),
            new Columna('categoria_padre', 'Categoría'), new Columna('categoria', 'Subcategoría'),
            new Columna('clasificacion', 'Clasificación OPEX'), new Columna('tipo_kpi', 'Tipo KPI', T::Codigo),
            new Columna('proveedor', 'Proveedor'), new Columna('medio_pago', 'Medio de pago', T::Codigo),
            new Columna('subtotal', 'Subtotal', T::Monto), new Columna('iva', 'IVA', T::Monto), new Columna('total', 'Total', T::Monto),
            new Columna('monto_empleado', 'Pagado por empleado', T::Monto), new Columna('monto_empresa', 'Pagado por empresa', T::Monto),
            new Columna('atribuido_a', 'Atribuido a (colaborador / ruta)'), new Columna('prorrateado', 'Prorrateado', T::SiNo), new Columna('solicitado_por', 'Solicitado por'), new Columna('autorizado_por', 'Autorizado por'),
            new Columna('autorizado_en', 'Fecha autorización', T::Fecha), new Columna('pagado_por', 'Pagado por'),
            new Columna('fecha_pago', 'Fecha pago', T::Fecha), new Columna('comprobado', 'Comprobado', T::SiNo),
            new Columna('comprobantes', 'Comprobantes', T::Entero, false),
        ];
    }

    public function ordenables(): array
    {
        return array_keys(self::ORDEN);
    }

    public function disenoPredeterminado(): array
    {
        return [
            'columnas' => ['fecha_gasto', 'folio', 'sucursal', 'caja', 'categoria_padre', 'categoria', 'concepto', 'clasificacion', 'atribuido_a', 'autorizado_por', 'estado', 'total', 'monto_empresa'],
            'agrupar' => [],
            'orden' => [['fecha_gasto', 'asc']],
        ];
    }

    public function contar(ContextoReporte $contexto): int
    {
        return $this->consulta($contexto)->count();
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $q = $this->ordenar($this->consulta($contexto)->select([
            'g.folio', 'g.fecha_gasto', 'g.registrado_en', 'g.estado', 's.nombre as sucursal', 'n.nombre as nodo', 'cc.nombre as centro_costo',
            'cj.nombre as caja', 'sc.folio as sesion_caja', 'g.concepto', 'g.observacion', 'g.justificacion',
            'c.nombre as categoria_hoja', 'cp.nombre as categoria_raiz', 'cl.nombre as clasificacion', 'cl.tipo_kpi', 'pv.nombre as proveedor',
            'g.medio_pago', 'g.subtotal', 'g.iva', 'g.total', 'g.monto_empleado', 'g.monto_empresa', 'g.prorrateado', 'us.name as solicitado_por',
            'ua.name as autorizado_por', 'g.autorizado_en', 'up.name as pagado_por', 'g.fecha_pago', 'g.comprobado_en',
        ])->selectRaw('COALESCE(uat.name, rt.nombre) AS atribuido_a')->selectRaw('(SELECT COUNT(*) FROM comprobantes_gasto cg WHERE cg.gasto_id = g.id) AS comprobantes'), $contexto, self::ORDEN, 'g.id');

        foreach ($this->cursorServidor($contexto->db(), $q) as $f) {
            $esSub = $f['categoria_raiz'] !== null;
            yield [
                'folio' => (string) $f['folio'],
                'fecha_gasto' => substr((string) $f['fecha_gasto'], 0, 10),
                'registrado_en' => CarbonImmutable::parse((string) $f['registrado_en'])->setTimezone($contexto->zonaHoraria)->format('d/m/Y H:i'),
                'estado' => (string) $f['estado'],
                'sucursal' => (string) $f['sucursal'],
                'nodo' => $f['nodo'],
                'centro_costo' => $f['centro_costo'],
                'caja' => $f['caja'],
                'sesion_caja' => $f['sesion_caja'],
                'concepto' => (string) $f['concepto'],
                'observacion' => $f['observacion'],
                'justificacion' => $f['justificacion'],
                'categoria_padre' => $esSub ? $f['categoria_raiz'] : $f['categoria_hoja'],
                'categoria' => $esSub ? $f['categoria_hoja'] : null,
                'clasificacion' => (string) $f['clasificacion'],
                'tipo_kpi' => (string) $f['tipo_kpi'],
                'proveedor' => $f['proveedor'],
                'medio_pago' => (string) $f['medio_pago'],
                'subtotal' => (string) $f['subtotal'],
                'iva' => (string) $f['iva'],
                'total' => (string) $f['total'],
                'monto_empleado' => (string) $f['monto_empleado'],
                'monto_empresa' => (string) $f['monto_empresa'],
                'atribuido_a' => $f['atribuido_a'],
                'prorrateado' => (bool) $f['prorrateado'] ? 'SI' : 'NO',
                'solicitado_por' => $f['solicitado_por'],
                'autorizado_por' => $f['autorizado_por'],
                'autorizado_en' => $f['autorizado_en'] !== null ? CarbonImmutable::parse((string) $f['autorizado_en'])->setTimezone($contexto->zonaHoraria)->toDateString() : null,
                'pagado_por' => $f['pagado_por'],
                'fecha_pago' => $f['fecha_pago'] !== null ? substr((string) $f['fecha_pago'], 0, 10) : null,
                'comprobado' => $f['comprobado_en'] !== null ? 'SI' : 'NO',
                'comprobantes' => (int) $f['comprobantes'],
            ];
        }
    }

    private function consulta(ContextoReporte $contexto): Builder
    {
        [$desde, $hasta] = RangoReporte::resolver($contexto);
        $estados = $contexto->parametro('estados');
        $tipoKpi = $contexto->parametro('tipo_kpi');

        return ConsultaGastosReporte::base($contexto, $desde, $hasta, (bool) $contexto->parametro('solo_aplicados', false))
            ->leftJoin('categorias_gasto as cp', 'cp.id', '=', 'c.padre_id')
            ->leftJoin('nodos_operativos as n', 'n.id', '=', 'g.nodo_operativo_id')
            ->leftJoin('centros_costos as cc', 'cc.id', '=', 'g.centro_costo_id')
            ->leftJoin('sesiones_caja as sc', 'sc.id', '=', 'g.sesion_caja_id')
            ->leftJoin('cajas as cj', 'cj.id', '=', 'sc.caja_id')
            ->leftJoin('proveedores_gasto as pv', 'pv.id', '=', 'g.proveedor_id')
            ->leftJoin('users as us', 'us.id', '=', 'g.solicitado_por')
            ->leftJoin('users as uat', 'uat.id', '=', 'g.atribuido_usuario_id')
            ->leftJoin('rutas as rt', 'rt.id', '=', 'g.atribuido_ruta_id')
            ->leftJoin('users as ua', 'ua.id', '=', 'g.autorizado_por')
            ->leftJoin('users as up', 'up.id', '=', 'g.pagado_por')
            ->when(is_array($estados) && $estados !== [], fn ($q) => $q->whereIn('g.estado', $estados))
            ->when(is_string($tipoKpi) && $tipoKpi !== '', fn ($q) => $q->where('cl.tipo_kpi', $tipoKpi));
    }
}
