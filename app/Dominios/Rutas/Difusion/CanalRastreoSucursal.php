<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Difusion;

use App\Dominios\Rutas\Permisos;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Autorización del canal privado `empresas.{empresa}.sucursales.{sucursal}.rastreo`
 * (UbicacionGestorActualizada): solo quien tiene rutas.ubicacion.ver_equipo sobre esa sucursal.
 * Falla cerrado: empresa o sucursal inexistente, de otra empresa o cualquier error ⇒ false.
 */
final class CanalRastreoSucursal
{
    public function __construct(
        private readonly AutorizadorCoreLana $autorizador,
        private readonly ContextoEmpresa $contexto,
    ) {}

    public function join(User $usuario, string $empresa, string $sucursal): bool
    {
        try {
            $empresaId = DB::table('empresas')->where('uuid', $empresa)->value('id');

            if ($empresaId === null) {
                return false;
            }

            $fila = DB::table('sucursales')->where('empresa_id', $empresaId)->where('uuid', $sucursal)->first(['id', 'region_id', 'zona_id']);

            if ($fila === null) {
                return false;
            }

            return (bool) $this->contexto->ejecutarEn((int) $empresaId, fn () => $this->autorizador->puede(
                $usuario,
                Permisos::UBICACION_VER_EQUIPO,
                new AmbitoOperacion((int) $empresaId, $fila->region_id !== null ? (int) $fila->region_id : null, $fila->zona_id !== null ? (int) $fila->zona_id : null, (int) $fila->id),
            ));
        } catch (Throwable) {
            return false;
        }
    }
}
