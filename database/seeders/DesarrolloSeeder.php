<?php

namespace Database\Seeders;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Acciones\AsignarUsuarioOrganizacion;
use App\Dominios\Seguridad\Acciones\ConfigurarLimiteAutorizacion;
use App\Dominios\Seguridad\Acciones\CrearRolesBaseEmpresa;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Datos mínimos para ver la interfaz en desarrollo local: una empresa y su administrador.
 * Nunca en producción. Uso: php artisan db:seed --class=DesarrolloSeeder
 */
class DesarrolloSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DesarrolloSeeder no se ejecuta en producción.');
        }

        $empresa = Empresa::query()->where('nombre_comercial', 'Financiera Demo')->first()
            ?? Empresa::factory()->create(['nombre_comercial' => 'Financiera Demo']);

        Artisan::call('corelana:permisos:sincronizar');
        app(CrearRolesBaseEmpresa::class)->ejecutar($empresa);

        $admin = User::query()->firstOrCreate(
            ['email' => 'admin@corelana.test'],
            ['name' => 'Administrador Demo', 'password' => Hash::make('demo-local-123'), 'email_verified_at' => now()],
        );

        app(ContextoEmpresa::class)->ejecutarEn($empresa->id, function () use ($empresa, $admin): void {
            $rol = Rol::query()->where('name', 'administrador_empresa')->where('empresa_id', $empresa->id)->firstOrFail();

            if (! DB::table('asignaciones_organizacionales')->where('usuario_id', $admin->id)->where('empresa_id', $empresa->id)->exists()) {
                app(AsignarUsuarioOrganizacion::class)->ejecutar($admin, null, $rol, null);
            }

            foreach (DB::table('permissions')->where('por_monto', true)
                ->whereIn('id', DB::table('role_has_permissions')->where('role_id', $rol->id)->select('permission_id'))
                ->pluck('name') as $permiso) {
                app(ConfigurarLimiteAutorizacion::class)->ejecutar((string) $permiso, BigDecimal::of('1000000.00'), $rol);
            }
        });
    }
}
