<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Servicios;

use App\Dominios\Seguridad\Enums\DecisionAprobacion;
use App\Dominios\Seguridad\Enums\EstadoSolicitudAutorizacion;
use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Modelos\AprobacionAutorizacion;
use App\Dominios\Seguridad\Modelos\SolicitudAutorizacion;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Autorización dual / maker-checker genérica.
 *
 * Flujo:
 *  1. solicitar(): el solicitante (con el permiso de la operación en el ámbito, SIN exigir el monto)
 *     registra la operación y su carga canónica (hash SHA-256).
 *  2. aprobar()/rechazar(): cada aprobador debe ser DISTINTO del solicitante (segregación), tener el
 *     permiso en el ámbito y un límite que cubra el monto. Una sola aprobación por aprobador.
 *     Al alcanzar `aprobaciones_requeridas` queda aprobada; un rechazo la cierra.
 *  3. consumir(): el dominio ejecuta la operación presentando la MISMA carga; se marca ejecutada
 *     (una sola vez). Las solicitudes vencidas pasan a expirada.
 */
final class ServicioAutorizacionDual
{
    public const MINUTOS_VIGENCIA_DEFECTO = 1440;

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly AutorizadorCoreLana $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $carga  parámetros de la operación (escalares/arrays; montos como cadena)
     */
    public function solicitar(
        User $solicitante,
        string $permiso,
        array $carga,
        ?AmbitoOperacion $ambito = null,
        ?BigDecimal $monto = null,
        ?Model $recurso = null,
        int $aprobacionesRequeridas = 1,
        int $minutosVigencia = self::MINUTOS_VIGENCIA_DEFECTO,
        ?string $descripcion = null,
    ): SolicitudAutorizacion {
        $empresaId = $this->contexto->idRequerido();

        if ($aprobacionesRequeridas < 1 || $aprobacionesRequeridas > 5) {
            throw new InvalidArgumentException('Las aprobaciones requeridas deben estar entre 1 y 5.');
        }

        $this->autorizador->verificar($solicitante, $permiso, $ambito);

        return DB::transaction(function () use ($solicitante, $permiso, $carga, $ambito, $monto, $recurso, $aprobacionesRequeridas, $minutosVigencia, $descripcion, $empresaId): SolicitudAutorizacion {
            $solicitud = SolicitudAutorizacion::query()->create([
                'permiso' => $permiso,
                'descripcion' => $descripcion,
                'recurso_tipo' => $recurso?->getMorphClass(),
                'recurso_id' => $recurso?->getKey(),
                'hash_carga' => self::hash($carga),
                'carga' => $carga,
                'monto' => $monto,
                'moneda' => $monto === null ? null : DB::table('empresas')->where('id', $empresaId)->value('moneda_base'),
                'region_id' => $ambito?->regionId,
                'zona_id' => $ambito?->zonaId,
                'sucursal_id' => $ambito?->sucursalId,
                'nodo_operativo_id' => $ambito?->nodoId,
                'caja_id' => $ambito?->cajaId,
                'solicitante_id' => $solicitante->id,
                'aprobaciones_requeridas' => $aprobacionesRequeridas,
                'aprobaciones_obtenidas' => 0,
                'estado' => EstadoSolicitudAutorizacion::Pendiente,
                'expira_en' => now()->addMinutes($minutosVigencia),
            ]);

            $this->auditoria->registrar('seguridad.solicitud_autorizacion.creada', $solicitud, null, [
                'permiso' => $permiso, 'monto' => $monto === null ? null : (string) $monto, 'aprobaciones_requeridas' => $aprobacionesRequeridas,
            ]);
            $this->outbox->registrar('seguridad.solicitud_autorizacion_creada', 'solicitud_autorizacion', $solicitud->id, [
                'solicitud_uuid' => $solicitud->uuid, 'permiso' => $permiso,
            ]);

            return $solicitud;
        });
    }

    public function aprobar(SolicitudAutorizacion $solicitud, User $aprobador, ?string $comentario = null): SolicitudAutorizacion
    {
        return $this->decidir($solicitud, $aprobador, DecisionAprobacion::Aprobada, $comentario);
    }

    public function rechazar(SolicitudAutorizacion $solicitud, User $aprobador, ?string $comentario = null): SolicitudAutorizacion
    {
        return $this->decidir($solicitud, $aprobador, DecisionAprobacion::Rechazada, $comentario);
    }

    public function cancelar(SolicitudAutorizacion $solicitud, User $actor): SolicitudAutorizacion
    {
        return DB::transaction(function () use ($solicitud, $actor): SolicitudAutorizacion {
            $s = $this->bloquear($solicitud);

            if ($s->solicitante_id !== $actor->id) {
                $this->autorizador->verificar($actor, 'seguridad.solicitud_autorizacion.cancelar');
            }

            $this->transicionar($s, EstadoSolicitudAutorizacion::Cancelada, 'Cancelada por '.$actor->uuid);

            return $s;
        });
    }

    /**
     * El dominio que ejecuta la operación aprobada presenta la carga; si coincide con el
     * hash aprobado se marca ejecutada (una sola vez) dentro de SU transacción.
     *
     * @param  array<string, mixed>  $carga
     */
    public function consumir(SolicitudAutorizacion $solicitud, array $carga): SolicitudAutorizacion
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('consumir() debe llamarse dentro de la transacción de la operación autorizada.');
        }

        $s = $this->bloquear($solicitud);

        if ($s->estado === EstadoSolicitudAutorizacion::Aprobada && $s->expira_en->isPast()) {
            $this->transicionar($s, EstadoSolicitudAutorizacion::Expirada, 'Vencida sin ejecutar');

            throw new AutorizacionDenegada('solicitud_expirada', 'La autorización expiró.');
        }

        if ($s->estado !== EstadoSolicitudAutorizacion::Aprobada) {
            throw new AutorizacionDenegada('solicitud_no_aprobada', 'La operación no está autorizada.');
        }

        if (! hash_equals($s->hash_carga, self::hash($carga))) {
            throw new AutorizacionDenegada('carga_alterada', 'La operación no coincide con la autorizada.');
        }

        $s->ejecutada_en = now();
        $this->transicionar($s, EstadoSolicitudAutorizacion::Ejecutada, null);

        return $s;
    }

    /**
     * Marca como expiradas las solicitudes vencidas de la empresa en contexto.
     */
    public function expirarVencidas(): int
    {
        return DB::transaction(function (): int {
            $vencidas = SolicitudAutorizacion::query()
                ->whereIn('estado', [EstadoSolicitudAutorizacion::Pendiente->value, EstadoSolicitudAutorizacion::Aprobada->value])
                ->where('expira_en', '<=', now())
                ->lockForUpdate()
                ->get();

            foreach ($vencidas as $s) {
                $this->transicionar($s, EstadoSolicitudAutorizacion::Expirada, 'Vencida');
            }

            return $vencidas->count();
        });
    }

    /**
     * @param  array<string, mixed>  $carga
     */
    public static function hash(array $carga): string
    {
        return hash('sha256', json_encode(self::canonica($carga), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array<mixed>  $datos
     * @return array<mixed>
     */
    private static function canonica(array $datos): array
    {
        if (! array_is_list($datos)) {
            ksort($datos);
        }

        foreach ($datos as $k => $v) {
            if (is_array($v)) {
                $datos[$k] = self::canonica($v);
            }
        }

        return $datos;
    }

    private function decidir(SolicitudAutorizacion $solicitud, User $aprobador, DecisionAprobacion $decision, ?string $comentario): SolicitudAutorizacion
    {
        // La expiración se confirma en su propia transacción y DESPUÉS se rechaza la decisión.
        $expirada = DB::transaction(function () use ($solicitud): bool {
            $s = $this->bloquear($solicitud);

            if ($s->estado === EstadoSolicitudAutorizacion::Pendiente && $s->expira_en->isPast()) {
                $this->transicionar($s, EstadoSolicitudAutorizacion::Expirada, 'Vencida sin resolver');

                return true;
            }

            return false;
        });

        if ($expirada) {
            throw new AutorizacionDenegada('solicitud_expirada', 'La solicitud de autorización expiró.');
        }

        return DB::transaction(function () use ($solicitud, $aprobador, $decision, $comentario): SolicitudAutorizacion {
            $s = $this->bloquear($solicitud);

            if ($s->estado !== EstadoSolicitudAutorizacion::Pendiente) {
                throw new AutorizacionDenegada('solicitud_no_pendiente', 'La solicitud ya fue resuelta.');
            }

            $ambito = $s->tieneAmbitoEspecifico() ? $s->ambito() : null;
            $delegacionId = $this->autorizador->verificarAprobacionConDelegacion($aprobador, $s->solicitante_id, $s->permiso, $ambito, $s->monto);

            $yaVoto = AprobacionAutorizacion::query()->where('solicitud_autorizacion_id', $s->id)->where('aprobador_id', $aprobador->id)->exists();

            if ($yaVoto) {
                throw new AutorizacionDenegada('aprobacion_duplicada', 'El aprobador ya emitió su decisión.');
            }

            AprobacionAutorizacion::query()->create([
                'solicitud_autorizacion_id' => $s->id,
                'aprobador_id' => $aprobador->id,
                'decision' => $decision,
                'comentario' => $comentario,
                'delegacion_id' => $delegacionId,
            ]);

            if ($decision === DecisionAprobacion::Rechazada) {
                $this->transicionar($s, EstadoSolicitudAutorizacion::Rechazada, $comentario);
            } else {
                $s->aprobaciones_obtenidas++;

                if ($s->aprobaciones_obtenidas >= $s->aprobaciones_requeridas) {
                    $this->transicionar($s, EstadoSolicitudAutorizacion::Aprobada, $comentario);
                } else {
                    $s->save();
                }
            }

            $this->auditoria->registrar('seguridad.solicitud_autorizacion.'.$decision->value, $s, null, [
                'aprobador_uuid' => $aprobador->uuid,
                'aprobaciones' => $s->aprobaciones_obtenidas.'/'.$s->aprobaciones_requeridas,
                'por_delegacion' => $delegacionId !== null,
            ]);

            return $s;
        });
    }

    private function bloquear(SolicitudAutorizacion $solicitud): SolicitudAutorizacion
    {
        /** @var SolicitudAutorizacion $s */
        $s = SolicitudAutorizacion::query()->whereKey($solicitud->id)->lockForUpdate()->firstOrFail();

        return $s;
    }

    private function transicionar(SolicitudAutorizacion $s, EstadoSolicitudAutorizacion $destino, ?string $motivo): void
    {
        if (! $s->estado->puedeCambiarA($destino)) {
            throw new AutorizacionDenegada('transicion_invalida', "Transición inválida {$s->estado->value} → {$destino->value}.");
        }

        $anterior = $s->estado;
        $s->estado = $destino;
        $s->resuelta_en ??= now();
        $s->motivo_resolucion = $motivo === null ? $s->motivo_resolucion : mb_substr($motivo, 0, 300);
        $s->save();

        $this->auditoria->registrar('seguridad.solicitud_autorizacion.transicion', $s, ['estado' => $anterior->value], ['estado' => $destino->value]);

        if (in_array($destino, [EstadoSolicitudAutorizacion::Aprobada, EstadoSolicitudAutorizacion::Rechazada], true)) {
            $this->outbox->registrar('seguridad.solicitud_autorizacion_'.$destino->value, 'solicitud_autorizacion', $s->id, ['solicitud_uuid' => $s->uuid]);
        }
    }
}
