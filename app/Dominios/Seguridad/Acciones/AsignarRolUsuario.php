<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Dominios\Seguridad\Servicios\ServicioTitulares;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Asigna / retira un rol spatie (team = empresa) a un usuario de la empresa.
 * El rol aplica en las asignaciones organizacionales SIN rol del usuario (ver docs/permisos.md).
 *
 * Reglas: permiso seguridad.rol.asignar / seguridad.rol.retirar en el ámbito del titular; nadie se
 * asigna roles a sí mismo; no se otorga un rol con permisos que el actor no tiene; no se administra
 * a un superadministrador; no se retira al último administrador_empresa.
 */
final class AsignarRolUsuario
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ServicioTitulares $titulares,
        private readonly Auditoria $auditoria,
    ) {}

    public function asignar(User $titular, Rol $rol, User $actor): bool
    {
        $empresaId = $this->validarRol($rol);

        if ($actor->id === $titular->id) {
            throw new AutorizacionDenegada('segregacion_funciones', 'Nadie puede asignarse roles a sí mismo.');
        }

        $this->titulares->verificar($actor, $titular, 'seguridad.rol.asignar', incluirHistoricas: false);
        $this->titulares->verificarSinEscalamiento($actor, $this->titulares->permisosDeRol($rol->id));

        $insertado = DB::transaction(function () use ($titular, $rol, $empresaId): bool {
            $insertado = DB::table('model_has_roles')->insertOrIgnore([
                'role_id' => $rol->id, 'model_type' => $titular->getMorphClass(), 'model_id' => $titular->id, 'empresa_id' => $empresaId,
            ]) > 0;

            if ($insertado) {
                $this->auditoria->registrar('seguridad.rol.asignado', $titular, null, ['rol' => $rol->name]);
            }

            return $insertado;
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $insertado;
    }

    public function retirar(User $titular, Rol $rol, User $actor): void
    {
        $empresaId = $this->validarRol($rol);
        $this->titulares->verificar($actor, $titular, 'seguridad.rol.retirar');
        $this->titulares->verificarSinEscalamiento($actor, $this->titulares->permisosDeRol($rol->id));

        if ($rol->name === ServicioTitulares::ROL_ADMINISTRADOR) {
            $this->titulares->protegerUltimoAdministrador($titular->id, $empresaId);
        }

        DB::transaction(function () use ($titular, $rol, $empresaId): void {
            $eliminados = DB::table('model_has_roles')->where('role_id', $rol->id)->where('model_type', $titular->getMorphClass())
                ->where('model_id', $titular->id)->where('empresa_id', $empresaId)->delete();

            if ($eliminados === 0) {
                throw new ExcepcionApi(404, 'rol_no_asignado', 'El usuario no tiene ese rol.');
            }

            $this->auditoria->registrar('seguridad.rol.retirado', $titular, ['rol' => $rol->name], null);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function validarRol(Rol $rol): int
    {
        $empresaId = $this->contexto->idRequerido();

        if ($rol->empresa_id !== $empresaId) {
            throw new ExcepcionApi(404, 'rol_no_encontrado', 'El rol no existe.');
        }

        return $empresaId;
    }
}
