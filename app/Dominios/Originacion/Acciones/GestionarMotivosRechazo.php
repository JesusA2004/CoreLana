<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Modelos\MotivoRechazo;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo configurable de motivos de rechazo por empresa (alta/edición/desactivación).
 */
final class GestionarMotivosRechazo
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos  Validados: clave, nombre, categoria
     */
    public function crear(array $datos, User $usuario): MotivoRechazo
    {
        return DB::transaction(function () use ($datos, $usuario) {
            $m = MotivoRechazo::create($datos + ['activo' => true, 'creado_por' => $usuario->id]);
            $this->auditoria->registrar('originacion.motivo_rechazo.creado', $m, null, $m->only(['clave', 'nombre', 'categoria']));

            return $m;
        });
    }

    /**
     * @param  array<string, mixed>  $datos  nombre?, categoria?, activo?
     */
    public function actualizar(MotivoRechazo $motivo, array $datos): MotivoRechazo
    {
        return DB::transaction(function () use ($motivo, $datos) {
            $antes = $motivo->only(['nombre', 'categoria', 'activo']);
            $motivo->fill(array_intersect_key($datos, array_flip(['nombre', 'categoria', 'activo'])))->save();
            $this->auditoria->registrar('originacion.motivo_rechazo.actualizado', $motivo, $antes, $motivo->only(['nombre', 'categoria', 'activo']));

            return $motivo;
        });
    }
}
