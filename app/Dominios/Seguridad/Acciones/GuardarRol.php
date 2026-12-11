<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Dominios\Seguridad\Servicios\ServicioTitulares;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Crea un rol personalizado de la empresa o edita uno existente (descripción y permisos).
 *
 * Anti-escalamiento: solo se incluyen permisos que el actor tiene, y no se edita un rol que ya
 * contiene permisos que el actor no tiene. administrador_empresa solo lo edita un superadministrador.
 */
final class GuardarRol
{
    public const PATRON_NOMBRE = '/^[a-z][a-z0-9_]{2,79}$/';

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Autorizador $autorizador,
        private readonly ServicioTitulares $titulares,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @param  list<string>  $permisos
     */
    public function crear(string $nombre, ?string $descripcion, array $permisos, User $actor): Rol
    {
        $empresaId = $this->contexto->idRequerido();
        $this->autorizador->verificar($actor, 'seguridad.rol.crear');

        if (preg_match(self::PATRON_NOMBRE, $nombre) !== 1) {
            throw new ExcepcionApi(422, 'nombre_rol_invalido', 'El nombre del rol debe ser snake_case (3 a 80 caracteres).');
        }

        if (DB::table('roles')->where('empresa_id', $empresaId)->where('name', $nombre)->where('guard_name', Permiso::GUARD)->exists()) {
            throw new ExcepcionApi(409, 'rol_existente', 'Ya existe un rol con ese nombre en la empresa.');
        }

        $ids = $this->idsPermisos($permisos);
        $this->titulares->verificarSinEscalamiento($actor, $permisos);

        $rol = DB::transaction(function () use ($empresaId, $nombre, $descripcion, $ids, $permisos): Rol {
            $rolId = DB::table('roles')->insertGetId([
                'empresa_id' => $empresaId, 'name' => $nombre, 'guard_name' => Permiso::GUARD, 'descripcion' => $descripcion,
                'es_base' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('role_has_permissions')->insert(array_map(fn (int $p) => ['permission_id' => $p, 'role_id' => $rolId], $ids));

            /** @var Rol $rol */
            $rol = Rol::query()->findOrFail($rolId);
            $this->auditoria->registrar('seguridad.rol.creado', null, null, ['rol' => $nombre, 'permisos' => $permisos]);

            return $rol;
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $rol;
    }

    /**
     * @param  list<string>|null  $permisos  null = no cambia los permisos
     */
    public function editar(Rol $rol, ?string $descripcion, ?array $permisos, User $actor): Rol
    {
        $this->autorizador->verificar($actor, 'seguridad.rol.editar');
        $this->exigirEditable($rol, $actor);

        $ids = $permisos === null ? null : $this->idsPermisos($permisos);

        if ($permisos !== null) {
            $this->titulares->verificarSinEscalamiento($actor, $permisos);
        }

        DB::transaction(function () use ($rol, $descripcion, $permisos, $ids): void {
            $antes = $this->titulares->permisosDeRol($rol->id);

            DB::table('roles')->where('id', $rol->id)->update(['descripcion' => $descripcion ?? $rol->descripcion, 'updated_at' => now()]);

            if ($ids !== null) {
                DB::table('role_has_permissions')->where('role_id', $rol->id)->delete();
                DB::table('role_has_permissions')->insert(array_map(fn (int $p) => ['permission_id' => $p, 'role_id' => $rol->id], $ids));
            }

            $this->auditoria->registrar('seguridad.rol.editado', null, ['rol' => $rol->name, 'permisos' => $antes], [
                'descripcion' => $descripcion, 'permisos' => $permisos ?? $antes,
            ]);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $rol->refresh();
    }

    public function eliminar(Rol $rol, User $actor): void
    {
        $this->autorizador->verificar($actor, 'seguridad.rol.eliminar');
        $this->exigirEditable($rol, $actor);

        if ($rol->es_base) {
            throw new ExcepcionApi(409, 'rol_base', 'Los roles base no se eliminan.');
        }

        $enUso = DB::table('model_has_roles')->where('role_id', $rol->id)->exists()
            || DB::table('asignaciones_organizacionales')->where('role_id', $rol->id)->exists();

        if ($enUso) {
            throw new ExcepcionApi(409, 'rol_en_uso', 'El rol está asignado a usuarios; retírelo antes de eliminarlo.');
        }

        DB::transaction(function () use ($rol): void {
            $this->auditoria->registrar('seguridad.rol.eliminado', null, ['rol' => $rol->name, 'permisos' => $this->titulares->permisosDeRol($rol->id)]);
            DB::table('roles')->where('id', $rol->id)->delete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function exigirEditable(Rol $rol, User $actor): void
    {
        if ($rol->empresa_id !== $this->contexto->idRequerido()) {
            throw new ExcepcionApi(404, 'rol_no_encontrado', 'El rol no existe.');
        }

        if ($actor->esSuperadministrador()) {
            return;
        }

        if ($rol->name === ServicioTitulares::ROL_ADMINISTRADOR) {
            throw new AutorizacionDenegada('rol_protegido', 'El rol administrador_empresa solo lo modifica la plataforma.');
        }

        // No se puede modificar un rol más privilegiado que uno mismo.
        $this->titulares->verificarSinEscalamiento($actor, $this->titulares->permisosDeRol($rol->id));
    }

    /**
     * @param  list<string>  $permisos
     * @return list<int>
     */
    private function idsPermisos(array $permisos): array
    {
        $permisos = array_values(array_unique($permisos));
        $ids = DB::table('permissions')->where('guard_name', Permiso::GUARD)->whereIn('name', $permisos)->pluck('id', 'name');

        $inexistentes = array_values(array_diff($permisos, $ids->keys()->all()));

        if ($inexistentes !== []) {
            throw new ExcepcionApi(422, 'permiso_inexistente', 'Permisos inexistentes: '.implode(', ', array_slice($inexistentes, 0, 10)));
        }

        return array_values(array_map(fn ($v) => (int) $v, $ids->all()));
    }
}
