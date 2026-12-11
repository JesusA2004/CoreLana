<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Dominios\Organizacion\Modelos\Region;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

final class CrearRegion
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array{clave: string, nombre: string, responsable_usuario_id?: int|null}  $datos
     */
    public function ejecutar(array $datos): Region
    {
        return DB::transaction(function () use ($datos): Region {
            $region = Region::query()->create([
                'clave' => $datos['clave'],
                'nombre' => $datos['nombre'],
                'responsable_usuario_id' => $datos['responsable_usuario_id'] ?? null,
                'estado' => EstadoUnidad::Activa,
            ]);

            $this->auditoria->registrar('organizacion.region.creada', $region, null, $region->only(['clave', 'nombre', 'responsable_usuario_id']));

            return $region;
        });
    }
}
