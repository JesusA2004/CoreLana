<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use App\Dominios\Rutas\Enums\EstadoJornada;
use App\Dominios\Rutas\Enums\EstadoVisita;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Consultas para supervisores y mapas (MapLibre en el frontend): última posición de jornadas
 * ABIERTAS, recorrido simplificado, cobertura de rutas. Siempre filtradas por el alcance del usuario.
 */
final class ConsultasCampo
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ServicioRastreo $rastreo,
    ) {}

    /**
     * Restringe una consulta con columnas sucursal_id / nodo_id al alcance organizacional.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $q
     * @return Builder<T>
     */
    public static function filtrarAlcance(Builder $q, AlcanceUsuario $alcance, string $tabla): Builder
    {
        if ($alcance->total) {
            return $q;
        }

        $nodos = $alcance->nodos === [] ? [0] : $alcance->nodos;
        $columnaNodo = $tabla === 'visitas_campo' ? null : "{$tabla}.nodo_id";

        return $q->where(function ($w) use ($alcance, $tabla, $nodos, $columnaNodo): void {
            $w->whereIn("{$tabla}.sucursal_id", FiltroAlcance::sucursales($alcance));

            if ($columnaNodo !== null) {
                $w->orWhereIn($columnaNodo, $nodos);
            }
        });
    }

    /**
     * Última posición conocida de cada jornada abierta del alcance (nunca de jornadas cerradas).
     *
     * @return list<array<string, mixed>>
     */
    public function posicionesEnVivo(AlcanceUsuario $alcance, ?int $sucursalId = null): array
    {
        $ahora = CarbonImmutable::now();
        $empresaId = $this->contexto->idRequerido();
        $consulta = JornadaCampo::query()
            ->join('users as u', 'u.id', '=', 'jornadas_campo.usuario_id')
            ->join('rutas as r', 'r.id', '=', 'jornadas_campo.ruta_id')
            ->leftJoin('ultimas_posiciones_rastreo as up', fn ($j) => $j->on('up.empresa_id', '=', 'jornadas_campo.empresa_id')
                ->on('up.usuario_id', '=', 'jornadas_campo.usuario_id')->on('up.jornada_id', '=', 'jornadas_campo.id'))
            ->where('jornadas_campo.estado', EstadoJornada::Abierta->value)
            ->whereNotNull('jornadas_campo.ultimo_punto')
            ->when($sucursalId !== null, fn ($q) => $q->where('jornadas_campo.sucursal_id', $sucursalId))
            ->select([
                'jornadas_campo.uuid', 'jornadas_campo.inicio_en', 'jornadas_campo.ultimo_punto_en', 'jornadas_campo.ultimo_punto_precision_metros',
                'jornadas_campo.estado_geocerca', 'u.uuid as gestor_uuid', 'u.name as gestor_nombre', 'r.uuid as ruta_uuid', 'r.clave as ruta_clave',
                'up.estado_app', 'up.ultima_comunicacion_en',
            ])
            ->selectRaw('ST_Y(jornadas_campo.ultimo_punto::geometry) AS latitud, ST_X(jornadas_campo.ultimo_punto::geometry) AS longitud')
            ->orderBy('jornadas_campo.id');

        self::filtrarAlcance($consulta, $alcance, 'jornadas_campo');

        return array_values($consulta->toBase()->get()->map(fn ($f) => [
            'jornada_uuid' => $f->uuid,
            'gestor' => ['uuid' => $f->gestor_uuid, 'nombre' => $f->gestor_nombre],
            'ruta' => ['uuid' => $f->ruta_uuid, 'clave' => $f->ruta_clave],
            'latitud' => (float) $f->latitud,
            'longitud' => (float) $f->longitud,
            'precision_metros' => $f->ultimo_punto_precision_metros,
            'capturado_en' => CarbonImmutable::parse((string) $f->ultimo_punto_en)->toIso8601String(),
            'estado_geocerca' => $f->estado_geocerca,
            'estado_app' => $f->estado_app,
            'frescura' => $this->rastreo->frescura($empresaId, CarbonImmutable::parse((string) $f->ultimo_punto_en), $ahora),
            'ultima_comunicacion_en' => $f->ultima_comunicacion_en === null ? null : CarbonImmutable::parse((string) $f->ultima_comunicacion_en)->toIso8601String(),
            'inicio_en' => CarbonImmutable::parse((string) $f->inicio_en)->toIso8601String(),
        ])->all());
    }

    /**
     * Recorrido de la jornada como GeoJSON LineString simplificado (ST_Simplify en grados ≈ metros/111 320),
     * excluyendo puntos de baja precisión y saltos imposibles.
     *
     * @return array<string, mixed>
     */
    public function recorrido(JornadaCampo $jornada, float $toleranciaMetros): array
    {
        $fila = DB::selectOne(
            'WITH pts AS (
                SELECT ubicacion, capturado_en FROM puntos_rastreo
                 WHERE empresa_id = ? AND jornada_id = ? AND NOT salto_imposible
                   AND (estado_geocerca IS NULL OR estado_geocerca <> ?)
             ), linea AS (SELECT ST_MakeLine(ubicacion::geometry ORDER BY capturado_en) AS g, count(*) AS n FROM pts)
             SELECT n, ST_AsGeoJSON(ST_Simplify(g, ?), 7) AS geojson, ST_NPoints(ST_Simplify(g, ?)) AS n_simplificado,
                    COALESCE(ST_Length(g::geography), 0) AS metros
               FROM linea',
            [$jornada->empresa_id, $jornada->id, 'baja_precision', $toleranciaMetros / 111_320, $toleranciaMetros / 111_320]
        );

        $alertas = DB::select(
            'SELECT uuid, tipo, estado, abierta_en, cerrada_en, ST_Y(ubicacion::geometry) AS latitud, ST_X(ubicacion::geometry) AS longitud
               FROM alertas_geocerca WHERE empresa_id = ? AND jornada_id = ? ORDER BY abierta_en',
            [$jornada->empresa_id, $jornada->id]
        );

        return [
            'jornada_uuid' => $jornada->uuid,
            'puntos' => (int) ($fila->n ?? 0),
            'puntos_simplificados' => (int) ($fila->n_simplificado ?? 0),
            'distancia_metros' => round((float) ($fila->metros ?? 0), 2),
            'geometria' => ($fila->geojson ?? null) === null ? null : json_decode((string) $fila->geojson, true),
            'alertas' => array_map(fn ($a) => [
                'uuid' => $a->uuid, 'tipo' => $a->tipo, 'estado' => $a->estado,
                'abierta_en' => CarbonImmutable::parse((string) $a->abierta_en)->toIso8601String(),
                'cerrada_en' => $a->cerrada_en === null ? null : CarbonImmutable::parse((string) $a->cerrada_en)->toIso8601String(),
                'latitud' => $a->latitud === null ? null : (float) $a->latitud,
                'longitud' => $a->longitud === null ? null : (float) $a->longitud,
            ], $alertas),
        ];
    }

    /**
     * Cobertura de una ruta en un periodo: jornadas, distancia, visitas y paradas planeadas visitadas.
     *
     * @return array<string, mixed>
     */
    public function cobertura(Ruta $ruta, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $empresaId = $this->contexto->idRequerido();

        $jornadas = DB::selectOne(
            'SELECT count(*) AS total, COALESCE(sum(distancia_recorrida_metros), 0) AS metros, COALESCE(sum(tiempo_activo_segundos), 0) AS segundos,
                    count(DISTINCT usuario_id) AS gestores
               FROM jornadas_campo WHERE empresa_id = ? AND ruta_id = ? AND inicio_en >= ? AND inicio_en < ?',
            [$empresaId, $ruta->id, $desde, $hasta]
        );

        $visitas = DB::table('visitas_campo')->where('empresa_id', $empresaId)->where('ruta_id', $ruta->id)
            ->where(fn ($q) => $q->whereBetween('capturado_en', [$desde, $hasta])->orWhereBetween('programada_para', [$desde->toDateString(), $hasta->toDateString()]))
            ->selectRaw('estado, count(*) AS total')->groupBy('estado')->pluck('total', 'estado');

        $paradas = DB::table('puntos_ruta')->where('empresa_id', $empresaId)->where('ruta_id', $ruta->id)->count();
        $visitadas = DB::table('visitas_campo')->where('empresa_id', $empresaId)->where('ruta_id', $ruta->id)
            ->where('estado', EstadoVisita::Realizada->value)->whereNotNull('punto_ruta_id')
            ->whereBetween('capturado_en', [$desde, $hasta])->distinct()->count('punto_ruta_id');

        $alertas = DB::table('alertas_geocerca')->where('empresa_id', $empresaId)->where('ruta_id', $ruta->id)
            ->whereBetween('abierta_en', [$desde, $hasta])->selectRaw('tipo, count(*) AS total')->groupBy('tipo')->pluck('total', 'tipo');

        return [
            'ruta_uuid' => $ruta->uuid,
            'desde' => $desde->toIso8601String(),
            'hasta' => $hasta->toIso8601String(),
            'jornadas' => (int) $jornadas->total,
            'gestores' => (int) $jornadas->gestores,
            'distancia_metros' => number_format((float) $jornadas->metros, 2, '.', ''),
            'tiempo_activo_segundos' => (int) $jornadas->segundos,
            'visitas' => array_map('intval', $visitas->all()),
            'paradas_planeadas' => $paradas,
            'paradas_visitadas' => $visitadas,
            'cobertura_paradas' => $paradas === 0 ? null : number_format($visitadas / $paradas, 4, '.', ''),
            'alertas' => array_map('intval', $alertas->all()),
        ];
    }
}
