<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Enums\EstadoJornada;
use App\Dominios\Rutas\Eventos\UbicacionGestorActualizada;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Trabajos\EvaluarPuntosJornada;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ingesta por lotes de puntos de rastreo (online u offline sincronizados después). Contrato móvil
 * en docs/rutas.md («Contrato de rastreo para la app»).
 *
 * Validación POR PUNTO: un punto malo se reporta en `rechazados` con `codigo` estable y `motivo` en
 * español y NUNCA rechaza el lote (la respuesta sigue siendo 201/200). Códigos:
 *   punto_invalido, uuid_invalido, coordenadas_invalidas, precision_invalida, estado_app_invalido,
 *   fecha_invalida, fecha_futura (> rutas.rastreo.segundos_tolerancia_futuro), fecha_antigua
 *   (> rutas.rastreo.horas_antiguedad_maxima), fuera_de_jornada (detalle: antes_de_jornada |
 *   despues_de_jornada | jornada_cerrada) y fuera_de_horario. Los rechazados no se guardan.
 * Sensores opcionales con valores imposibles (rumbo, velocidad, altitud, batería) se guardan como null.
 *
 * Reglas de privacidad (sin rastreo fuera de jornada):
 *  - la jornada debe estar ABIERTA; si ya se cerró solo se aceptan puntos marcados offline capturados
 *    dentro de la jornada y enviados dentro de rutas.rastreo.horas_gracia_sincronizacion (si no, 409);
 *  - cada punto debe estar entre inicio_en y fin_en de la jornada y dentro de la ventana de jornada
 *    de la ruta (ServicioHorarioRastreo).
 *
 * Deduplicación: huella = `uuid` del punto enviado por el dispositivo (idempotencia por punto) o, si no
 * lo trae, md5(lat 7 dec | lng 7 dec | capturado_en µs); UNIQUE (jornada_id, capturado_en, huella) con
 * ON CONFLICT DO NOTHING: reenviar el mismo punto no lo duplica aunque cambie la Idempotency-Key.
 *
 * Última posición: ultimas_posiciones_rastreo se actualiza solo si el punto más nuevo del lote es más
 * reciente que la guardada (un respaldo offline tardío nunca la reemplaza). Si cambió, se difunde
 * UbicacionGestorActualizada después del commit, a lo más una vez por gestor cada N segundos.
 *
 * Lotes ≤ rutas.rastreo.lote_sincrono_max se evalúan en línea; los mayores en la cola `geolocalizacion`.
 */
final class ServicioRastreo
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    private const ORIGENES = ['gps', 'red', 'manual'];

    private const ESTADOS_APP = ['foreground', 'background'];

    public function __construct(
        private readonly ConfiguracionRutas $config,
        private readonly ServicioHorarioRastreo $horario,
        private readonly EvaluadorRastreo $evaluador,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @param  list<mixed>  $puntos
     * @return array{aceptados: int, duplicados: int, rechazados: list<array{indice: int, uuid: string|null, codigo: string, motivo: string, detalle?: string}>, evaluacion: string, estado_geocerca: string, intervalo_sugerido_s: array{foreground: int, background: int, distancia_background_metros: int}, ventana: array<string, mixed>}
     */
    public function ingestar(JornadaCampo $jornada, array $puntos, ?string $lote, ?int $dispositivoId): array
    {
        $empresaId = $this->contexto->idRequerido();
        $maximo = $this->config->entero($empresaId, 'rutas.rastreo.max_puntos_por_lote');

        if (count($puntos) > $maximo) {
            throw new ErrorRutas('lote_excedido', "El lote trae más de {$maximo} puntos: divídelo en lotes más pequeños.", 422, ['maximo' => $maximo]);
        }

        $difundir = null;

        $resultado = DB::transaction(function () use ($jornada, $puntos, $lote, $dispositivoId, $empresaId, &$difundir): array {
            /** @var JornadaCampo $jornada */
            $jornada = JornadaCampo::query()->with('ruta')->whereKey($jornada->id)->lockForUpdate()->firstOrFail();
            $ahora = CarbonImmutable::now();
            $cerrada = $jornada->estado === EstadoJornada::Cerrada;

            if ($cerrada) {
                $gracia = $this->config->entero($empresaId, 'rutas.rastreo.horas_gracia_sincronizacion');

                if ($jornada->fin_en === null || $jornada->fin_en->addHours($gracia)->lessThan($ahora)) {
                    throw new ErrorRutas('jornada_no_abierta', 'La jornada no está abierta: no se acepta rastreo.', 409);
                }
            }

            [$validos, $rechazados, $repetidos] = $this->validar($puntos, $ahora, $empresaId);
            $filas = [];

            foreach ($validos as $v) {
                $capturado = $v['capturado_en'];
                $detalle = match (true) {
                    $cerrada && ! $v['offline'] => 'jornada_cerrada',
                    $capturado->lessThan($jornada->inicio_en) => 'antes_de_jornada',
                    $jornada->fin_en !== null && $capturado->greaterThan($jornada->fin_en) => 'despues_de_jornada',
                    default => null,
                };

                if ($detalle !== null) {
                    $rechazados[] = ['indice' => $v['indice'], 'uuid' => $v['uuid'], 'codigo' => 'fuera_de_jornada',
                        'motivo' => 'El punto no corresponde a una jornada abierta: la ubicación no se guarda.', 'detalle' => $detalle];

                    continue;
                }

                if (! $this->horario->permitido($jornada->ruta, $capturado)) {
                    $rechazados[] = ['indice' => $v['indice'], 'uuid' => $v['uuid'], 'codigo' => 'fuera_de_horario',
                        'motivo' => 'Fuera del horario de jornada: la ubicación no se guarda.'];

                    continue;
                }

                $filas[] = $v;
            }

            usort($rechazados, fn (array $a, array $b) => $a['indice'] <=> $b['indice']);

            $aceptados = $this->insertar($jornada, $filas, $lote, $dispositivoId, $ahora);
            $duplicados = count($filas) - $aceptados + $repetidos;

            if ($aceptados > 0) {
                $this->actualizarUltimoPunto($jornada, $aceptados);
            }

            $cambio = $this->actualizarUltimaPosicion($jornada, $filas, $ahora);

            $evaluacion = 'sin_cambios';

            if ($aceptados > 0 && $aceptados <= $this->config->entero($empresaId, 'rutas.rastreo.lote_sincrono_max')) {
                $this->evaluador->evaluarPendientes($jornada->id);
                $evaluacion = 'sincrona';
            } elseif ($aceptados > 0) {
                EvaluarPuntosJornada::dispatch($empresaId, $jornada->id);
                $evaluacion = 'en_cola';
            }

            $estado = (string) DB::table('jornadas_campo')->where('id', $jornada->id)->value('estado_geocerca');

            if ($cambio !== null && $aceptados > 0 && ! $cerrada) {
                $difundir = [$jornada, $cambio, $estado];
            }

            return [
                'aceptados' => $aceptados,
                'duplicados' => $duplicados,
                'rechazados' => $rechazados,
                'evaluacion' => $evaluacion,
                'estado_geocerca' => $estado,
                'intervalo_sugerido_s' => $this->intervalos($empresaId),
                'ventana' => $this->horario->resumen($jornada->ruta, $ahora),
            ];
        });

        if ($difundir !== null) {
            $this->difundir(...$difundir);
        }

        return $resultado;
    }

    /**
     * Cadencia sugerida al dispositivo.
     *
     * @return array{foreground: int, background: int, distancia_background_metros: int}
     */
    public function intervalos(int $empresaId): array
    {
        return [
            'foreground' => max(5, $this->config->entero($empresaId, 'rutas.rastreo.intervalo_foreground_s')),
            'background' => max(15, $this->config->entero($empresaId, 'rutas.rastreo.intervalo_background_s')),
            'distancia_background_metros' => max(0, $this->config->entero($empresaId, 'rutas.rastreo.distancia_background_metros')),
        ];
    }

    /**
     * Frescura de una posición: reciente (≤ verde), antigua (≤ amarillo) o sin_posicion_reciente.
     */
    public function frescura(int $empresaId, ?CarbonImmutable $capturado, ?CarbonImmutable $ahora = null): string
    {
        if ($capturado === null) {
            return 'sin_posicion_reciente';
        }

        $edad = ($ahora ?? CarbonImmutable::now())->getTimestamp() - $capturado->getTimestamp();

        return match (true) {
            $edad <= $this->config->entero($empresaId, 'rutas.rastreo.segundos_frescura_reciente') => 'reciente',
            $edad <= $this->config->entero($empresaId, 'rutas.rastreo.segundos_frescura_antigua') => 'antigua',
            default => 'sin_posicion_reciente',
        };
    }

    public static function huella(float $latitud, float $longitud, CarbonImmutable $capturado): string
    {
        $md5 = md5(sprintf('%.7f|%.7f|%s', $latitud, $longitud, $capturado->utc()->format('Y-m-d\TH:i:s.u')));

        return substr($md5, 0, 8).'-'.substr($md5, 8, 4).'-'.substr($md5, 12, 4).'-'.substr($md5, 16, 4).'-'.substr($md5, 20, 12);
    }

    /**
     * Validación por punto; nunca inventa ni «corrige» coordenadas.
     *
     * @param  list<mixed>  $crudos
     * @return array{0: list<array<string, mixed>>, 1: list<array{indice: int, uuid: string|null, codigo: string, motivo: string}>, 2: int}
     */
    private function validar(array $crudos, CarbonImmutable $ahora, int $empresaId): array
    {
        $futuro = $ahora->addSeconds(max(0, $this->config->entero($empresaId, 'rutas.rastreo.segundos_tolerancia_futuro')));
        $horasAntiguedad = max(1, $this->config->entero($empresaId, 'rutas.rastreo.horas_antiguedad_maxima'));
        $antiguo = $ahora->subHours($horasAntiguedad);
        $validos = [];
        $rechazos = [];
        $vistos = [];
        $repetidos = 0;

        foreach ($crudos as $i => $p) {
            $uuid = is_array($p) && is_string($p['uuid'] ?? null) ? strtolower(trim($p['uuid'])) : null;
            $rechazar = function (string $codigo, string $motivo) use (&$rechazos, $i, $uuid): void {
                $rechazos[] = ['indice' => $i, 'uuid' => $uuid, 'codigo' => $codigo, 'motivo' => $motivo];
            };

            if (! is_array($p)) {
                $rechazar('punto_invalido', 'No es un punto válido.');

                continue;
            }

            if (array_key_exists('uuid', $p) && $p['uuid'] !== null && ($uuid === null || preg_match(self::UUID, $uuid) !== 1)) {
                $rechazar('uuid_invalido', 'El identificador del punto no es un UUID válido.');

                continue;
            }

            $lat = $p['latitud'] ?? null;
            $lng = $p['longitud'] ?? null;

            if (! self::numero($lat) || ! self::numero($lng) || (float) $lat < -90 || (float) $lat > 90 || (float) $lng < -180 || (float) $lng > 180) {
                $rechazar('coordenadas_invalidas', 'La latitud o la longitud faltan o están fuera de rango.');

                continue;
            }

            $precision = $p['precision_metros'] ?? $p['precision_m'] ?? null;

            if ($precision !== null && (! self::numero($precision) || (float) $precision < 0 || (float) $precision > 999999)) {
                $rechazar('precision_invalida', 'La precisión no es válida.');

                continue;
            }

            $estadoApp = $p['estado_app'] ?? 'foreground';

            if (! in_array($estadoApp, self::ESTADOS_APP, true)) {
                $rechazar('estado_app_invalido', 'El estado de la app debe ser «foreground» o «background».');

                continue;
            }

            $capturado = self::fecha($p['capturado_en'] ?? null);

            if ($capturado === null) {
                $rechazar('fecha_invalida', 'La hora de captura falta o no es una fecha ISO-8601.');

                continue;
            }

            if ($capturado->greaterThan($futuro)) {
                $rechazar('fecha_futura', 'La hora de captura está en el futuro: revisa la hora del teléfono.');

                continue;
            }

            if ($capturado->lessThan($antiguo)) {
                $rechazar('fecha_antigua', "El punto tiene más de {$horasAntiguedad} h de antigüedad.");

                continue;
            }

            $huella = $uuid ?? self::huella((float) $lat, (float) $lng, $capturado);
            $llave = $huella.'|'.$capturado->format('Y-m-d\TH:i:s.u');

            if (isset($vistos[$llave])) {
                $repetidos++; // el mismo punto dos veces en un lote cuenta como duplicado

                continue;
            }

            $vistos[$llave] = true;
            $fuente = $p['fuente'] ?? null;
            $origen = $p['origen'] ?? 'gps';
            $validos[] = [
                'indice' => $i,
                'uuid' => $uuid,
                'huella' => $huella,
                'latitud' => (float) $lat,
                'longitud' => (float) $lng,
                'precision_metros' => $precision === null ? null : round((float) $precision, 2),
                'rumbo' => self::opcional($p['rumbo'] ?? null, 0, 360),
                'velocidad' => self::opcional($p['velocidad'] ?? $p['velocidad_mps'] ?? null, 0, 999999),
                'altitud' => self::opcional($p['altitud'] ?? $p['altitud_m'] ?? null, -999999, 999999),
                'bateria' => self::numero($p['bateria'] ?? null) && (int) $p['bateria'] >= 0 && (int) $p['bateria'] <= 100 ? (int) $p['bateria'] : null,
                'origen' => is_string($origen) && in_array($origen, self::ORIGENES, true) ? $origen : 'gps',
                'fuente' => is_string($fuente) && preg_match('/^[a-z_]{1,20}$/', $fuente) === 1 ? $fuente : null,
                'estado_app' => $estadoApp,
                'simulada' => filter_var($p['simulada'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'offline' => filter_var($p['offline'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'capturado_en' => $capturado,
            ];
        }

        return [$validos, $rechazos, $repetidos];
    }

    /**
     * @param  list<array<string, mixed>>  $filas
     */
    private function insertar(JornadaCampo $jornada, array $filas, ?string $lote, ?int $dispositivoId, CarbonImmutable $ahora): int
    {
        $total = 0;

        foreach (array_chunk($filas, 250) as $bloque) {
            $valores = [];
            $parametros = [];

            foreach ($bloque as $p) {
                $valores[] = '(?, ?, ?, ?, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::uuid)';
                array_push($parametros,
                    $jornada->empresa_id, $jornada->id, $jornada->usuario_id, $dispositivoId,
                    $p['longitud'], $p['latitud'],
                    $p['precision_metros'], $p['altitud'], $p['velocidad'], $p['rumbo'],
                    $p['origen'], $p['simulada'],
                    $p['capturado_en']->format('Y-m-d H:i:s.uP'), $ahora->format('Y-m-d H:i:s.uP'),
                    $p['bateria'], $p['estado_app'], $p['fuente'], $p['offline'], $lote, $p['huella'],
                );
            }

            $insertados = DB::select(
                'INSERT INTO puntos_rastreo (empresa_id, jornada_id, usuario_id, dispositivo_id, ubicacion, precision_metros, altitud,
                        velocidad, rumbo, origen, simulada, capturado_en, recibido_en, bateria, estado_app, fuente, offline, lote_sincronizacion, huella)
                 VALUES '.implode(',', $valores).'
                 ON CONFLICT (jornada_id, capturado_en, huella) DO NOTHING
                 RETURNING id',
                $parametros
            );
            $total += count($insertados);
        }

        return $total;
    }

    private function actualizarUltimoPunto(JornadaCampo $jornada, int $aceptados): void
    {
        DB::update(
            'UPDATE jornadas_campo j
                SET puntos_registrados = j.puntos_registrados + ?,
                    ultimo_punto = u.ubicacion, ultimo_punto_en = u.capturado_en, ultimo_punto_precision_metros = u.precision_metros,
                    updated_at = ?
               FROM (SELECT ubicacion, capturado_en, precision_metros FROM puntos_rastreo
                      WHERE empresa_id = ? AND jornada_id = ? ORDER BY capturado_en DESC, id DESC LIMIT 1) u
              WHERE j.id = ?',
            [$aceptados, CarbonImmutable::now(), $jornada->empresa_id, $jornada->id, $jornada->id]
        );
    }

    /**
     * Última posición del gestor: solo la reemplaza un punto más nuevo; siempre registra la comunicación.
     *
     * @param  list<array<string, mixed>>  $filas
     * @return array<string, mixed>|null el punto nuevo si la posición cambió
     */
    private function actualizarUltimaPosicion(JornadaCampo $jornada, array $filas, CarbonImmutable $ahora): ?array
    {
        $nuevo = null;

        foreach ($filas as $f) {
            if ($nuevo === null || $f['capturado_en']->greaterThanOrEqualTo($nuevo['capturado_en'])) {
                $nuevo = $f;
            }
        }

        if ($nuevo === null) {
            DB::table('ultimas_posiciones_rastreo')->where('empresa_id', $jornada->empresa_id)->where('usuario_id', $jornada->usuario_id)
                ->update(['ultima_comunicacion_en' => $ahora, 'updated_at' => $ahora]);

            return null;
        }

        $cambio = DB::select(
            'INSERT INTO ultimas_posiciones_rastreo AS t (empresa_id, usuario_id, jornada_id, ruta_id, sucursal_id, ubicacion, precision_metros,
                    rumbo, velocidad, altitud, bateria, estado_app, fuente, capturado_en, recibido_en, ultima_comunicacion_en, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (empresa_id, usuario_id) DO UPDATE SET
                    jornada_id = EXCLUDED.jornada_id, ruta_id = EXCLUDED.ruta_id, sucursal_id = EXCLUDED.sucursal_id,
                    ubicacion = EXCLUDED.ubicacion, precision_metros = EXCLUDED.precision_metros, rumbo = EXCLUDED.rumbo,
                    velocidad = EXCLUDED.velocidad, altitud = EXCLUDED.altitud, bateria = EXCLUDED.bateria,
                    estado_app = EXCLUDED.estado_app, fuente = EXCLUDED.fuente, capturado_en = EXCLUDED.capturado_en,
                    recibido_en = EXCLUDED.recibido_en, ultima_comunicacion_en = EXCLUDED.ultima_comunicacion_en, updated_at = EXCLUDED.updated_at
              WHERE t.capturado_en < EXCLUDED.capturado_en
             RETURNING id',
            [
                $jornada->empresa_id, $jornada->usuario_id, $jornada->id, $jornada->ruta_id, $jornada->sucursal_id,
                $nuevo['longitud'], $nuevo['latitud'], $nuevo['precision_metros'], $nuevo['rumbo'], $nuevo['velocidad'], $nuevo['altitud'],
                $nuevo['bateria'], $nuevo['estado_app'], $nuevo['fuente'], $nuevo['capturado_en']->format('Y-m-d H:i:s.uP'),
                $ahora, $ahora, $ahora, $ahora,
            ]
        );

        if ($cambio === []) {
            DB::table('ultimas_posiciones_rastreo')->where('empresa_id', $jornada->empresa_id)->where('usuario_id', $jornada->usuario_id)
                ->update(['ultima_comunicacion_en' => $ahora, 'updated_at' => $ahora]);

            return null;
        }

        return $nuevo;
    }

    /**
     * Difusión en vivo (después del commit; a lo más una por gestor cada N s). Un fallo del
     * broadcaster nunca falla la solicitud del teléfono: el mapa se recupera consultando en-vivo.
     *
     * @param  array<string, mixed>  $punto
     */
    private function difundir(JornadaCampo $jornada, array $punto, string $estadoGeocerca): void
    {
        $segundos = max(1, $this->config->entero($jornada->empresa_id, 'rutas.rastreo.segundos_difusion_minima'));

        if (! Cache::add("empresas:{$jornada->empresa_id}:rutas:difusion:{$jornada->usuario_id}", 1, $segundos)) {
            return;
        }

        try {
            $empresaUuid = (string) DB::table('empresas')->where('id', $jornada->empresa_id)->value('uuid');
            $sucursalUuid = (string) DB::table('sucursales')->where('id', $jornada->sucursal_id)->value('uuid');
            $usuario = DB::table('users')->where('id', $jornada->usuario_id)->first(['uuid', 'name']);
            $ruta = DB::table('rutas')->where('id', $jornada->ruta_id)->first(['uuid', 'clave']);

            event(new UbicacionGestorActualizada($empresaUuid, $sucursalUuid, [
                'jornada_uuid' => $jornada->uuid,
                'gestor' => ['uuid' => $usuario->uuid ?? null, 'nombre' => $usuario->name ?? null],
                'ruta' => ['uuid' => $ruta->uuid ?? null, 'clave' => $ruta->clave ?? null],
                'latitud' => $punto['latitud'],
                'longitud' => $punto['longitud'],
                'precision_metros' => $punto['precision_metros'],
                'rumbo' => $punto['rumbo'],
                'velocidad_mps' => $punto['velocidad'],
                'estado_app' => $punto['estado_app'],
                'capturado_en' => $punto['capturado_en']->toIso8601String(),
                'estado_geocerca' => $estadoGeocerca,
                'frescura' => $this->frescura($jornada->empresa_id, $punto['capturado_en']),
            ]));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function opcional(mixed $valor, float $min, float $max): ?float
    {
        return self::numero($valor) && (float) $valor >= $min && (float) $valor <= $max ? round((float) $valor, 2) : null;
    }

    private static function numero(mixed $v): bool
    {
        return (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) && is_finite((float) $v);
    }

    private static function fecha(mixed $v): ?CarbonImmutable
    {
        if (! is_string($v) || $v === '' || strlen($v) > 40) {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?$/', $v) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::parse($v)->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
