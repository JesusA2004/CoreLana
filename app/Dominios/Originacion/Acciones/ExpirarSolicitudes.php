<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\TransicionInvalida;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use Illuminate\Support\Carbon;

/**
 * Expira solicitudes no finales sin movimiento desde hace más de $dias días (estado_cambiado_en).
 * Se ejecuta en el contexto de la empresa (el comando recorre empresas). Cada solicitud se
 * expira en su propia transacción; una que cambió entre tanto se omite.
 */
final class ExpirarSolicitudes
{
    public function __construct(private readonly CancelarSolicitud $cancelar) {}

    public function ejecutar(int $dias): int
    {
        $limite = Carbon::now()->subDays($dias);
        $finales = array_map(fn (EstadoSolicitud $e) => $e->value, array_filter(EstadoSolicitud::cases(), fn (EstadoSolicitud $e) => $e->esFinal()));
        $expiradas = 0;

        SolicitudCredito::query()->whereNotIn('estado', $finales)->where('estado_cambiado_en', '<', $limite)
            ->orderBy('id')->each(function (SolicitudCredito $s) use ($dias, &$expiradas) {
                try {
                    $this->cancelar->ejecutar($s, null, "Expirada por inactividad mayor a {$dias} días", EstadoSolicitud::Expirada);
                    $expiradas++;
                } catch (TransicionInvalida) {
                    // cambió de estado mientras tanto
                }
            });

        return $expiradas;
    }
}
