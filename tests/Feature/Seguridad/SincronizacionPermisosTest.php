<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Acciones\CrearRolesBaseEmpresa;
use App\Dominios\Seguridad\Servicios\CatalogoRolesBase;
use App\Dominios\Seguridad\Servicios\SincronizadorPermisos;
use Illuminate\Support\Facades\DB;

it('sincroniza los catálogos de todos los dominios de forma idempotente', function () {
    $this->artisan('corelana:permisos:sincronizar')->assertSuccessful();

    $total = DB::table('permissions')->count();
    $catalogo = collect(app(SincronizadorPermisos::class)->descubrir())->flatMap(fn ($d) => array_keys($d));

    expect($total)->toBe($catalogo->count())
        ->and($catalogo->contains('organizacion.sucursal.crear'))->toBeTrue()
        ->and($catalogo->contains('seguridad.delegacion.crear'))->toBeTrue()
        ->and(DB::table('permissions')->where('guard_name', '<>', 'web')->count())->toBe(0);

    $segunda = app(SincronizadorPermisos::class)->sincronizar();

    expect($segunda['creados'])->toBe(0)
        ->and($segunda['actualizados'])->toBe(0)
        ->and($segunda['sin_cambios'])->toBe($total)
        ->and(DB::table('permissions')->count())->toBe($total);
});

it('actualiza metadatos y reporta/elimina huérfanos', function () {
    sincronizarPermisos();
    DB::table('permissions')->where('name', 'organizacion.sucursal.crear')->update(['descripcion' => 'vieja']);
    asegurarPermisos(['viejo.recurso.accion']);

    $r = app(SincronizadorPermisos::class)->sincronizar();
    expect($r['actualizados'])->toBe(1)->and($r['huerfanos'])->toBe(['viejo.recurso.accion']);

    $this->artisan('corelana:permisos:sincronizar', ['--eliminar-huerfanos' => true])->assertSuccessful();
    expect(DB::table('permissions')->where('name', 'viejo.recurso.accion')->exists())->toBeFalse();
});

it('crea los roles base por empresa de forma aditiva e idempotente', function () {
    sincronizarPermisos();
    $a = Empresa::factory()->create();
    $b = Empresa::factory()->create();

    app(CrearRolesBaseEmpresa::class)->ejecutar($a);
    $permisosAdmin = DB::table('role_has_permissions')->join('roles', 'roles.id', '=', 'role_has_permissions.role_id')
        ->where('roles.empresa_id', $a->id)->where('roles.name', 'administrador_empresa')->count();

    expect(DB::table('roles')->where('empresa_id', $a->id)->count())->toBe(count(CatalogoRolesBase::definiciones()))
        ->and(DB::table('roles')->where('empresa_id', $b->id)->count())->toBe(0)
        ->and($permisosAdmin)->toBe(DB::table('permissions')->count());

    // Un permiso nuevo de otro dominio se incorpora al re-sincronizar, sin duplicar.
    // Permiso inexistente en cualquier catálogo (independiente del avance de otros dominios).
    asegurarPermisos(['caja.prueba_sincronizacion.operar']);
    $agregados = app(CrearRolesBaseEmpresa::class)->ejecutar($a);

    expect($agregados['cajero'])->toBe(1)
        ->and($agregados['administrador_empresa'])->toBe(1)
        ->and($agregados['auditor'])->toBe(0)
        ->and(app(CrearRolesBaseEmpresa::class)->ejecutar($a))->each->toBe(0);

    $this->artisan('corelana:permisos:sincronizar', ['--roles-base' => true])->assertSuccessful();
    expect(DB::table('roles')->where('empresa_id', $b->id)->count())->toBe(count(CatalogoRolesBase::definiciones()));
});

it('el auditor solo lee y exporta; el cajero no administra seguridad', function () {
    sincronizarPermisos();
    asegurarPermisos(['caja.sesion.abrir', 'caja.sesion.ver']);
    $todos = DB::table('permissions')->pluck('name')->all();

    $auditor = CatalogoRolesBase::resolver('auditor', $todos);
    $cajero = CatalogoRolesBase::resolver('cajero', $todos);

    expect(collect($auditor)->every(fn ($p) => str_ends_with($p, '.ver') || str_ends_with($p, '.exportar')))->toBeTrue()
        ->and($auditor)->toContain('seguridad.bitacora.ver')
        ->and($cajero)->toContain('caja.sesion.abrir')
        ->and(collect($cajero)->filter(fn ($p) => str_starts_with($p, 'seguridad.'))->all())->toBe([]);
});
