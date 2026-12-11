<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

final class CrearZona
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array{clave: string, nombre: string, responsable_usuario_id?: int|null}  $datos
     */
    public function ejecutar(array $datos, ?Region $region): Zona
    {
        return DB::transaction(function () use ($datos, $region): Zona {
            $zona = Zona::query()->create([
                'region_id' => $region?->id,
                'clave' => $datos['clave'],
                'nombre' => $datos['nombre'],
                'responsable_usuario_id' => $datos['responsable_usuario_id'] ?? null,
                'estado' => EstadoUnidad::Activa,
            ]);

            $this->auditoria->registrar('organizacion.zona.creada', $zona, null, $zona->only(['clave', 'nombre', 'region_id', 'responsable_usuario_id']));

            return $zona;
        });
    }
}
