<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Enums\EstadoCaja;
use App\Dominios\Caja\Enums\RolAsignacionCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\AsignacionCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Encargado (uno vigente) y suplentes de cada caja. El efectivo es POR PERSONA: cada quien que
 * maneja efectivo tiene su propia caja como encargado. El encargado solo cambia con la caja
 * cerrada (ciclo); el historial nunca se sobrescribe (se cierra la vigencia).
 */
final class ServicioAsignacionesCaja
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    public function asignar(string $cajaUuid, User $usuario, RolAsignacionCaja $rol, User $asignadoPor, ?string $motivo = null): AsignacionCaja
    {
        return DB::transaction(function () use ($cajaUuid, $usuario, $rol, $asignadoPor, $motivo) {
            $caja = Caja::query()->where('uuid', $cajaUuid)->lockForUpdate()->first()
                ?? throw new ErrorCaja('caja_no_encontrada', 'Caja no encontrada.', null, 404);

            $vigente = $this->vigenteDe($caja, $usuario);
            if ($vigente !== null) {
                if ($vigente->rol === $rol) {
                    return $vigente; // idempotente
                }
                throw new ErrorCaja('asignacion_existente', 'El usuario ya tiene otra asignación vigente en esta caja.', null, 409);
            }

            $ahora = Carbon::now();
            if ($rol === RolAsignacionCaja::Encargado) {
                if ($caja->cicloAbierto()) {
                    throw new ErrorCaja('caja_abierta', 'El encargado solo cambia con la caja cerrada.', null, 409);
                }
                $anterior = $this->encargadoVigente($caja);
                if ($anterior !== null) {
                    $anterior->forceFill(['vigente_hasta' => $ahora, 'finalizado_por' => $asignadoPor->id, 'motivo_fin' => 'Cambio de encargado'])->save();
                }
            }

            $asignacion = AsignacionCaja::query()->create([
                'caja_id' => $caja->id,
                'usuario_id' => $usuario->id,
                'rol' => $rol,
                'vigente_desde' => $ahora,
                'asignado_por' => $asignadoPor->id,
                'motivo' => $motivo,
            ]);

            $this->auditoria->registrar('caja.asignacion.asignar', $asignacion, null, [
                'caja' => $caja->codigo, 'usuario' => $usuario->uuid, 'rol' => $rol->value,
            ], ['motivo' => $motivo]);
            $this->outbox->registrar('caja.encargado_asignado', 'caja', $caja->id, [
                'caja' => $caja->uuid, 'usuario' => $usuario->uuid, 'rol' => $rol->value,
            ]);

            return $asignacion;
        });
    }

    public function finalizar(string $asignacionUuid, User $usuario, string $motivo): AsignacionCaja
    {
        return DB::transaction(function () use ($asignacionUuid, $usuario, $motivo) {
            $asignacion = AsignacionCaja::query()->where('uuid', $asignacionUuid)->first()
                ?? throw new ErrorCaja('asignacion_no_encontrada', 'Asignación no encontrada.', null, 404);
            $caja = Caja::query()->whereKey($asignacion->caja_id)->lockForUpdate()->firstOrFail();
            $asignacion->refresh();
            if ($asignacion->vigente_hasta !== null) {
                return $asignacion;
            }
            if ($asignacion->rol === RolAsignacionCaja::Encargado && $caja->cicloAbierto()) {
                throw new ErrorCaja('caja_abierta', 'El encargado solo cambia con la caja cerrada.', null, 409);
            }

            $asignacion->forceFill(['vigente_hasta' => Carbon::now(), 'finalizado_por' => $usuario->id, 'motivo_fin' => mb_substr($motivo, 0, 500)])->save();
            $this->auditoria->registrar('caja.asignacion.finalizar', $asignacion, ['vigente' => true], ['vigente' => false], ['motivo' => $motivo]);

            return $asignacion;
        });
    }

    public function encargadoVigente(Caja $caja): ?AsignacionCaja
    {
        return AsignacionCaja::query()->where('caja_id', $caja->id)
            ->where('rol', RolAsignacionCaja::Encargado->value)->whereNull('vigente_hasta')->first();
    }

    public function vigenteDe(Caja $caja, User $usuario): ?AsignacionCaja
    {
        return AsignacionCaja::query()->where('caja_id', $caja->id)
            ->where('usuario_id', $usuario->id)->whereNull('vigente_hasta')->first();
    }

    /** Solo el encargado vigente o un suplente vigente pueden abrir/operar como dueño la caja. */
    public function puedeOperar(Caja $caja, User $usuario): bool
    {
        return $this->vigenteDe($caja, $usuario) !== null;
    }

    /**
     * Caja propia y activa del usuario (donde es encargado vigente; si no, la primera donde es
     * suplente). Excluye bóvedas. Para Pagos/Desembolsos/Cobranza: lo cobrado entra a ESTA caja.
     */
    public function cajaOperativaDe(User $usuario): ?Caja
    {
        $asignaciones = AsignacionCaja::query()->where('usuario_id', $usuario->id)->whereNull('vigente_hasta')
            ->orderByRaw("CASE WHEN rol = 'encargado' THEN 0 ELSE 1 END")->orderBy('id')->get();

        foreach ($asignaciones as $a) {
            $caja = Caja::query()->find($a->caja_id);
            if ($caja !== null && $caja->estado === EstadoCaja::Activa && ! $caja->tipo->esCustodia()) {
                return $caja;
            }
        }

        return null;
    }

    /**
     * Bóvedas (custodia) donde el usuario es encargado o suplente vigente.
     *
     * @return list<Caja>
     */
    public function bovedasDe(User $usuario): array
    {
        $ids = AsignacionCaja::query()->where('usuario_id', $usuario->id)->whereNull('vigente_hasta')->pluck('caja_id')->all();

        return array_values(Caja::query()->whereIn('id', $ids)->where('estado', EstadoCaja::Activa->value)->orderBy('id')->get()
            ->filter(fn (Caja $c) => $c->tipo->esCustodia())->all());
    }
}
