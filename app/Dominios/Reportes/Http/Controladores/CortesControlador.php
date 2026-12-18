<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Http\Controladores;

use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Modelos\Corte;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\ServicioCortes;
use App\Nucleo\Api\Paginacion\PaginaCursor;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Cortes: consulta, historial, agregados y cierre (Idempotency-Key). No existe reapertura: una
 * corrección es un corte correctivo (parámetro `corrige` + permiso reportes.corte.correctivo).
 */
final class CortesControlador extends ControladorReportes
{
    public function index(Request $request): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::CORTE_VER);
        $f = $request->validate(['tipo' => ['nullable', Rule::in(TipoCorte::valores())], 'estado' => ['nullable', 'string', 'max:10']]);
        $cortes = Corte::query()
            ->when($f['tipo'] ?? null, fn ($q, $t) => $q->where('tipo', $t))
            ->when($f['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->orderByDesc('fecha_corte')->orderByDesc('id')->cursorPaginate(50);

        return response()->json(PaginaCursor::conAliasRaiz($cortes, array_map(fn (Corte $c) => $c->aArreglo(), $cortes->items())));
    }

    public function show(Request $request, Corte $corte): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::CORTE_VER);
        $historial = DB::table('historial_estados_corte')->where('corte_id', $corte->id)->orderBy('id')
            ->get(['estado_anterior', 'estado_nuevo', 'datos', 'created_at'])->map(fn ($h) => [
                'estado_anterior' => $h->estado_anterior, 'estado_nuevo' => $h->estado_nuevo,
                'datos' => $h->datos !== null ? json_decode((string) $h->datos, true) : null, 'en' => (string) $h->created_at,
            ])->all();
        $snapshots = DB::table('snapshots_corte')->where('corte_id', $corte->id)->orderBy('proveedor')
            ->get(['proveedor', 'filas', 'sumas_control', 'generado_en'])->map(fn ($s) => [
                'proveedor' => $s->proveedor, 'filas' => (int) $s->filas,
                'sumas_control' => json_decode((string) $s->sumas_control, true), 'generado_en' => (string) $s->generado_en,
            ])->all();

        return response()->json(['data' => $corte->aArreglo() + ['historial' => $historial, 'snapshots' => $snapshots]]);
    }

    /**
     * Agregados del corte por sucursal, gestor, producto o tramo de atraso. Regla 3: nunca se exponen ids
     * internos; cada grupo trae su uuid público (`grupo`) y su nombre para mostrar (`nombre`).
     * `por` admite sucursal|gestor|producto|bucket (y, por compatibilidad, sucursal_id|gestor_colaborador_id|producto_id).
     */
    public function agregados(Request $request, Corte $corte): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::SNAPSHOT_VER);
        $alias = ['sucursal' => 'sucursal_id', 'gestor' => 'gestor_colaborador_id', 'producto' => 'producto_id', 'bucket' => 'bucket'];
        $pedido = (string) $request->query('por', 'bucket');
        $columna = $alias[$pedido] ?? (in_array($pedido, $alias, true) ? $pedido : 'bucket');
        $por = (string) array_search($columna, $alias, true);

        $q = DB::table('agregados_corte_cartera as a')->where('a.corte_id', $corte->id);
        [$grupo, $nombre] = match ($columna) {
            'sucursal_id' => (function () use ($q) {
                $q->leftJoin('sucursales as g', 'g.id', '=', 'a.sucursal_id');

                return ['g.uuid::text', 'g.nombre'];
            })(),
            'gestor_colaborador_id' => (function () use ($q) {
                $q->leftJoin('colaboradores as g', 'g.id', '=', 'a.gestor_colaborador_id')->leftJoin('personas as gp', 'gp.id', '=', 'g.persona_id');

                return ['g.uuid::text', 'gp.nombre_completo'];
            })(),
            'producto_id' => (function () use ($q) {
                $q->leftJoin('productos_crediticios as g', 'g.id', '=', 'a.producto_id');

                return ['g.uuid::text', 'g.nombre'];
            })(),
            default => ['a.bucket', 'a.bucket'],
        };

        $filas = $q->groupByRaw("{$grupo}, {$nombre}")->orderByRaw("{$nombre} NULLS LAST")
            ->selectRaw("{$grupo} AS grupo, {$nombre} AS nombre, SUM(a.contratos) AS contratos, SUM(a.saldo_capital)::text AS saldo_capital, SUM(a.saldo_actual)::text AS saldo_actual, SUM(a.cartera_vencida)::text AS cartera_vencida, SUM(a.total_atrasado)::text AS total_atrasado")
            ->get()->map(fn ($f) => array_merge((array) $f, ['contratos' => (int) $f->contratos]))->all();

        return response()->json(['data' => ['por' => $por, 'grupos' => $filas]]);
    }

    public function cerrar(Request $request, ServicioCortes $servicio): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::CORTE_CERRAR);
        $d = $request->validate([
            'tipo' => ['required', Rule::in(TipoCorte::valores())],
            'fecha_corte' => ['required', 'date_format:Y-m-d'],
            'corrige' => ['nullable', 'uuid'],
            'observaciones' => ['nullable', 'string', 'max:1000'],
        ]);
        $corrige = null;
        if (isset($d['corrige'])) {
            $this->autorizador->verificar($usuario, Permisos::CORTE_CORRECTIVO);
            $corrige = Corte::query()->where('uuid', $d['corrige'])->firstOrFail();
        }

        return $this->idempotente($request, 'reportes.corte.cerrar', $d, function () use ($servicio, $d, $usuario, $corrige) {
            /** @var CarbonImmutable $fecha */
            $fecha = CarbonImmutable::createFromFormat('!Y-m-d', $d['fecha_corte']);
            $corte = $servicio->cerrar(TipoCorte::from($d['tipo']), $fecha, $usuario, $corrige, $d['observaciones'] ?? null);

            return [['data' => $corte->aArreglo()], $corte];
        }, 201);
    }
}
