<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Dominios\Seguridad\Servicios\CatalogoRolesBase;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Crea (o completa) los roles base de una empresa. Idempotente y ADITIVO:
 * agrega permisos nuevos que coincidan con los patrones; nunca quita permisos.
 */
final class CrearRolesBaseEmpresa
{
    public function __construct(private readonly Auditoria $auditoria, private readonly ContextoEmpresa $contexto) {}

    /**
     * @return array<string, int>
     */
    public function ejecutar(Empresa $empresa): array
    {
        /** @var list<string> $disponibles */
        $disponibles = DB::table('permissions')->where('guard_name', Permiso::GUARD)->orderBy('name')->pluck('name')->all();
        $idsPorNombre = DB::table('permissions')->where('guard_name', Permiso::GUARD)->pluck('id', 'name');

        $resultado = $this->contexto->ejecutarEn($empresa->id, function () use ($empresa, $disponibles, $idsPorNombre): array {
            return DB::transaction(function () use ($empresa, $disponibles, $idsPorNombre): array {
                $agregados = [];

                foreach (CatalogoRolesBase::definiciones() as $nombre => $def) {
                    $rolId = DB::table('roles')->where('empresa_id', $empresa->id)->where('name', $nombre)->where('guard_name', Permiso::GUARD)->value('id');

                    if ($rolId === null) {
                        $rolId = DB::table('roles')->insertGetId([
                            'empresa_id' => $empresa->id,
                            'name' => $nombre,
                            'guard_name' => Permiso::GUARD,
                            'descripcion' => $def['descripcion'],
                            'es_base' => true,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }

                    $deseados = array_map(fn (string $p): int => (int) $idsPorNombre[$p], CatalogoRolesBase::resolver($nombre, $disponibles));
                    $actuales = DB::table('role_has_permissions')->where('role_id', $rolId)->pluck('permission_id')->map(fn ($v) => (int) $v)->all();
                    $nuevos = array_values(array_diff($deseados, $actuales));

                    foreach (array_chunk($nuevos, 500) as $lote) {
                        DB::table('role_has_permissions')->insert(array_map(fn (int $p) => ['permission_id' => $p, 'role_id' => $rolId], $lote));
                    }

                    $agregados[$nombre] = count($nuevos);
                }

                $this->auditoria->registrar('seguridad.roles_base.sincronizados', $empresa, null, null, ['agregados' => $agregados]);

                return $agregados;
            });
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $resultado;
    }
}
