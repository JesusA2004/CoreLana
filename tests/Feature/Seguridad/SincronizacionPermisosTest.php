<?php

use App\Dominios\Comunicaciones\Permisos;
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

it('retira seguridad.bitacora.* (sin endpoint; la bitácora es de Auditoría) como huérfanos que se eliminan', function () {
    $catalogo = app(SincronizadorPermisos::class)->descubrir();
    expect($catalogo[App\Dominios\Seguridad\Permisos::class])->not->toHaveKeys(['seguridad.bitacora.ver', 'seguridad.bitacora.exportar'])
        ->and($catalogo[App\Dominios\Auditoria\Permisos::class])->toHaveKeys(['auditoria.bitacora.ver', 'auditoria.bitacora.exportar']);

    // Base sincronizada antes del retiro: el permiso viejo existe y está asignado a un rol.
    sincronizarPermisos();
    asegurarPermisos(['seguridad.bitacora.ver', 'seguridad.bitacora.exportar']);
    $empresa = Empresa::factory()->create();
    app(CrearRolesBaseEmpresa::class)->ejecutar($empresa);
    $rol = DB::table('roles')->where('empresa_id', $empresa->id)->where('name', 'auditor')->value('id');
    $asignado = fn () => DB::table('role_has_permissions')->where('role_id', $rol)->join('permissions', 'permissions.id', '=', 'permission_id')->where('permissions.name', 'like', 'seguridad.bitacora.%')->exists();
    expect($asignado())->toBeTrue(); // el patrón del auditor (*.ver) lo asignó

    $r = app(SincronizadorPermisos::class)->sincronizar();
    expect($r['huerfanos'])->toEqualCanonicalizing(['seguridad.bitacora.ver', 'seguridad.bitacora.exportar'])->and($r['eliminados'])->toBe(0);

    $this->artisan('corelana:permisos:sincronizar', ['--eliminar-huerfanos' => true])->assertSuccessful();
    expect(DB::table('permissions')->where('name', 'like', 'seguridad.bitacora.%')->exists())->toBeFalse()
        ->and($asignado())->toBeFalse();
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

    $autoservicio = fn ($p) => fnmatch(CatalogoRolesBase::AUTOSERVICIO_COMUNICACIONES, $p) || fnmatch(CatalogoRolesBase::AUTOSERVICIO_SESIONES, $p);

    expect(collect($auditor)->reject($autoservicio)
        ->every(fn ($p) => str_ends_with($p, '.ver') || str_ends_with($p, '.exportar') || $p === 'seguridad.sesion.ver_todas'))->toBeTrue()
        ->and($auditor)->toContain('auditoria.bitacora.ver', 'seguridad.sesion.ver_todas')->not->toContain('seguridad.bitacora.ver')
        ->and($cajero)->toContain('caja.sesion.abrir', 'seguridad.sesion.ver_propias', 'seguridad.sesion.cerrar_propias')
        ->and(collect($cajero)->reject($autoservicio)->filter(fn ($p) => str_starts_with($p, 'seguridad.'))->all())->toBe([]);
});

it('la coordinadora de caja recibe entregas y custodia bóvedas; el cajero no', function () {
    sincronizarPermisos();
    $todos = DB::table('permissions')->pluck('name')->all();

    $coordinadora = CatalogoRolesBase::resolver('coordinador_caja', $todos);
    $cajero = CatalogoRolesBase::resolver('cajero', $todos);

    expect($coordinadora)->toContain('caja.entrega.recibir', 'caja.entrega.rechazar', 'caja.boveda.depositar', 'caja.resguardo.ver')
        ->and($coordinadora)->not->toContain('caja.entrega.registrar')
        ->and($cajero)->toContain('caja.entrega.registrar')
        ->and($cajero)->not->toContain('caja.entrega.recibir')
        ->and(collect($cajero)->filter(fn ($p) => str_starts_with($p, 'caja.boveda.'))->all())->toBe([]);

    // Solo los roles que mueven efectivo tienen caja.efectivo.operar; los administrativos no.
    foreach (['cajero', 'coordinador_caja', 'gestor', 'gestor_volante'] as $rol) {
        expect(CatalogoRolesBase::resolver($rol, $todos))->toContain('caja.efectivo.operar');
    }
    foreach (['mesa_control', 'analista_credito', 'comite', 'contador', 'auditor', 'director', 'tesorero', 'ejecutivo'] as $rol) {
        expect(CatalogoRolesBase::resolver($rol, $todos))->not->toContain('caja.efectivo.operar');
    }
    expect(collect(CatalogoRolesBase::resolver('mesa_control', $todos))->filter(fn ($p) => str_starts_with($p, 'caja.'))->all())->toBe([]);
});

it('todos los roles base (incluidos cliente y gestor) tienen el autoservicio de Comunicaciones', function () {
    sincronizarPermisos();
    $todos = DB::table('permissions')->pluck('name')->all();
    $propios = array_values(array_filter(array_keys(Permisos::definiciones()), fn ($p) => str_ends_with($p, '_propio')));

    expect($propios)->toContain('comunicaciones.dispositivo_push.registrar_propio', 'comunicaciones.notificacion.ver_propio', 'comunicaciones.preferencia.editar_propio');
    foreach (array_keys(CatalogoRolesBase::definiciones()) as $rol) {
        expect(CatalogoRolesBase::resolver($rol, $todos))->toContain(...$propios);
    }
    expect(CatalogoRolesBase::resolver('cliente', $todos))->toContain(...$propios)
        ->and(CatalogoRolesBase::resolver('gestor', $todos))->toContain(...$propios);
});

it('asigna los permisos de Rutas por rol (campo, supervisión, rotaciones, auditoría)', function () {
    sincronizarPermisos();
    $todos = DB::table('permissions')->pluck('name')->all();
    $rol = fn (string $r) => CatalogoRolesBase::resolver($r, $todos);

    $campo = ['rutas.jornada.iniciar', 'rutas.jornada.cerrar', 'rutas.rastreo.registrar', 'rutas.visita.registrar', 'rutas.ruta.ver_propia', 'rutas.jornada.ver_propia'];
    expect($rol('gestor'))->toContain(...$campo)->not->toContain('rutas.ubicacion.ver_equipo', 'rutas.cobertura.crear')
        ->and($rol('gestor_volante'))->toContain(...$campo);

    $supervision = ['rutas.ubicacion.ver_equipo', 'rutas.recorrido.ver', 'rutas.alerta.gestionar', 'rutas.cobertura.crear', 'rutas.cobertura.finalizar', 'rutas.ruta.ver'];
    expect($rol('supervisor'))->toContain(...$supervision)->not->toContain('rutas.cobertura.autorizar', 'rutas.rotacion.crear')
        ->and($rol('gerente_sucursal'))->toContain(...$supervision)->toContain('rutas.cobertura.autorizar', 'rutas.rotacion.crear', 'rutas.rotacion.validar')
        ->and($rol('gerente_sucursal'))->not->toContain('rutas.rotacion.autorizar')
        ->and($rol('gerente_regional'))->toContain('rutas.rotacion.autorizar', 'rutas.rotacion.ejecutar', 'rutas.cobertura.autorizar_entre_sucursales');

    $rutas = array_values(array_filter($todos, fn ($p) => str_starts_with($p, 'rutas.')));
    expect($rol('administrador_empresa'))->toContain(...$rutas);

    $auditor = array_values(array_filter($rol('auditor'), fn ($p) => str_starts_with($p, 'rutas.')));
    expect($auditor)->toContain('rutas.ruta.ver')
        ->and(collect($auditor)->every(fn ($p) => str_ends_with($p, '.ver') || str_ends_with($p, '.exportar')))->toBeTrue();
});

it('todos los roles base tienen el autoservicio de sesiones; solo administración cierra sesiones ajenas', function () {
    sincronizarPermisos();
    $todos = DB::table('permissions')->pluck('name')->all();
    $propias = ['seguridad.sesion.ver_propias', 'seguridad.sesion.cerrar_propias', 'seguridad.sesion.eliminar_propias'];

    foreach (array_keys(CatalogoRolesBase::definiciones()) as $rol) {
        expect(CatalogoRolesBase::resolver($rol, $todos))->toContain(...$propias);
    }

    $admin = CatalogoRolesBase::resolver('administrador_empresa', $todos);
    expect($admin)->toContain('seguridad.sesion.ver_todas', 'seguridad.sesion.cerrar_todas', 'seguridad.sesion.eliminar_todas',
        'seguridad.usuario.dar_de_baja', 'seguridad.usuario.reactivar', 'seguridad.rol.retirar', 'seguridad.asignacion.editar');

    foreach (['director', 'gerente_regional', 'gerente_sucursal', 'supervisor', 'cajero', 'gestor', 'auditor', 'cliente'] as $rol) {
        expect(CatalogoRolesBase::resolver($rol, $todos))->not->toContain('seguridad.sesion.cerrar_todas', 'seguridad.sesion.eliminar_todas', 'seguridad.usuario.dar_de_baja');
    }
});

it('asigna los permisos de Gastos por rol con los nombres exactos del catálogo', function () {
    sincronizarPermisos();
    $todos = DB::table('permissions')->pluck('name')->all();
    $rol = fn (string $r) => CatalogoRolesBase::resolver($r, $todos);
    $gastos = array_keys(App\Dominios\Gastos\Permisos::definiciones());

    // Todos los nombres usados en el mapeo existen en el catálogo de Gastos.
    expect(array_diff([...CatalogoRolesBase::GASTOS_SOLICITANTE, ...CatalogoRolesBase::GASTOS_AUTORIZADOR, ...CatalogoRolesBase::GASTOS_PAGADOR], $gastos))->toBe([]);

    expect($rol('ejecutivo'))->toContain('gastos.gasto.crear', 'gastos.gasto.solicitar', 'gastos.gasto.comprobar', 'gastos.gasto.ver', 'gastos.comprobante.subir')
        ->not->toContain('gastos.gasto.autorizar', 'gastos.gasto.pagar');
    foreach (['gerente_sucursal', 'gerente_regional'] as $g) {
        expect($rol($g))->toContain('gastos.gasto.autorizar', 'gastos.gasto.rechazar', 'gastos.gasto.ver')->not->toContain('gastos.gasto.pagar', 'gastos.catalogo.instalar');
    }
    foreach (['cajero', 'coordinador_caja'] as $c) {
        expect($rol($c))->toContain('gastos.gasto.pagar')->not->toContain('gastos.gasto.autorizar');
    }
    foreach (['contador', 'auditor'] as $c) {
        expect($rol($c))->toContain('gastos.gasto.ver', 'gastos.reporte.ver', 'gastos.reporte.exportar', 'gastos.gasto.exportar')
            ->not->toContain('gastos.gasto.autorizar', 'gastos.gasto.pagar', 'gastos.categoria.crear');
    }
    expect($rol('administrador_empresa'))->toContain(...$gastos);
});

it('asigna los permisos de Riesgos por rol con los nombres exactos del catálogo', function () {
    sincronizarPermisos();
    $todos = DB::table('permissions')->pluck('name')->all();
    $rol = fn (string $r) => CatalogoRolesBase::resolver($r, $todos);
    $riesgos = array_keys(App\Dominios\Riesgos\Permisos::definiciones());

    expect(array_diff(CatalogoRolesBase::RIESGOS_ANALISIS, $riesgos))->toBe([]);
    foreach (['analista_credito', 'mesa_control'] as $r) {
        expect($rol($r))->toContain('riesgos.consulta.solicitar', 'riesgos.consulta.ver', 'riesgos.evaluacion.ejecutar')
            ->not->toContain('riesgos.proveedor.configurar', 'riesgos.politica.publicar', 'riesgos.lista.importar');
    }
    expect($rol('comite'))->toContain('riesgos.consulta.ver', 'riesgos.evaluacion.ver')->not->toContain('riesgos.consulta.solicitar')
        ->and($rol('auditor'))->toContain('riesgos.consulta.ver')->not->toContain('riesgos.proveedor.configurar')
        ->and($rol('administrador_empresa'))->toContain('riesgos.proveedor.configurar', ...$riesgos);
});

it('asigna los permisos de Créditos por rol con los nombres exactos del catálogo', function () {
    sincronizarPermisos();
    $todos = DB::table('permissions')->pluck('name')->all();
    $rol = fn (string $r) => CatalogoRolesBase::resolver($r, $todos);
    $creditos = array_keys(App\Dominios\Creditos\Permisos::definiciones());
    $explicitos = array_filter([...CatalogoRolesBase::CREDITOS_REGIONAL, 'creditos.cliente.consultar'], fn ($p) => ! str_contains($p, '*'));

    expect(array_diff($explicitos, $creditos))->toBe([])
        ->and($rol('cliente'))->toContain('creditos.cliente.consultar')->not->toContain('creditos.credito.ver', 'creditos.cartera.ver');

    foreach (['ejecutivo', 'gestor', 'gestor_volante'] as $r) {
        expect($rol($r))->toContain('creditos.credito.ver', 'creditos.cartera.ver', 'creditos.estado_cuenta.ver', 'creditos.liquidacion.cotizar')
            ->not->toContain('creditos.traspaso.crear', 'creditos.condonacion.solicitar', 'creditos.traspaso.autorizar');
    }
    foreach (['supervisor', 'gerente_sucursal'] as $r) {
        expect($rol($r))->toContain('creditos.traspaso.crear', 'creditos.condonacion.solicitar', 'creditos.liquidacion.cotizar')
            ->not->toContain('creditos.traspaso.autorizar', 'creditos.traspaso.ejecutar', 'creditos.condonacion.autorizar');
    }
    expect($rol('gerente_regional'))->toContain('creditos.traspaso.autorizar', 'creditos.traspaso.ejecutar', 'creditos.condonacion.autorizar');
    foreach (['contador', 'auditor'] as $r) {
        expect($rol($r))->toContain('creditos.credito.ver', 'creditos.movimiento.ver')
            ->not->toContain('creditos.condonacion.autorizar', 'creditos.cargo.registrar', 'creditos.aplicacion.reversar');
    }
    expect($rol('administrador_empresa'))->toContain(...array_values(array_diff($creditos, ['creditos.cliente.consultar'])));
});
