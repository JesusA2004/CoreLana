<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\Originacion\Modelos\SesionComite;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Modelos\SolicitudSesionComite;
use Illuminate\Support\Carbon;

/**
 * Agenda y resolución de comités.
 *
 * Regla de resolución (N = miembros convocados al abrir la sesión, Q = quórum,
 * F/C/A = votos a favor/en contra/abstenciones, V = F+C+A, R = N−V pendientes):
 *   - aprobada  si V ≥ Q y 2F > N          (mayoría absoluta de los convocados; ningún voto restante la revierte)
 *   - rechazada si V ≥ Q y 2(F+R) ≤ N      (la aprobación ya es imposible)
 *   - pendiente en otro caso.
 * Las abstenciones cuentan para el quórum pero no a favor.
 */
final class AgendaComite
{
    public function agregar(SesionComite $sesion, SolicitudCredito $s): SolicitudSesionComite
    {
        $orden = (int) SolicitudSesionComite::query()->where('sesion_comite_id', $sesion->id)->max('orden') + 1;

        return SolicitudSesionComite::create([
            'sesion_comite_id' => $sesion->id,
            'solicitud_credito_id' => $s->id,
            'orden' => $orden,
        ]);
    }

    public function pendiente(SolicitudCredito $s, bool $bloquear = false): ?SolicitudSesionComite
    {
        $q = SolicitudSesionComite::query()->where('solicitud_credito_id', $s->id)->whereNull('resultado');
        if ($bloquear) {
            $q->lockForUpdate();
        }

        /** @var SolicitudSesionComite|null */
        return $q->first();
    }

    public function resolverPendiente(SolicitudCredito $s, string $resultado): ?SolicitudSesionComite
    {
        $punto = $this->pendiente($s, true);
        $punto?->forceFill(['resultado' => $resultado, 'resuelta_en' => Carbon::now()])->save();

        return $punto;
    }

    /**
     * @return 'aprobada'|'rechazada'|null
     */
    public static function decision(int $convocados, int $quorum, int $favor, int $contra, int $abstenciones): ?string
    {
        $emitidos = $favor + $contra + $abstenciones;
        if ($emitidos < $quorum) {
            return null;
        }
        if (2 * $favor > $convocados) {
            return 'aprobada';
        }
        $restantes = max(0, $convocados - $emitidos);
        if (2 * ($favor + $restantes) <= $convocados) {
            return 'rechazada';
        }

        return null;
    }
}
