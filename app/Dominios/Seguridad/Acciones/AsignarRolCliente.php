<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Asigna el rol base `cliente` (team = empresa) a un usuario de la app cliente recién registrado
 * (evento personas.cliente_registrado_en_app). Si la empresa aún no tiene sus roles base, los crea.
 * Solo aplica a usuarios tipo cliente de ESA empresa. Idempotente.
 */
final class AsignarRolCliente
{
    public const ROL = 'cliente';

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly CrearRolesBaseEmpresa $rolesBase,
        private readonly Auditoria $auditoria,
    ) {}

    public function ejecutar(int $usuarioId): bool
    {
        $empresaId = $this->contexto->idRequerido();
        $usuario = User::query()->find($usuarioId);
        $fila = DB::table('users')->where('id', $usuarioId)->first(['tipo_usuario', 'empresa_id', 'bloqueado_en']);

        if ($usuario === null || $fila === null || $fila->tipo_usuario !== 'cliente' || (int) $fila->empresa_id !== $empresaId || $fila->bloqueado_en !== null) {
            return false;
        }

        $rolId = $this->rolId($empresaId);

        if ($rolId === null) {
            $this->rolesBase->ejecutar(Empresa::query()->findOrFail($empresaId));
            $rolId = $this->rolId($empresaId);
        }

        if ($rolId === null) {
            return false;
        }

        $insertado = DB::transaction(function () use ($usuario, $rolId, $empresaId): bool {
            $insertado = DB::table('model_has_roles')->insertOrIgnore([
                'role_id' => $rolId, 'model_type' => $usuario->getMorphClass(), 'model_id' => $usuario->id, 'empresa_id' => $empresaId,
            ]) > 0;

            if ($insertado) {
                $this->auditoria->registrar('seguridad.rol.asignado', $usuario, null, ['rol' => self::ROL], ['origen' => 'personas.cliente_registrado_en_app']);
            }

            return $insertado;
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $insertado;
    }

    private function rolId(int $empresaId): ?int
    {
        $id = DB::table('roles')->where('empresa_id', $empresaId)->where('name', self::ROL)->where('guard_name', Permiso::GUARD)->value('id');

        return $id === null ? null : (int) $id;
    }
}
