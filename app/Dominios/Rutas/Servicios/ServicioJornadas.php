<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Enums\EstadoAlerta;
use App\Dominios\Rutas\Enums\EstadoGeocercaJornada;
use App\Dominios\Rutas\Enums\EstadoJornada;
use App\Dominios\Rutas\Enums\EstadoRuta;
use App\Dominios\Rutas\Enums\EstadoVisita;
use App\Dominios\Rutas\Enums\TipoAlerta;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\AlertaGeocerca;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Modelos\VisitaCampo;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Inicio y cierre de jornadas de campo.
 *
 * Iniciar exige: ruta activa asignada al usuario (titular o suplente), día de operación de la ruta,
 * ventana de jornada vigente (ServicioHorarioRastreo), aviso de privacidad aceptado (versión vigente de
 * ServicioAvisoRastreo; la aceptación queda en aceptaciones_aviso_rastreo) y que el usuario no tenga
 * otra jornada abierta (índice único parcial jornadas_campo_una_abierta).
 *
 * Cerrar evalúa los puntos pendientes, cierra la alerta fuera_de_ruta abierta y calcula:
 *  - distancia_recorrida_metros = ST_Length(ST_MakeLine(puntos ORDER BY capturado_en)::geography),
 *    sin puntos de baja precisión ni saltos imposibles;
 *  - tiempo_activo_segundos = suma de huecos entre puntos consecutivos ≤ umbral de inactividad;
 *  - visitas_realizadas = visitas de la jornada en estado realizada.
 */
final class ServicioJornadas
{
    public const EVENTO_INICIADA = 'rutas.jornada_iniciada';

    public const EVENTO_CERRADA = 'rutas.jornada_cerrada';

    public function __construct(
        private readonly ConfiguracionRutas $config,
        private readonly ServicioHorarioRastreo $horario,
        private readonly EvaluadorRastreo $evaluador,
        private readonly ServicioAlertas $alertas,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ResolutorCoberturaRuta $coberturas,
        private readonly ServicioAvisoRastreo $avisos,
    ) {}

    /**
     * @param  array{latitud?: float|null, longitud?: float|null, precision_metros?: float|null, aviso_privacidad_version: string}  $datos
     */
    public function iniciar(User $usuario, Ruta $ruta, array $datos, ?int $dispositivoId): JornadaCampo
    {
        $ahora = CarbonImmutable::now();

        if ($ruta->estado !== EstadoRuta::Activa) {
            throw new ErrorRutas('ruta_inactiva', 'La ruta no está activa.');
        }

        // Volante con cobertura vigente, o gestor fijo no suspendido por una ausencia cubierta.
        $cobertura = $this->coberturas->coberturaDeVolante($ruta, $usuario->id, $ahora);

        if ($cobertura === null && ! $ruta->esGestor($usuario->id)) {
            throw new ErrorRutas('no_asignado_a_ruta', 'El usuario no es gestor de la ruta ni tiene una cobertura vigente.', 403);
        }

        if ($cobertura === null && $this->coberturas->gestorSuspendido($ruta, $usuario->id, $ahora)) {
            throw new ErrorRutas('gestor_suspendido', 'La ruta está cubierta por un gestor volante durante su ausencia.', 403);
        }

        $aviso = $this->avisos->vigente($ruta->empresa_id, $ahora);

        if ($aviso['exigible'] && $datos['aviso_privacidad_version'] !== $aviso['version']) {
            throw new ErrorRutas('aviso_desactualizado', 'Debe aceptar la versión vigente del aviso de privacidad.', 422, ['version_vigente' => $aviso['version']]);
        }

        $zona = (string) (DB::table('sucursales')->where('id', $ruta->sucursal_id)->value('zona_horaria')
            ?? DB::table('empresas')->where('id', $ruta->empresa_id)->value('zona_horaria'));
        $diaLocal = $ahora->setTimezone($zona)->dayOfWeekIso;

        if (! in_array($diaLocal, array_map('intval', $ruta->dias_operacion), true)) {
            throw new ErrorRutas('dia_no_operativo', 'Hoy no es día de operación de la ruta.');
        }

        if (! $this->horario->permitido($ruta, $ahora)) {
            throw new ErrorRutas('fuera_de_horario', 'Fuera del horario de operación: no se permite iniciar jornada ni rastrear.');
        }

        try {
            return DB::transaction(function () use ($usuario, $ruta, $datos, $dispositivoId, $ahora, $cobertura): JornadaCampo {
                if (JornadaCampo::query()->withoutGlobalScopes()->where('usuario_id', $usuario->id)->where('estado', EstadoJornada::Abierta->value)->exists()) {
                    throw new ErrorRutas('jornada_abierta_existente', 'El usuario ya tiene una jornada abierta.', 409);
                }

                $jornada = JornadaCampo::query()->create([
                    'usuario_id' => $usuario->id,
                    'ruta_id' => $ruta->id,
                    'sucursal_id' => $ruta->sucursal_id,
                    'nodo_id' => $ruta->nodo_id,
                    'dispositivo_id' => $dispositivoId,
                    'cobertura_id' => $cobertura?->id,
                    'estado' => EstadoJornada::Abierta,
                    'inicio_en' => $ahora,
                    'precision_inicio_metros' => $datos['precision_metros'] ?? null,
                    'aviso_privacidad_version' => $datos['aviso_privacidad_version'],
                    'aviso_aceptado_en' => $ahora,
                    'estado_geocerca' => EstadoGeocercaJornada::Desconocido,
                ]);

                if (isset($datos['latitud'], $datos['longitud'])) {
                    DB::update('UPDATE jornadas_campo SET ubicacion_inicio = ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography WHERE id = ?',
                        [(float) $datos['longitud'], (float) $datos['latitud'], $jornada->id]);
                }

                // Evidencia de consentimiento por usuario y versión (una vez; inmutable).
                $this->avisos->aceptar($usuario, $ruta->empresa_id, $datos['aviso_privacidad_version'], 'jornada', $dispositivoId);

                $this->auditoria->registrar('rutas.jornada.iniciada', $jornada, null, [
                    'ruta_id' => $ruta->id, 'aviso_privacidad_version' => $datos['aviso_privacidad_version'], 'dispositivo_id' => $dispositivoId,
                ]);
                $this->outbox->registrar(self::EVENTO_INICIADA, 'jornada_campo', $jornada->id, [
                    'version' => 1,
                    'jornada_uuid' => $jornada->uuid,
                    'gestor_uuid' => $usuario->uuid,
                    'ruta_uuid' => $ruta->uuid,
                    'cobertura_uuid' => $cobertura?->uuid,
                    'inicio_en' => $ahora->toIso8601String(),
                ]);

                return $jornada;
            });
        } catch (QueryException $e) {
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), 'jornadas_campo_una_abierta')) {
                throw new ErrorRutas('jornada_abierta_existente', 'El usuario ya tiene una jornada abierta.', 409);
            }

            throw $e;
        }
    }

    /**
     * @param  array{latitud?: float|null, longitud?: float|null, precision_metros?: float|null, motivo?: string|null}  $datos
     */
    public function cerrar(JornadaCampo $jornada, User $actor, array $datos = []): JornadaCampo
    {
        $this->evaluador->evaluarPendientes($jornada->id);

        return DB::transaction(function () use ($jornada, $actor, $datos): JornadaCampo {
            /** @var JornadaCampo $jornada */
            $jornada = JornadaCampo::query()->whereKey($jornada->id)->lockForUpdate()->firstOrFail();

            if (! $jornada->estado->puedeTransitarA(EstadoJornada::Cerrada)) {
                throw new ErrorRutas('jornada_no_abierta', 'La jornada ya está cerrada.', 409);
            }

            $fin = CarbonImmutable::now();

            /** @var AlertaGeocerca|null $alerta */
            $alerta = AlertaGeocerca::query()->where('jornada_id', $jornada->id)->where('tipo', TipoAlerta::FueraDeRuta->value)
                ->where('estado', EstadoAlerta::Abierta->value)->lockForUpdate()->first();

            if ($alerta !== null) {
                $this->alertas->cerrar($alerta, $jornada, 'jornada_cerrada', $fin);
            }

            $resumen = $this->resumen($jornada);

            $jornada->fill([
                'estado' => EstadoJornada::Cerrada,
                'fin_en' => $fin,
                'precision_fin_metros' => $datos['precision_metros'] ?? null,
                'cerrada_por' => $actor->id,
                'motivo_cierre' => $datos['motivo'] ?? null,
                'distancia_recorrida_metros' => number_format($resumen['distancia'], 2, '.', ''),
                'tiempo_activo_segundos' => $resumen['tiempo_activo'],
                'visitas_realizadas' => $resumen['visitas'],
            ])->save();

            if (isset($datos['latitud'], $datos['longitud'])) {
                DB::update('UPDATE jornadas_campo SET ubicacion_fin = ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography WHERE id = ?',
                    [(float) $datos['longitud'], (float) $datos['latitud'], $jornada->id]);
            }

            $this->auditoria->registrar('rutas.jornada.cerrada', $jornada, null, [
                'distancia_recorrida_metros' => $jornada->distancia_recorrida_metros,
                'tiempo_activo_segundos' => $jornada->tiempo_activo_segundos,
                'visitas_realizadas' => $jornada->visitas_realizadas,
                'cerrada_por_tercero' => $actor->id !== $jornada->usuario_id,
            ]);
            $this->outbox->registrar(self::EVENTO_CERRADA, 'jornada_campo', $jornada->id, [
                'version' => 1,
                'jornada_uuid' => $jornada->uuid,
                'gestor_uuid' => (string) DB::table('users')->where('id', $jornada->usuario_id)->value('uuid'),
                'cerrada_por_uuid' => $actor->uuid,
                'fin_en' => $fin->toIso8601String(),
                'distancia_recorrida_metros' => $jornada->distancia_recorrida_metros,
                'tiempo_activo_segundos' => $jornada->tiempo_activo_segundos,
                'visitas_realizadas' => $jornada->visitas_realizadas,
            ]);

            return $jornada;
        });
    }

    /**
     * @return array{distancia: float, tiempo_activo: int, visitas: int}
     */
    public function resumen(JornadaCampo $jornada): array
    {
        $umbral = $this->config->decimal($jornada->empresa_id, 'rutas.rastreo.precision_umbral_metros');
        $inactividad = $this->config->entero($jornada->empresa_id, 'rutas.rastreo.minutos_inactividad') * 60;

        $distancia = DB::selectOne(
            'SELECT COALESCE(ST_Length(ST_MakeLine(ubicacion::geometry ORDER BY capturado_en)::geography), 0) AS metros
               FROM puntos_rastreo
              WHERE empresa_id = ? AND jornada_id = ? AND NOT salto_imposible
                AND (precision_metros IS NULL OR precision_metros <= ?)',
            [$jornada->empresa_id, $jornada->id, $umbral]
        );

        $tiempo = DB::selectOne(
            'SELECT COALESCE(SUM(hueco), 0) AS segundos FROM (
                SELECT EXTRACT(EPOCH FROM capturado_en - LAG(capturado_en) OVER (ORDER BY capturado_en)) AS hueco
                  FROM puntos_rastreo WHERE empresa_id = ? AND jornada_id = ?
             ) t WHERE hueco IS NOT NULL AND hueco <= ?',
            [$jornada->empresa_id, $jornada->id, $inactividad]
        );

        $visitas = VisitaCampo::query()->where('jornada_id', $jornada->id)->where('estado', EstadoVisita::Realizada->value)->count();

        return [
            'distancia' => (float) ($distancia->metros ?? 0),
            'tiempo_activo' => (int) round((float) ($tiempo->segundos ?? 0)),
            'visitas' => $visitas,
        ];
    }
}
