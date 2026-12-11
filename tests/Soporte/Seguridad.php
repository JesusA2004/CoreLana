<?php

/*
|--------------------------------------------------------------------------
| Ayudantes de pruebas compartidos: empresas, permisos, roles, ámbitos y tokens API.
|--------------------------------------------------------------------------
| Uso típico:
|   $empresa = Empresa::factory()->create();
|   $sucursal = enEmpresa($empresa, fn () => Sucursal::factory()->create());
|   $cajero = usuarioConPermisos($empresa, ['caja.sesion.abrir'], $sucursal);
|   $this->withHeaders(encabezadosApi($cajero, $empresa))->postJson(...);
|
| Los permisos que no existan se crean al vuelo (o use sincronizarPermisos()).
*/

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Dominios\Seguridad\Acciones\AsignarUsuarioOrganizacion;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Dominios\Seguridad\Servicios\EmisorTokens;
use App\Dominios\Seguridad\Servicios\SincronizadorPermisos;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

/**
 * Ejecuta un bloque con la empresa en contexto.
 *
 * @template T
 *
 * @param  Closure(): T  $bloque
 * @return T
 */
function enEmpresa(Empresa|int $empresa, Closure $bloque): mixed
{
    return app(ContextoEmpresa::class)->ejecutarEn($empresa instanceof Empresa ? $empresa->id : $empresa, $bloque);
}

/** Sincroniza todos los catálogos app/Dominios/* /Permisos.php. */
function sincronizarPermisos(): void
{
    app(SincronizadorPermisos::class)->sincronizar();
}

/**
 * Crea los permisos indicados si no existen.
 *
 * @param  list<string>  $nombres
 * @param  array{por_monto?: bool, dual?: bool, sensible?: bool}  $banderas
 */
function asegurarPermisos(array $nombres, array $banderas = []): void
{
    foreach ($nombres as $nombre) {
        DB::table('permissions')->insertOrIgnore([
            'name' => $nombre,
            'guard_name' => Permiso::GUARD,
            'dominio' => explode('.', $nombre)[0],
            'descripcion' => 'Permiso de prueba '.$nombre,
            'por_monto' => $banderas['por_monto'] ?? false,
            'dual' => $banderas['dual'] ?? false,
            'sensible' => $banderas['sensible'] ?? false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

/**
 * Crea un rol de la empresa con los permisos dados.
 *
 * @param  list<string>  $permisos
 */
function crearRolConPermisos(Empresa $empresa, array $permisos, ?string $nombre = null): Rol
{
    asegurarPermisos($permisos);

    $rolId = DB::table('roles')->insertGetId([
        'empresa_id' => $empresa->id,
        'name' => $nombre ?? 'rol_prueba_'.Str::lower(Str::random(8)),
        'guard_name' => Permiso::GUARD,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $ids = DB::table('permissions')->whereIn('name', $permisos)->where('guard_name', Permiso::GUARD)->pluck('id');
    DB::table('role_has_permissions')->insert($ids->map(fn ($id) => ['permission_id' => $id, 'role_id' => $rolId])->all());
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    /** @var Rol $rol */
    $rol = Rol::query()->findOrFail($rolId);

    return $rol;
}

/**
 * Usuario con un rol (nuevo) que tiene $permisos, asignado al ámbito $unidad
 * (null = toda la empresa; usar $cajaId para nivel caja).
 *
 * @param  list<string>  $permisos
 */
function usuarioConPermisos(Empresa $empresa, array $permisos, Region|Zona|Sucursal|NodoOperativo|null $unidad = null, ?User $usuario = null, ?int $cajaId = null): User
{
    $usuario ??= User::factory()->create();
    $rol = crearRolConPermisos($empresa, $permisos);

    asignarAmbito($usuario, $empresa, $unidad, $rol, $cajaId);

    return $usuario;
}

/** Asigna un ámbito (y rol opcional) a un usuario existente. */
function asignarAmbito(User $usuario, Empresa $empresa, Region|Zona|Sucursal|NodoOperativo|null $unidad = null, ?Rol $rol = null, ?int $cajaId = null): void
{
    enEmpresa($empresa, fn () => app(AsignarUsuarioOrganizacion::class)->ejecutar($usuario, $unidad, $rol, $cajaId));
}

/** Token Sanctum de dispositivo para el usuario en la empresa. */
function tokenApi(User $usuario, Empresa $empresa, ?string $identificadorDispositivo = null): string
{
    $resultado = app(EmisorTokens::class)->emitir($usuario, $empresa, [
        'identificador' => $identificadorDispositivo ?? 'equipo-prueba-'.Str::random(24),
        'plataforma' => 'android',
    ]);

    return $resultado['token']->plainTextToken;
}

/**
 * Encabezados para llamar la API como $usuario en $empresa. Olvida el usuario
 * autenticado de solicitudes previas (los guards se conservan entre llamadas de prueba).
 *
 * @return array<string, string>
 */
function encabezadosApi(User $usuario, Empresa $empresa, ?string $identificadorDispositivo = null): array
{
    $token = tokenApi($usuario, $empresa, $identificadorDispositivo);
    app('auth')->forgetGuards();

    return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
}

/** Olvida la autenticación cacheada entre solicitudes de una misma prueba. */
function olvidarAutenticacion(): void
{
    app('auth')->forgetGuards();
}
