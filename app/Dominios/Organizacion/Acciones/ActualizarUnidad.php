<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Actualiza datos descriptivos (clave, nombre, responsable) de una región o zona.
 * Mover una zona de región se hace con MoverZona (cambia ámbitos de seguridad).
 */
final class ActualizarUnidad
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public function ejecutar(Region|Zona $unidad, array $datos): Region|Zona
    {
        $permitidos = array_intersect_key($datos, array_flip(['clave', 'nombre', 'responsable_usuario_id']));

        return DB::transaction(function () use ($unidad, $permitidos): Region|Zona {
            $antes = $unidad->only(array_keys($permitidos));
            $unidad->fill($permitidos)->save();

            $tipo = $unidad instanceof Region ? 'region' : 'zona';
            $this->auditoria->registrar("organizacion.{$tipo}.editada", $unidad, $antes, $unidad->only(array_keys($permitidos)));

            return $unidad;
        });
    }
}
