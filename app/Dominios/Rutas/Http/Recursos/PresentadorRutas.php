<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Http\Recursos;

use App\Dominios\Rutas\Modelos\AlertaGeocerca;
use App\Dominios\Rutas\Modelos\CoberturaRuta;
use App\Dominios\Rutas\Modelos\Evidencia;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Modelos\PuntoRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Modelos\VisitaCampo;
use App\Dominios\Rutas\Servicios\ServicioRutas;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Representación JSON del dominio: solo uuids públicos (nunca ids internos), coordenadas con nombre
 * explícito (latitud/longitud), métricas decimales como cadena.
 */
final class PresentadorRutas
{
    /**
     * Llaves foráneas → tabla del uuid público, por modelo. Se usan para precargar en lote los uuid
     * de una página completa (una consulta por tabla) en lugar de una consulta por campo y fila.
     */
    private const REFERENCIAS = [
        Ruta::class => ['sucursal_id' => 'sucursales', 'nodo_id' => 'nodos_operativos', 'gestor_titular_id' => 'users', 'gestor_suplente_id' => 'users', 'geocerca_id' => 'geocercas', 'caja_id' => 'cajas'],
        JornadaCampo::class => ['usuario_id' => 'users', 'ruta_id' => 'rutas', 'sucursal_id' => 'sucursales', 'dispositivo_id' => 'dispositivos', 'cobertura_id' => 'coberturas_ruta', 'cerrada_por' => 'users'],
        CoberturaRuta::class => ['ruta_id' => 'rutas', 'gestor_titular_id' => 'users', 'gestor_volante_id' => 'users', 'sucursal_volante_id' => 'sucursales', 'solicitada_por' => 'users', 'autorizada_por' => 'users'],
        AlertaGeocerca::class => ['jornada_id' => 'jornadas_campo', 'ruta_id' => 'rutas', 'usuario_id' => 'users', 'atendida_por' => 'users'],
        VisitaCampo::class => ['usuario_id' => 'users', 'jornada_id' => 'jornadas_campo', 'ruta_id' => 'rutas', 'punto_ruta_id' => 'puntos_ruta', 'sucursal_id' => 'sucursales', 'cliente_id' => 'clientes', 'domicilio_id' => 'domicilios'],
    ];

    /** Tablas con columna geography `ubicacion` cuya latitud/longitud se precarga. */
    private const UBICACIONES = [AlertaGeocerca::class => 'alertas_geocerca', VisitaCampo::class => 'visitas_campo'];

    /** @var array<string, array<int, string|null>> */
    private static array $uuids = [];

    /** @var array<string, array<int, stdClass>> */
    private static array $ubicaciones = [];

    /** @var array<int, mixed>|null */
    private static ?array $encargadosCaja = null;

    /**
     * Presenta una página de modelos con sus referencias precargadas en lote (sin N+1). La precarga
     * vive solo durante esta llamada.
     *
     * @template T of Model
     *
     * @param  iterable<T>  $modelos
     * @param  Closure(T): array<string, mixed>  $presentar
     * @return list<array<string, mixed>>
     */
    public static function lista(iterable $modelos, Closure $presentar): array
    {
        $modelos = is_array($modelos) ? array_values($modelos) : iterator_to_array($modelos, false);
        self::precargar($modelos);

        try {
            return array_map($presentar, $modelos);
        } finally {
            self::$uuids = [];
            self::$ubicaciones = [];
            self::$encargadosCaja = null;
        }
    }

    /**
     * @param  list<Model>  $modelos
     */
    private static function precargar(array $modelos): void
    {
        $ids = [];
        $propios = [];
        foreach ($modelos as $m) {
            foreach (self::REFERENCIAS[$m::class] ?? [] as $campo => $tabla) {
                $id = $m->getAttribute($campo);
                if ($id !== null) {
                    $ids[$tabla][(int) $id] = null;
                }
            }
            $propios[$m::class][] = (int) $m->getKey();
        }

        foreach ($ids as $tabla => $mapa) {
            foreach (DB::table($tabla)->whereIn('id', array_keys($mapa))->pluck('uuid', 'id') as $id => $uuid) {
                $mapa[(int) $id] = $uuid === null ? null : (string) $uuid;
            }
            self::$uuids[$tabla] = $mapa;
        }

        foreach (self::UBICACIONES as $clase => $tabla) {
            if (! isset($propios[$clase])) {
                continue;
            }
            $filas = DB::table($tabla)->whereIn('id', $propios[$clase])
                ->get(['id', DB::raw('ST_Y(ubicacion::geometry) AS lat'), DB::raw('ST_X(ubicacion::geometry) AS lng')]);
            self::$ubicaciones[$tabla] = $filas->keyBy(fn (stdClass $f) => (int) $f->id)->all();
        }

        if (isset($ids['cajas'])) {
            self::$encargadosCaja = DB::table('cajas')->whereIn('id', array_keys($ids['cajas']))->pluck('responsable_usuario_id', 'id')->all();
        }
    }

    private static function ubicacion(string $tabla, int $id): ?stdClass
    {
        if (isset(self::$ubicaciones[$tabla])) {
            return self::$ubicaciones[$tabla][$id] ?? null;
        }

        $fila = DB::selectOne("SELECT ST_Y(ubicacion::geometry) AS lat, ST_X(ubicacion::geometry) AS lng FROM {$tabla} WHERE id = ?", [$id]);

        return $fila instanceof stdClass ? $fila : null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function ruta(Ruta $ruta, bool $detalle = false): array
    {
        $datos = [
            'uuid' => $ruta->uuid,
            'clave' => $ruta->clave,
            'nombre' => $ruta->nombre,
            'descripcion' => $ruta->descripcion,
            'estado' => $ruta->estado->value,
            'sucursal_uuid' => self::uuid('sucursales', $ruta->sucursal_id),
            'nodo_uuid' => self::uuid('nodos_operativos', $ruta->nodo_id),
            'gestor_titular_uuid' => self::uuid('users', $ruta->gestor_titular_id),
            'gestor_suplente_uuid' => self::uuid('users', $ruta->gestor_suplente_id),
            'dias_operacion' => array_map('intval', $ruta->dias_operacion),
            'geocerca_uuid' => self::uuid('geocercas', $ruta->geocerca_id),
            'caja_uuid' => self::uuid('cajas', $ruta->caja_id),
            'advertencias' => self::$encargadosCaja !== null && $ruta->caja_id !== null
                ? ServicioRutas::advertenciasConEncargado($ruta, self::$encargadosCaja[$ruta->caja_id] ?? null)
                : ServicioRutas::advertencias($ruta),
            'radio_corredor_metros' => $ruta->radio_corredor_metros,
            'tolerancia_metros' => $ruta->tolerancia_metros,
            'radio_visita_metros' => $ruta->radio_visita_metros,
            'creada_en' => self::fecha($ruta->created_at),
        ];

        if ($detalle) {
            $geo = DB::selectOne('SELECT ST_AsGeoJSON(trayecto_planeado, 7) AS trayecto, ST_AsGeoJSON(corredor, 7) AS corredor FROM rutas WHERE id = ?', [$ruta->id]);
            $datos['trayecto_planeado'] = ($geo->trayecto ?? null) === null ? null : json_decode((string) $geo->trayecto, true);
            $datos['corredor'] = ($geo->corredor ?? null) === null ? null : json_decode((string) $geo->corredor, true);
            $datos['puntos'] = $ruta->puntos()->get()->map(fn (PuntoRuta $p) => self::puntoRuta($p))->all();
        }

        return $datos;
    }

    /**
     * Parada planeada con la coordenada del domicilio (para el paquete offline del gestor).
     *
     * @return array<string, mixed>
     */
    public static function puntoRuta(PuntoRuta $p): array
    {
        $ubicacion = $p->domicilio_id === null ? null
            : DB::selectOne('SELECT ST_Y(ubicacion::geometry) AS lat, ST_X(ubicacion::geometry) AS lng FROM domicilios WHERE id = ?', [$p->domicilio_id]);

        return [
            'uuid' => $p->uuid,
            'orden' => $p->orden,
            'nombre' => $p->nombre,
            'cliente_uuid' => self::uuid('clientes', $p->cliente_id),
            'domicilio_uuid' => self::uuid('domicilios', $p->domicilio_id),
            'latitud' => $ubicacion?->lat === null ? null : (float) $ubicacion->lat,
            'longitud' => $ubicacion?->lng === null ? null : (float) $ubicacion->lng,
            'ventana_inicio' => $p->ventana_inicio,
            'ventana_fin' => $p->ventana_fin,
            'dias_semana' => $p->dias_semana,
            'notas' => $p->notas,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function jornada(JornadaCampo $j): array
    {
        return [
            'uuid' => $j->uuid,
            'estado' => $j->estado->value,
            'gestor_uuid' => self::uuid('users', $j->usuario_id),
            'ruta_uuid' => self::uuid('rutas', $j->ruta_id),
            'sucursal_uuid' => self::uuid('sucursales', $j->sucursal_id),
            'dispositivo_uuid' => self::uuid('dispositivos', $j->dispositivo_id),
            'cobertura_uuid' => self::uuid('coberturas_ruta', $j->cobertura_id),
            'inicio_en' => self::fecha($j->inicio_en),
            'fin_en' => self::fecha($j->fin_en),
            'aviso_privacidad_version' => $j->aviso_privacidad_version,
            'aviso_aceptado_en' => self::fecha($j->aviso_aceptado_en),
            'estado_geocerca' => $j->estado_geocerca->value,
            'puntos_registrados' => $j->puntos_registrados,
            'ultimo_punto_en' => self::fecha($j->ultimo_punto_en),
            'distancia_recorrida_metros' => $j->distancia_recorrida_metros,
            'tiempo_activo_segundos' => $j->tiempo_activo_segundos,
            'visitas_realizadas' => $j->visitas_realizadas,
            'cerrada_por_uuid' => self::uuid('users', $j->cerrada_por),
            'motivo_cierre' => $j->motivo_cierre,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function cobertura(CoberturaRuta $c): array
    {
        return [
            'uuid' => $c->uuid,
            'ruta_uuid' => self::uuid('rutas', $c->ruta_id),
            'gestor_titular_uuid' => self::uuid('users', $c->gestor_titular_id),
            'gestor_volante_uuid' => self::uuid('users', $c->gestor_volante_id),
            'motivo' => $c->motivo->value,
            'suspende_gestor_fijo' => $c->motivo->implicaAusencia(),
            'sucursal_volante_uuid' => self::uuid('sucursales', $c->sucursal_volante_id),
            'entre_sucursales' => $c->entre_sucursales,
            'detalle' => $c->detalle,
            'desde' => self::fecha($c->desde),
            'hasta' => self::fecha($c->hasta),
            'estado' => $c->estado->value,
            'estado_efectivo' => $c->estadoEfectivo(CarbonImmutable::now())->value,
            'solicitada_por_uuid' => self::uuid('users', $c->solicitada_por),
            'autorizada_por_uuid' => self::uuid('users', $c->autorizada_por),
            'autorizada_en' => self::fecha($c->autorizada_en),
            'finalizada_en' => self::fecha($c->finalizada_en),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function alerta(AlertaGeocerca $a): array
    {
        $ubicacion = self::ubicacion('alertas_geocerca', $a->id);

        return [
            'uuid' => $a->uuid,
            'tipo' => $a->tipo->value,
            'estado' => $a->estado->value,
            'jornada_uuid' => self::uuid('jornadas_campo', $a->jornada_id),
            'ruta_uuid' => self::uuid('rutas', $a->ruta_id),
            'gestor_uuid' => self::uuid('users', $a->usuario_id),
            'abierta_en' => self::fecha($a->abierta_en),
            'cerrada_en' => self::fecha($a->cerrada_en),
            'motivo_cierre' => $a->motivo_cierre,
            'latitud' => $ubicacion?->lat === null ? null : (float) $ubicacion->lat,
            'longitud' => $ubicacion?->lng === null ? null : (float) $ubicacion->lng,
            'precision_metros' => $a->precision_metros,
            'distancia_metros' => $a->distancia_metros,
            'distancia_maxima_metros' => $a->distancia_maxima_metros,
            'tolerancia_aplicada_metros' => $a->tolerancia_aplicada_metros,
            'puntos_fuera' => $a->puntos_fuera,
            'ocurrencias' => $a->ocurrencias,
            'destinatarios' => $a->destinatarios,
            'detalles' => $a->detalles,
            'atendida_por_uuid' => self::uuid('users', $a->atendida_por),
            'atendida_en' => self::fecha($a->atendida_en),
            'nota_atencion' => $a->nota_atencion,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function visita(VisitaCampo $v): array
    {
        $ubicacion = self::ubicacion('visitas_campo', $v->id);

        return [
            'uuid' => $v->uuid,
            'estado' => $v->estado->value,
            'tipo' => $v->tipo->value,
            'gestor_uuid' => self::uuid('users', $v->usuario_id),
            'jornada_uuid' => self::uuid('jornadas_campo', $v->jornada_id),
            'ruta_uuid' => self::uuid('rutas', $v->ruta_id),
            'punto_ruta_uuid' => self::uuid('puntos_ruta', $v->punto_ruta_id),
            'sucursal_uuid' => self::uuid('sucursales', $v->sucursal_id),
            'cliente_uuid' => self::uuid('clientes', $v->cliente_id),
            'domicilio_uuid' => self::uuid('domicilios', $v->domicilio_id),
            'referencia' => $v->referencia_tipo === null ? null : ['tipo' => $v->referencia_tipo, 'id' => $v->referencia_id],
            'programada_para' => $v->programada_para?->toDateString(),
            'ventana_inicio' => $v->ventana_inicio,
            'ventana_fin' => $v->ventana_fin,
            'resultado' => $v->resultado?->value,
            'notas' => $v->notas,
            'latitud' => $ubicacion?->lat === null ? null : (float) $ubicacion->lat,
            'longitud' => $ubicacion?->lng === null ? null : (float) $ubicacion->lng,
            'precision_metros' => $v->precision_metros,
            'distancia_domicilio_metros' => $v->distancia_domicilio_metros,
            'radio_validacion_metros' => $v->radio_validacion_metros,
            'validacion_ubicacion' => $v->validacion_ubicacion?->value,
            'simulada' => $v->simulada,
            'offline' => $v->offline,
            'capturado_en' => self::fecha($v->capturado_en),
            'recibido_en' => self::fecha($v->recibido_en),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function evidencia(Evidencia $e): array
    {
        return [
            'uuid' => $e->uuid,
            'tipo' => $e->tipo->value,
            'visita_uuid' => self::uuid('visitas_campo', $e->visita_campo_id),
            'mime' => $e->mime,
            'tamano_bytes' => $e->tamano_bytes,
            'hash_sha256' => $e->hash_sha256,
            'capturado_en' => self::fecha($e->capturado_en),
            'offline' => $e->offline,
            'subida_en' => self::fecha($e->created_at),
        ];
    }

    private static function uuid(string $tabla, ?int $id): ?string
    {
        if ($id === null) {
            return null;
        }
        if (isset(self::$uuids[$tabla]) && array_key_exists($id, self::$uuids[$tabla])) {
            return self::$uuids[$tabla][$id];
        }

        $uuid = DB::table($tabla)->where('id', $id)->value('uuid');

        return $uuid === null ? null : (string) $uuid;
    }

    private static function fecha(?DateTimeInterface $fecha): ?string
    {
        return $fecha?->format(DATE_ATOM);
    }
}
