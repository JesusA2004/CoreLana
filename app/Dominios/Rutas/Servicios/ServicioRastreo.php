<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Enums\EstadoJornada;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Trabajos\EvaluarPuntosJornada;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ingesta por lotes de puntos de rastreo (online u offline sincronizados después).
 *
 * Reglas de privacidad (sin rastreo fuera de jornada):
 *  - la jornada debe estar ABIERTA; si ya se cerró solo se aceptan puntos marcados offline capturados
 *    dentro de la jornada y enviados dentro de rutas.rastreo.horas_gracia_sincronizacion;
 *  - cada punto debe estar entre inicio_en y fin_en de la jornada, no en el futuro (> 5 min) y dentro
 *    del horario de operación de la ruta. Los demás se rechazan con motivo (no se guardan).
 *
 * Deduplicación: huella = md5(lat 7 dec | lng 7 dec | capturado_en µs) y UNIQUE (jornada_id,
 * capturado_en, huella) con ON CONFLICT DO NOTHING: reenviar el mismo punto no lo duplica aunque cambie
 * la Idempotency-Key. Lotes ≤ rutas.rastreo.lote_sincrono_max se evalúan en línea; los mayores en
 * la cola `geolocalizacion` (EvaluarPuntosJornada).
 */
final class ServicioRastreo
{
    private const SEGUNDOS_RELOJ_ADELANTADO = 300;

    public function __construct(
        private readonly ConfiguracionRutas $config,
        private readonly ServicioHorarioRastreo $horario,
        private readonly EvaluadorRastreo $evaluador,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $puntos  validados por la solicitud HTTP
     * @return array{aceptados: int, duplicados: int, rechazados: list<array{indice: int, motivo: string}>, evaluacion: string, estado_geocerca: string}
     */
    public function ingestar(JornadaCampo $jornada, array $puntos, ?string $lote, ?int $dispositivoId): array
    {
        $empresaId = $this->contexto->idRequerido();
        $maximo = $this->config->entero($empresaId, 'rutas.rastreo.max_puntos_por_lote');

        if (count($puntos) > $maximo) {
            throw new ErrorRutas('lote_excedido', "Máximo {$maximo} puntos por solicitud.");
        }

        return DB::transaction(function () use ($jornada, $puntos, $lote, $dispositivoId, $empresaId): array {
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

            $rechazados = [];
            $filas = [];

            foreach ($puntos as $i => $p) {
                try {
                    $capturado = CarbonImmutable::parse((string) $p['capturado_en'])->utc();
                } catch (Throwable) {
                    $rechazados[] = ['indice' => $i, 'motivo' => 'fecha_invalida'];

                    continue;
                }

                $offline = (bool) ($p['offline'] ?? false);
                $motivo = match (true) {
                    $cerrada && ! $offline => 'jornada_cerrada',
                    $capturado->lessThan($jornada->inicio_en) => 'antes_de_jornada',
                    $jornada->fin_en !== null && $capturado->greaterThan($jornada->fin_en) => 'despues_de_jornada',
                    $capturado->greaterThan($ahora->addSeconds(self::SEGUNDOS_RELOJ_ADELANTADO)) => 'fecha_futura',
                    ! $this->horario->permitido($jornada->ruta, $capturado) => 'fuera_de_horario',
                    default => null,
                };

                if ($motivo !== null) {
                    $rechazados[] = ['indice' => $i, 'motivo' => $motivo];

                    continue;
                }

                $filas[] = [$capturado, $p, $offline];
            }

            $aceptados = $this->insertar($jornada, $filas, $lote, $dispositivoId, $ahora);
            $duplicados = count($filas) - $aceptados;

            if ($aceptados > 0) {
                $this->actualizarUltimoPunto($jornada, $aceptados);
            }

            $evaluacion = 'sin_cambios';

            if ($aceptados > 0 && $aceptados <= $this->config->entero($empresaId, 'rutas.rastreo.lote_sincrono_max')) {
                $this->evaluador->evaluarPendientes($jornada->id);
                $evaluacion = 'sincrona';
            } elseif ($aceptados > 0) {
                EvaluarPuntosJornada::dispatch($empresaId, $jornada->id);
                $evaluacion = 'en_cola';
            }

            $estado = (string) DB::table('jornadas_campo')->where('id', $jornada->id)->value('estado_geocerca');

            return [
                'aceptados' => $aceptados,
                'duplicados' => $duplicados,
                'rechazados' => $rechazados,
                'evaluacion' => $evaluacion,
                'estado_geocerca' => $estado,
            ];
        });
    }

    public static function huella(float $latitud, float $longitud, CarbonImmutable $capturado): string
    {
        $md5 = md5(sprintf('%.7f|%.7f|%s', $latitud, $longitud, $capturado->utc()->format('Y-m-d\TH:i:s.u')));

        return substr($md5, 0, 8).'-'.substr($md5, 8, 4).'-'.substr($md5, 12, 4).'-'.substr($md5, 16, 4).'-'.substr($md5, 20, 12);
    }

    /**
     * @param  list<array{0: CarbonImmutable, 1: array<string, mixed>, 2: bool}>  $filas
     */
    private function insertar(JornadaCampo $jornada, array $filas, ?string $lote, ?int $dispositivoId, CarbonImmutable $ahora): int
    {
        $total = 0;

        foreach (array_chunk($filas, 250) as $bloque) {
            $valores = [];
            $parametros = [];

            foreach ($bloque as [$capturado, $p, $offline]) {
                $lat = (float) $p['latitud'];
                $lng = (float) $p['longitud'];
                $valores[] = '(?, ?, ?, ?, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::uuid)';
                array_push($parametros,
                    $jornada->empresa_id, $jornada->id, $jornada->usuario_id, $dispositivoId,
                    $lng, $lat,
                    $p['precision_metros'] ?? null, $p['altitud'] ?? null, $p['velocidad'] ?? null, $p['rumbo'] ?? null,
                    (string) ($p['origen'] ?? 'gps'), (bool) ($p['simulada'] ?? false),
                    $capturado->format('Y-m-d H:i:s.uP'), $ahora->format('Y-m-d H:i:s.uP'),
                    isset($p['bateria']) ? (int) $p['bateria'] : null, $offline, $lote,
                );
                $parametros[] = self::huella($lat, $lng, $capturado);
            }

            $insertados = DB::select(
                'INSERT INTO puntos_rastreo (empresa_id, jornada_id, usuario_id, dispositivo_id, ubicacion, precision_metros, altitud,
                        velocidad, rumbo, origen, simulada, capturado_en, recibido_en, bateria, offline, lote_sincronizacion, huella)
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
}
