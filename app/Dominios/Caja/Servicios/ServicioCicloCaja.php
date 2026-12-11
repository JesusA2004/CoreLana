<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\HistorialSesionCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Models\User;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Ciclo estricto de cada caja: apertura → cierre → apertura… (cajas.ultimo_evento_ciclo,
 * sesion_vigente_id y ultimo_numero_ciclo, reforzado por el trigger caja_validar_ciclo) y
 * transiciones de la sesión con historial. Requiere la transacción del llamador.
 */
final class ServicioCicloCaja
{
    public function __construct(
        private readonly ServicioCaja $caja,
        private readonly Outbox $outbox,
    ) {}

    /** Con la fila de la caja bloqueada y la sesión recién insertada. */
    public function registrarApertura(Caja $caja, SesionCaja $sesion): void
    {
        $caja->forceFill([
            'ultimo_evento_ciclo' => 'apertura',
            'sesion_vigente_id' => $sesion->id,
            'ultimo_numero_ciclo' => $sesion->numero_ciclo,
        ])->save();
    }

    /** Cierra el ciclo de la caja (la sesión vigente ya está cerrada o cancelada). */
    public function registrarCierre(int $cajaId): void
    {
        $caja = Caja::query()->whereKey($cajaId)->lockForUpdate()->firstOrFail();
        $caja->forceFill(['ultimo_evento_ciclo' => 'cierre', 'sesion_vigente_id' => null])->save();
    }

    /**
     * Cierre definitivo de la sesión: el efectivo restante debe ser exactamente lo retenido
     * (0 o el fondo fijo; en bóvedas, su resguardo). Cierra el ciclo de la caja.
     */
    public function finalizarCierre(SesionCaja $sesion, Caja $caja, User $usuario, string $motivo): void
    {
        $saldo = $this->caja->saldoEfectivo($sesion);
        $retenido = $sesion->efectivo_retenido;
        if ($retenido === null || ! $saldo->isEqualTo($retenido)) {
            throw new ErrorCaja('efectivo_sin_entregar', "La sesión aún tiene efectivo por entregar ({$saldo}).", null, 409);
        }

        $origen = $sesion->estado;
        if (! $origen->puedeCambiarA(EstadoSesionCaja::Cerrada)) {
            throw new ErrorCaja('transicion_invalida', "La sesión no puede pasar de {$origen->value} a cerrada.", null, 409);
        }
        $sesion->forceFill([
            'estado' => EstadoSesionCaja::Cerrada,
            'cerrada_en' => Carbon::now(),
            'efectivo_final_cierre' => $saldo,
        ])->save();
        $this->historial($sesion, $origen, EstadoSesionCaja::Cerrada, $usuario, $motivo);
        if (! $sesion->es_continuidad) {
            $this->registrarCierre($caja->id); // la continuidad no participa en el ciclo estricto
        }

        $this->outbox->registrar('caja.sesion_cerrada', 'sesion_caja', $sesion->id, [
            'sesion' => $sesion->uuid, 'caja' => $caja->uuid, 'numero_ciclo' => $sesion->numero_ciclo,
            'efectivo_esperado' => (string) $sesion->efectivo_esperado_cierre, 'efectivo_contado' => (string) $sesion->efectivo_contado_cierre,
            'diferencia' => (string) $sesion->diferencia_cierre, 'efectivo_entregado' => (string) $sesion->efectivo_entregado,
            'efectivo_final' => (string) $saldo, 'fecha_operativa' => $sesion->fecha_operativa->toDateString(),
        ]);
    }

    public function transicion(SesionCaja $sesion, EstadoSesionCaja $destino, User $usuario, ?string $motivo): void
    {
        $origen = $sesion->estado;
        if (! $origen->puedeCambiarA($destino)) {
            throw new ErrorCaja('transicion_invalida', "La sesión no puede pasar de {$origen->value} a {$destino->value}.", null, 409);
        }
        $sesion->estado = $destino;
        if ($destino === EstadoSesionCaja::EnCorte) {
            $sesion->en_corte_desde = CarbonImmutable::now();
        }
        if ($destino === EstadoSesionCaja::PendienteEntrega && $sesion->pendiente_entrega_desde === null) {
            $sesion->pendiente_entrega_desde = CarbonImmutable::now();
        }
        $sesion->save();
        $this->historial($sesion, $origen, $destino, $usuario, $motivo);
    }

    public function historial(SesionCaja $sesion, ?EstadoSesionCaja $origen, EstadoSesionCaja $destino, User $usuario, ?string $motivo): void
    {
        HistorialSesionCaja::query()->create([
            'sesion_id' => $sesion->id,
            'estado_anterior' => $origen,
            'estado_nuevo' => $destino,
            'usuario_id' => $usuario->id,
            'motivo' => $motivo !== null ? mb_substr($motivo, 0, 500) : null,
            'ocurrido_en' => Carbon::now(),
        ]);
    }
}
