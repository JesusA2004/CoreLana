<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Proveedores;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Rutas\Http\Recursos\PresentadorRutas;
use App\Dominios\Rutas\Permisos as PermisosRutas;
use App\Dominios\Rutas\Servicios\ResolutorCoberturaRuta;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Sección "ruta": rutas que el gestor opera hoy (propias no suspendidas + coberturas de volante,
 * ResolutorCoberturaRuta::rutasQueOperaHoy) con trayecto, corredor y paradas planeadas, y sus geocercas.
 * Si deja de operar una ruta (rotación, cobertura terminada), su clave sale como baja y se reenvía hasta el acuse.
 *
 * Claves: "ruta:<uuid>" (datos de PresentadorRutas::ruta(detalle) + rol + cobertura_uuid), "geocerca:<uuid>".
 */
final class ProveedorRutas extends ProveedorPorInstantanea
{
    public function __construct(private readonly ResolutorCoberturaRuta $resolutor) {}

    public function seccion(): string
    {
        return 'ruta';
    }

    public function permisoRequerido(): string
    {
        return PermisosRutas::RUTA_VER_PROPIA;
    }

    protected function instantanea(User $usuario, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        $geocercas = [];

        foreach ($this->resolutor->rutasQueOperaHoy($usuario, $instante) as $r) {
            $ruta = $r['ruta'];
            $datos = PresentadorRutas::ruta($ruta, true);
            unset($datos['advertencias']);

            yield 'ruta:'.$ruta->uuid => [
                ...$datos,
                'rol' => $r['rol']->value,
                'cobertura_uuid' => $r['cobertura']?->uuid,
            ];

            if ($ruta->geocerca_id !== null) {
                $geocercas[] = $ruta->geocerca_id;
            }
        }

        if ($geocercas === []) {
            return;
        }

        $filas = DB::table('geocercas')
            ->where('empresa_id', $dispositivo->empresa_id)
            ->whereIn('id', array_values(array_unique($geocercas)))
            ->orderBy('id')
            ->selectRaw('uuid, nombre, tipo, radio_metros, activa, ST_AsGeoJSON(geometria::geometry, 6) AS geometria')
            ->get();

        foreach ($filas as $g) {
            yield 'geocerca:'.$g->uuid => [
                'uuid' => (string) $g->uuid,
                'nombre' => (string) $g->nombre,
                'tipo' => (string) $g->tipo,
                'radio_metros' => $g->radio_metros === null ? null : (string) $g->radio_metros,
                'activa' => (bool) $g->activa,
                'geometria' => json_decode((string) $g->geometria, true),
            ];
        }
    }
}
