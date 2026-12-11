<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Datos\PuntoEvaluado;
use App\Dominios\Rutas\Enums\EstadoAlerta;
use App\Dominios\Rutas\Enums\EstadoGeocercaJornada;
use App\Dominios\Rutas\Enums\EstadoGeocercaPunto;
use App\Dominios\Rutas\Enums\TipoAlerta;
use App\Dominios\Rutas\Modelos\AlertaGeocerca;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Evalúa los puntos pendientes de una jornada contra el área permitida de su ruta (PostGIS) y mueve la
 * máquina de estado de geocerca (EstadoGeocercaJornada) sin tormentas de alertas.
 *
 * Distancia al área permitida (metros, geography):
 *   d = mínimo de { ST_Distance(geocerca.geometria, p)                       (0 si está dentro),
 *                   max(ST_Distance(trayecto_planeado, p) − radio_corredor, 0) }
 * Punto "fuera" solo si d > tolerancia_metros + min(precision_metros, 500).
 * precision_metros > rutas.rastreo.precision_umbral_metros ⇒ "baja_precision": se guarda pero no
 * mueve la máquina de estado (no dispara ni cierra alertas por sí solo).
 *
 * Transiciones: dentro→fuera solo tras N puntos fuera consecutivos (rutas.geocerca.puntos_consecutivos)
 * o M minutos sostenidos con ≥ 2 puntos (rutas.geocerca.minutos_sostenidos) ⇒ UNA alerta por excursión;
 * fuera→dentro con el primer punto dentro ⇒ cierra la alerta. Los puntos tardíos (capturado_en anterior al
 * último evaluado) se marcan pero no mueven la máquina.
 *
 * Inconsistencias (alerta abierta por jornada y tipo, repeticiones = ocurrencias):
 *  - velocidad imposible: (distancia haversine − precisiones) / Δt > rutas.rastreo.velocidad_maxima_mps;
 *  - ubicación simulada: bandera `simulada` reportada por el dispositivo;
 *  - inactividad: hueco entre puntos consecutivos > rutas.rastreo.minutos_inactividad.
 */
final class EvaluadorRastreo
{
    private const RADIO_TIERRA_METROS = 6_371_008.8;

    public function __construct(
        private readonly ConfiguracionRutas $config,
        private readonly ServicioAlertas $alertas,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @return int puntos evaluados
     */
    public function evaluarPendientes(int $jornadaId): int
    {
        return DB::transaction(function () use ($jornadaId): int {
            /** @var JornadaCampo $jornada */
            $jornada = JornadaCampo::query()->with('ruta')->whereKey($jornadaId)->lockForUpdate()->firstOrFail();
            $empresaId = $this->contexto->idRequerido();
            $ruta = $jornada->ruta;

            $filas = DB::select(
                'SELECT p.id, p.capturado_en, ST_Y(p.ubicacion::geometry) AS lat, ST_X(p.ubicacion::geometry) AS lng,
                        p.precision_metros, p.simulada,
                        (SELECT ST_Distance(g.geometria, p.ubicacion) FROM geocercas g
                          WHERE g.id = r.geocerca_id AND g.empresa_id = r.empresa_id AND g.activa) AS d_geocerca,
                        CASE WHEN r.trayecto_planeado IS NULL THEN NULL
                             ELSE GREATEST(ST_Distance(r.trayecto_planeado, p.ubicacion) - r.radio_corredor_metros, 0) END AS d_corredor
                   FROM puntos_rastreo p
                   JOIN rutas r ON r.id = ? AND r.empresa_id = p.empresa_id
                  WHERE p.empresa_id = ? AND p.jornada_id = ? AND p.evaluado_en IS NULL
                  ORDER BY p.capturado_en, p.id',
                [$ruta->id, $empresaId, $jornada->id]
            );

            if ($filas === []) {
                return 0;
            }

            $tolerancia = (float) $ruta->tolerancia_metros;
            $umbral = $this->config->decimal($empresaId, 'rutas.rastreo.precision_umbral_metros');
            $vmax = $this->config->decimal($empresaId, 'rutas.rastreo.velocidad_maxima_mps');
            $inactividad = $this->config->entero($empresaId, 'rutas.rastreo.minutos_inactividad') * 60;
            $nConsecutivos = max(1, $this->config->entero($empresaId, 'rutas.geocerca.puntos_consecutivos'));
            $mSegundos = max(0, $this->config->entero($empresaId, 'rutas.geocerca.minutos_sostenidos')) * 60;

            $previo = $this->puntoPrevio($empresaId, $jornada->id, (string) $filas[0]->capturado_en);

            /** @var AlertaGeocerca|null $alertaAbierta */
            $alertaAbierta = AlertaGeocerca::query()->where('jornada_id', $jornada->id)
                ->where('tipo', TipoAlerta::FueraDeRuta->value)->where('estado', EstadoAlerta::Abierta->value)->first();

            $actualizaciones = [];

            foreach ($filas as $f) {
                $capturado = CarbonImmutable::parse((string) $f->capturado_en);
                $precision = $f->precision_metros === null ? null : (float) $f->precision_metros;
                $distancias = array_values(array_filter([$f->d_geocerca, $f->d_corredor], fn ($v) => $v !== null));
                $distancia = $distancias === [] ? null : (float) min(array_map('floatval', $distancias));
                $precisionAplicada = min($precision ?? 0.0, 500.0);
                $toleranciaAplicada = $tolerancia + $precisionAplicada;

                $estado = match (true) {
                    $distancia === null => EstadoGeocercaPunto::SinArea,
                    $precision !== null && $precision > $umbral => EstadoGeocercaPunto::BajaPrecision,
                    $distancia > $toleranciaAplicada => EstadoGeocercaPunto::Fuera,
                    default => EstadoGeocercaPunto::Dentro,
                };

                // Velocidad entre puntos consecutivos, descontando la incertidumbre de ambos.
                $salto = false;
                $velocidad = null;
                $hueco = null;
                $desdePrevio = null;

                if ($previo !== null) {
                    $desdePrevio = $previo['en']->toIso8601String();
                    $dt = $previo['en']->diffInSeconds($capturado, false);

                    if ($dt > 0) {
                        $d = self::haversine($previo['lat'], $previo['lng'], (float) $f->lat, (float) $f->lng);
                        $efectiva = max(0.0, $d - ($previo['precision'] ?? 0.0) - ($precision ?? 0.0));
                        $velocidad = $efectiva / $dt;
                        $salto = $velocidad > $vmax;
                        $hueco = $dt;
                    }
                }

                $punto = new PuntoEvaluado((int) $f->id, $capturado, (float) $f->lat, (float) $f->lng, $precision,
                    (bool) $f->simulada, $estado, $distancia, $toleranciaAplicada, $salto, $velocidad);

                if ($salto) {
                    $this->alertas->inconsistencia($jornada, TipoAlerta::VelocidadImposible, $punto, [
                        'velocidad_calculada_mps' => round((float) $velocidad, 2),
                        'velocidad_maxima_mps' => $vmax,
                        'desde' => $desdePrevio,
                        'hasta' => $capturado->toIso8601String(),
                    ]);
                }

                if ($punto->simulada) {
                    $this->alertas->inconsistencia($jornada, TipoAlerta::UbicacionSimulada, $punto);
                }

                if ($hueco !== null && $inactividad > 0 && $hueco > $inactividad) {
                    $this->alertas->inconsistencia($jornada, TipoAlerta::Inactividad, $punto, [
                        'desde' => $desdePrevio,
                        'hasta' => $capturado->toIso8601String(),
                        'minutos' => intdiv((int) $hueco, 60),
                    ]);
                }

                $alertaAbierta = $this->moverEstado($jornada, $punto, $alertaAbierta, $nConsecutivos, $mSegundos);

                $actualizaciones[] = [$punto->id, (string) $f->capturado_en, $estado->value, $distancia, $salto];
                $previo = ['en' => $capturado, 'lat' => (float) $f->lat, 'lng' => (float) $f->lng, 'precision' => $precision];
            }

            $this->guardarEvaluacion($actualizaciones);
            $jornada->save();

            return count($filas);
        });
    }

    private function moverEstado(JornadaCampo $jornada, PuntoEvaluado $punto, ?AlertaGeocerca $alerta, int $n, int $mSegundos): ?AlertaGeocerca
    {
        // Puntos tardíos (sincronización fuera de orden): no mueven la máquina de estado.
        if ($jornada->evaluado_hasta !== null && $punto->capturadoEn->lessThan($jornada->evaluado_hasta)) {
            return $alerta;
        }

        if ($punto->estado === EstadoGeocercaPunto::SinArea) {
            $jornada->estado_geocerca = EstadoGeocercaJornada::SinArea;
            $jornada->evaluado_hasta = $punto->capturadoEn;

            return $alerta;
        }

        if ($punto->estado === EstadoGeocercaPunto::BajaPrecision || $punto->saltoImposible) {
            return $alerta;
        }

        $jornada->evaluado_hasta = $punto->capturadoEn;

        if ($punto->estado === EstadoGeocercaPunto::Dentro) {
            if ($alerta !== null) {
                $this->alertas->cerrar($alerta, $jornada, 'regreso_a_ruta', $punto->capturadoEn, $punto);
                $alerta = null;
            }

            $jornada->estado_geocerca = EstadoGeocercaJornada::Dentro;
            $jornada->puntos_fuera_consecutivos = 0;
            $jornada->fuera_desde = null;

            return $alerta;
        }

        // Fuera.
        if ($jornada->estado_geocerca === EstadoGeocercaJornada::Fuera && $alerta !== null) {
            $this->alertas->continuarFuera($alerta, $punto);

            return $alerta;
        }

        $jornada->puntos_fuera_consecutivos++;
        $jornada->fuera_desde ??= $punto->capturadoEn;
        $sostenido = $mSegundos > 0 && $jornada->puntos_fuera_consecutivos >= 2
            && $jornada->fuera_desde->diffInSeconds($punto->capturadoEn, true) >= $mSegundos;

        if ($jornada->puntos_fuera_consecutivos >= $n || $sostenido) {
            $jornada->estado_geocerca = EstadoGeocercaJornada::Fuera;
            $alerta = $this->alertas->abrirFueraDeRuta($jornada, $punto, $jornada->puntos_fuera_consecutivos, $jornada->fuera_desde);
        }

        return $alerta;
    }

    /**
     * Último punto ya evaluado no anterior al lote (referencia para velocidad e inactividad).
     *
     * @return array{en: CarbonImmutable, lat: float, lng: float, precision: float|null}|null
     */
    private function puntoPrevio(int $empresaId, int $jornadaId, string $antesDe): ?array
    {
        $fila = DB::selectOne(
            'SELECT capturado_en, ST_Y(ubicacion::geometry) AS lat, ST_X(ubicacion::geometry) AS lng, precision_metros
               FROM puntos_rastreo
              WHERE empresa_id = ? AND jornada_id = ? AND evaluado_en IS NOT NULL AND capturado_en <= ?
              ORDER BY capturado_en DESC, id DESC LIMIT 1',
            [$empresaId, $jornadaId, $antesDe]
        );

        if ($fila === null) {
            return null;
        }

        return [
            'en' => CarbonImmutable::parse((string) $fila->capturado_en),
            'lat' => (float) $fila->lat,
            'lng' => (float) $fila->lng,
            'precision' => $fila->precision_metros === null ? null : (float) $fila->precision_metros,
        ];
    }

    /**
     * @param  list<array{0: int, 1: string, 2: string, 3: float|null, 4: bool}>  $filas
     */
    private function guardarEvaluacion(array $filas): void
    {
        $ahora = CarbonImmutable::now();

        foreach (array_chunk($filas, 500) as $lote) {
            $valores = implode(',', array_fill(0, count($lote), '(?::bigint, ?::timestamptz, ?::varchar, ?::numeric, ?::boolean)'));
            $parametros = [];

            foreach ($lote as [$id, $capturado, $estado, $distancia, $salto]) {
                array_push($parametros, $id, $capturado, $estado, $distancia === null ? null : round($distancia, 2), $salto);
            }

            DB::update(
                "UPDATE puntos_rastreo p SET estado_geocerca = v.estado, distancia_area_metros = v.distancia,
                        salto_imposible = v.salto, evaluado_en = ?
                   FROM (VALUES {$valores}) AS v(id, capturado_en, estado, distancia, salto)
                  WHERE p.id = v.id AND p.capturado_en = v.capturado_en",
                [$ahora, ...$parametros]
            );
        }
    }

    /**
     * Distancia de círculo máximo (esfera de radio medio 6 371 008.8 m); error < 0.5 % frente al
     * elipsoide, suficiente para detectar velocidades imposibles.
     */
    public static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p1 = deg2rad($lat1);
        $p2 = deg2rad($lat2);
        $dp = $p2 - $p1;
        $dl = deg2rad($lng2 - $lng1);
        $a = sin($dp / 2) ** 2 + cos($p1) * cos($p2) * sin($dl / 2) ** 2;

        return 2 * self::RADIO_TIERRA_METROS * asin(min(1.0, sqrt($a)));
    }
}
