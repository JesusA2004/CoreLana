<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Datos\PuntoEvaluado;
use App\Dominios\Rutas\Enums\EstadoAlerta;
use App\Dominios\Rutas\Enums\TipoAlerta;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Modelos\AlertaGeocerca;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Alertas de rastreo y sus eventos Outbox (consumidos por Comunicaciones para push/in-app/correo).
 *
 * Eventos (carga versionada, ver docs/rutas.md "Eventos"):
 *  - rutas.alerta_fuera_de_ruta     al confirmar la salida sostenida del área permitida.
 *  - rutas.alerta_cerrada           al volver al área (o cerrar la jornada) / al descartarla.
 *  - rutas.inconsistencia_detectada velocidad imposible, ubicación simulada, inactividad (1.ª ocurrencia).
 *
 * Debe llamarse dentro de la transacción que evalúa los puntos (Outbox lo exige).
 */
final class ServicioAlertas
{
    public const EVENTO_FUERA_DE_RUTA = 'rutas.alerta_fuera_de_ruta';

    public const EVENTO_CERRADA = 'rutas.alerta_cerrada';

    public const EVENTO_INCONSISTENCIA = 'rutas.inconsistencia_detectada';

    public const VERSION_EVENTO = 1;

    public function __construct(
        private readonly Outbox $outbox,
        private readonly Auditoria $auditoria,
        private readonly DestinatariosAlertas $destinatarios,
    ) {}

    /**
     * Abre la alerta fuera_de_ruta con el punto que confirmó la salida.
     */
    public function abrirFueraDeRuta(JornadaCampo $jornada, PuntoEvaluado $punto, int $puntosFuera, CarbonImmutable $fueraDesde): AlertaGeocerca
    {
        $destinatarios = $this->destinatarios->para($jornada);

        $alerta = $this->crear($jornada, TipoAlerta::FueraDeRuta, $punto, $destinatarios, [
            'puntos_fuera' => $puntosFuera,
            'distancia_metros' => $punto->distanciaAreaMetros,
            'distancia_maxima_metros' => $punto->distanciaAreaMetros,
            'tolerancia_aplicada_metros' => $punto->toleranciaAplicadaMetros,
            'detalles' => ['fuera_desde' => $fueraDesde->toIso8601String()],
        ]);

        $this->outbox->registrar(self::EVENTO_FUERA_DE_RUTA, 'alerta_geocerca', $alerta->id, $this->carga($alerta, $jornada, $punto, [
            'fuera_desde' => $fueraDesde->toIso8601String(),
            'puntos_fuera' => $puntosFuera,
        ]));

        return $alerta;
    }

    /**
     * El gestor sigue fuera: actualiza contadores sin generar eventos nuevos.
     */
    public function continuarFuera(AlertaGeocerca $alerta, PuntoEvaluado $punto): void
    {
        $alerta->puntos_fuera++;
        $alerta->ultimo_evento_en = $punto->capturadoEn;
        $maxima = max((float) ($alerta->distancia_maxima_metros ?? 0), (float) ($punto->distanciaAreaMetros ?? 0));
        $alerta->distancia_maxima_metros = number_format($maxima, 2, '.', '');
        $alerta->save();
    }

    /**
     * Cierra una alerta abierta (regreso_a_ruta | jornada_cerrada) y emite rutas.alerta_cerrada.
     */
    public function cerrar(AlertaGeocerca $alerta, JornadaCampo $jornada, string $motivo, CarbonImmutable $en, ?PuntoEvaluado $punto = null): void
    {
        $alerta->estado = EstadoAlerta::Cerrada;
        $alerta->cerrada_en = $en;
        $alerta->motivo_cierre = $motivo;
        $alerta->ultimo_evento_en = $en;
        $alerta->save();

        if ($punto !== null) {
            DB::update('UPDATE alertas_geocerca SET ubicacion_cierre = ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography WHERE id = ?',
                [$punto->longitud, $punto->latitud, $alerta->id]);
        }

        $this->outbox->registrar(self::EVENTO_CERRADA, 'alerta_geocerca', $alerta->id, $this->carga($alerta, $jornada, $punto, [
            'motivo_cierre' => $motivo,
            'cerrada_en' => $en->toIso8601String(),
            'duracion_segundos' => (int) $alerta->abierta_en->diffInSeconds($en, true),
        ]));
    }

    /**
     * Inconsistencia: una alerta abierta por jornada y tipo; las repeticiones suman ocurrencias.
     *
     * @param  array<string, mixed>  $detalles
     */
    public function inconsistencia(JornadaCampo $jornada, TipoAlerta $tipo, PuntoEvaluado $punto, array $detalles = []): AlertaGeocerca
    {
        /** @var AlertaGeocerca|null $abierta */
        $abierta = AlertaGeocerca::query()->where('jornada_id', $jornada->id)->where('tipo', $tipo->value)
            ->where('estado', EstadoAlerta::Abierta->value)->lockForUpdate()->first();

        if ($abierta !== null) {
            $abierta->ocurrencias++;
            $abierta->ultimo_evento_en = $punto->capturadoEn;
            $abierta->detalles = array_merge($abierta->detalles ?? [], ['ultima' => $detalles]);
            $abierta->save();

            return $abierta;
        }

        $destinatarios = $this->destinatarios->para($jornada);
        $alerta = $this->crear($jornada, $tipo, $punto, $destinatarios, ['detalles' => ['primera' => $detalles]]);

        $this->outbox->registrar(self::EVENTO_INCONSISTENCIA, 'alerta_geocerca', $alerta->id, $this->carga($alerta, $jornada, $punto, [
            'detalles' => $detalles,
        ]));

        return $alerta;
    }

    /**
     * Atención por un supervisor (no cambia el estado de la excursión) o descarte (cierra la alerta).
     */
    public function atender(AlertaGeocerca $alerta, User $actor, string $accion, ?string $nota): AlertaGeocerca
    {
        return DB::transaction(function () use ($alerta, $actor, $accion, $nota): AlertaGeocerca {
            /** @var AlertaGeocerca $alerta */
            $alerta = AlertaGeocerca::query()->whereKey($alerta->id)->lockForUpdate()->firstOrFail();

            if ($alerta->usuario_id === $actor->id) {
                throw new ErrorRutas('segregacion_funciones', 'Nadie puede atender una alerta propia.', 403);
            }

            $alerta->atendida_por = $actor->id;
            $alerta->atendida_en = CarbonImmutable::now();
            $alerta->nota_atencion = $nota;

            if ($accion === 'descartar') {
                if ($alerta->estado !== EstadoAlerta::Abierta) {
                    throw new ErrorRutas('alerta_no_abierta', 'Solo se puede descartar una alerta abierta.', 409);
                }

                if ($alerta->tipo === TipoAlerta::FueraDeRuta) {
                    throw new ErrorRutas('alerta_no_descartable', 'La alerta fuera de ruta se cierra sola al volver a la ruta o al cerrar la jornada.', 409);
                }

                $alerta->estado = EstadoAlerta::Descartada;
                $alerta->cerrada_en = CarbonImmutable::now();
                $alerta->motivo_cierre = 'descartada';
            }

            $alerta->save();
            $this->auditoria->registrar('rutas.alerta.'.($accion === 'descartar' ? 'descartada' : 'atendida'), $alerta, null, null, ['nota' => $nota]);

            return $alerta;
        });
    }

    /**
     * @param  array{gestor: list<string>, supervisores: list<string>}  $destinatarios
     * @param  array<string, mixed>  $extra
     */
    private function crear(JornadaCampo $jornada, TipoAlerta $tipo, PuntoEvaluado $punto, array $destinatarios, array $extra): AlertaGeocerca
    {
        $alerta = AlertaGeocerca::query()->create(array_merge([
            'jornada_id' => $jornada->id,
            'ruta_id' => $jornada->ruta_id,
            'sucursal_id' => $jornada->sucursal_id,
            'nodo_id' => $jornada->nodo_id,
            'usuario_id' => $jornada->usuario_id,
            'tipo' => $tipo,
            'estado' => EstadoAlerta::Abierta,
            'abierta_en' => $punto->capturadoEn,
            'ultimo_evento_en' => $punto->capturadoEn,
            'precision_metros' => $punto->precisionMetros,
            'destinatarios' => $destinatarios,
        ], $extra));

        DB::update('UPDATE alertas_geocerca SET ubicacion = ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography WHERE id = ?',
            [$punto->longitud, $punto->latitud, $alerta->id]);

        $this->auditoria->registrar('rutas.alerta.abierta', $alerta, null, ['tipo' => $tipo->value, 'jornada_id' => $jornada->id]);

        return $alerta;
    }

    /**
     * Carga del evento: solo uuids y datos mínimos (sin PII del cliente).
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function carga(AlertaGeocerca $alerta, JornadaCampo $jornada, ?PuntoEvaluado $punto, array $extra): array
    {
        $ruta = DB::table('rutas as r')->join('sucursales as s', 's.id', '=', 'r.sucursal_id')
            ->where('r.id', $jornada->ruta_id)->first(['r.uuid', 'r.clave', 'r.nombre', 's.uuid as sucursal_uuid']);
        $empresaUuid = DB::table('empresas')->where('id', $jornada->empresa_id)->value('uuid');

        return array_merge([
            'version' => self::VERSION_EVENTO,
            'empresa_uuid' => (string) $empresaUuid,
            'alerta_uuid' => $alerta->uuid,
            'tipo' => $alerta->tipo->value,
            'estado' => $alerta->estado->value,
            'jornada_uuid' => $jornada->uuid,
            'ruta' => ['uuid' => (string) ($ruta->uuid ?? ''), 'clave' => (string) ($ruta->clave ?? ''), 'nombre' => (string) ($ruta->nombre ?? '')],
            'sucursal_uuid' => (string) ($ruta->sucursal_uuid ?? ''),
            'gestor_uuid' => $alerta->destinatarios['gestor'][0] ?? null,
            'destinatarios' => $alerta->destinatarios,
            'mensajes' => self::mensajes($alerta->tipo, $alerta->estado),
            'ubicacion' => $punto === null ? null : [
                'latitud' => $punto->latitud,
                'longitud' => $punto->longitud,
                'precision_metros' => $punto->precisionMetros,
            ],
            'distancia_fuera_metros' => $punto?->distanciaAreaMetros === null ? null : number_format($punto->distanciaAreaMetros, 2, '.', ''),
            'tolerancia_aplicada_metros' => $punto === null ? null : number_format($punto->toleranciaAplicadaMetros, 2, '.', ''),
            'ocurrido_en' => ($punto === null ? CarbonImmutable::now() : $punto->capturadoEn)->toIso8601String(),
        ], $extra);
    }

    /**
     * @return array{gestor: string, supervisores: string}
     */
    public static function mensajes(TipoAlerta $tipo, EstadoAlerta $estado): array
    {
        if ($estado !== EstadoAlerta::Abierta) {
            return [
                'gestor' => 'Volviste a tu ruta permitida.',
                'supervisores' => 'La alerta de rastreo del gestor se cerró.',
            ];
        }

        return match ($tipo) {
            TipoAlerta::FueraDeRuta => [
                'gestor' => 'Estás fuera de tu ruta permitida.',
                'supervisores' => 'Un gestor salió de su ruta permitida.',
            ],
            TipoAlerta::VelocidadImposible => [
                'gestor' => 'Se detectó un salto de ubicación inconsistente.',
                'supervisores' => 'Ubicación inconsistente (velocidad imposible) en la jornada de un gestor.',
            ],
            TipoAlerta::UbicacionSimulada => [
                'gestor' => 'Tu dispositivo reporta ubicación simulada; desactívala.',
                'supervisores' => 'El dispositivo de un gestor reporta ubicación simulada.',
            ],
            TipoAlerta::Inactividad => [
                'gestor' => 'No se recibió tu ubicación por un periodo prolongado.',
                'supervisores' => 'Inactividad prolongada durante la jornada de un gestor.',
            ],
        };
    }
}
