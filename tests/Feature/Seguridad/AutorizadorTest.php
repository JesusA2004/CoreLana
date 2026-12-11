<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Dominios\Seguridad\Acciones\BloquearUsuario;
use App\Dominios\Seguridad\Acciones\ConfigurarLimiteAutorizacion;
use App\Dominios\Seguridad\Acciones\CrearDelegacion;
use App\Dominios\Seguridad\Acciones\RevocarAsignacion;
use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Modelos\AsignacionOrganizacional;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->empresa = Empresa::factory()->create();
    $this->otra = Empresa::factory()->create();

    enEmpresa($this->empresa, function () {
        $this->r1 = Region::factory()->create();
        $this->r2 = Region::factory()->create();
        $this->z1 = Zona::factory()->create(['region_id' => $this->r1->id]);
        $this->s1 = Sucursal::factory()->enZona($this->z1)->create();
        $this->s2 = Sucursal::factory()->create(['region_id' => $this->r2->id]);
        $this->s3 = Sucursal::factory()->create(); // cuelga directo de la empresa
        $this->n1 = NodoOperativo::factory()->enSucursal($this->s1)->create();
    });

    $this->sOtra = enEmpresa($this->otra, fn () => Sucursal::factory()->create());

    $this->autorizador = app(Autorizador::class);
    $this->ctx = app(ContextoEmpresa::class);
    $this->ctx->establecer($this->empresa->id);
    $this->amb = fn (array $ids = []) => new AmbitoOperacion($this->empresa->id, ...$ids);
});

it('niega sin permiso y permite con permiso en la empresa', function () {
    $sin = User::factory()->create();
    asignarAmbito($sin, $this->empresa);
    asegurarPermisos(['caja.sesion.abrir']);

    $con = usuarioConPermisos($this->empresa, ['caja.sesion.abrir']);

    expect($this->autorizador->puede($sin, 'caja.sesion.abrir'))->toBeFalse()
        ->and($this->autorizador->puede($con, 'caja.sesion.abrir'))->toBeTrue()
        ->and($this->autorizador->puede($con, 'caja.sesion.cerrar'))->toBeFalse();
});

it('niega permisos inexistentes aunque el usuario tenga todo', function () {
    $u = usuarioConPermisos($this->empresa, ['caja.sesion.abrir']);

    expect(fn () => $this->autorizador->verificar($u, 'caja.sesion.inventado'))
        ->toThrow(AutorizacionDenegada::class);
});

it('un usuario de sucursal no opera en otra sucursal y sí en sus nodos', function () {
    $u = usuarioConPermisos($this->empresa, ['caja.sesion.abrir'], $this->s1);

    expect($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s1->id])))->toBeTrue()
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['nodoId' => $this->n1->id])))->toBeTrue()
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s2->id])))->toBeFalse()
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', AmbitoOperacion::empresa($this->empresa->id)))->toBeFalse();

    try {
        $this->autorizador->verificar($u, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s2->id]));
        $this->fail('Debió negar');
    } catch (AutorizacionDenegada $e) {
        expect($e->motivo)->toBe('fuera_de_ambito');
    }
});

it('un usuario regional cubre las sucursales de su región (directas y por zona)', function () {
    $u = usuarioConPermisos($this->empresa, ['caja.sesion.abrir'], $this->r1);

    expect($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s1->id])))->toBeTrue()
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['nodoId' => $this->n1->id])))->toBeTrue()
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['zonaId' => $this->z1->id])))->toBeTrue()
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s2->id])))->toBeFalse()
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s3->id])))->toBeFalse();
});

it('una asignación de empresa cubre todo y de zona solo su zona', function () {
    $empresa = usuarioConPermisos($this->empresa, ['caja.sesion.abrir']);
    $zona = usuarioConPermisos($this->empresa, ['caja.sesion.abrir'], $this->z1);

    foreach ([$this->s1, $this->s2, $this->s3] as $s) {
        expect($this->autorizador->puede($empresa, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $s->id])))->toBeTrue();
    }

    expect($this->autorizador->puede($zona, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s1->id])))->toBeTrue()
        ->and($this->autorizador->puede($zona, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s3->id])))->toBeFalse()
        ->and($this->autorizador->puede($zona, 'caja.sesion.abrir', ($this->amb)(['regionId' => $this->r1->id])))->toBeFalse();
});

it('una asignación de nodo cubre su caja pero no el resto de la sucursal', function () {
    $u = usuarioConPermisos($this->empresa, ['caja.sesion.abrir'], $this->n1);

    expect($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['nodoId' => $this->n1->id])))->toBeTrue()
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s1->id])))->toBeFalse();
});

it('el rol de cada asignación aplica solo en su ámbito', function () {
    $u = User::factory()->create();
    usuarioConPermisos($this->empresa, ['caja.sesion.abrir'], $this->s1, $u);
    usuarioConPermisos($this->empresa, ['creditos.credito.ver'], $this->s2, $u);

    expect($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s1->id])))->toBeTrue()
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s2->id])))->toBeFalse()
        ->and($this->autorizador->puede($u, 'creditos.credito.ver', ($this->amb)(['sucursalId' => $this->s2->id])))->toBeTrue()
        ->and($this->autorizador->puede($u, 'creditos.credito.ver', ($this->amb)(['sucursalId' => $this->s1->id])))->toBeFalse();
});

it('niega ámbitos inconsistentes o de otra empresa', function () {
    $u = usuarioConPermisos($this->empresa, ['caja.sesion.abrir']);

    // Sucursal de otra empresa usada con la empresa propia.
    expect($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->sOtra->id])))->toBeFalse()
        // Nodo que no pertenece a la sucursal indicada.
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s2->id, 'nodoId' => $this->n1->id])))->toBeFalse()
        // Ámbito de otra empresa mientras el contexto es la empresa propia.
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', new AmbitoOperacion($this->otra->id, sucursalId: $this->sOtra->id)))->toBeFalse();
});

it('el usuario de la empresa A no tiene permisos en la empresa B', function () {
    $u = usuarioConPermisos($this->empresa, ['caja.sesion.abrir']);

    $this->ctx->establecer($this->otra->id);

    expect($this->autorizador->puede($u, 'caja.sesion.abrir'))->toBeFalse()
        ->and($this->autorizador->puede($u, 'caja.sesion.abrir', AmbitoOperacion::empresa($this->otra->id)))->toBeFalse();
});

it('aplica límites por monto (usuario prevalece sobre rol)', function () {
    asegurarPermisos(['pagos.pago.condonar'], ['por_monto' => true]);
    $u = usuarioConPermisos($this->empresa, ['pagos.pago.condonar'], $this->s1);
    $rol = Rol::query()->findOrFail(AsignacionOrganizacional::query()->where('usuario_id', $u->id)->value('role_id'));
    $amb = ($this->amb)(['sucursalId' => $this->s1->id]);

    // Sin límite configurado un permiso por monto se niega cuando se envía monto.
    expect($this->autorizador->puede($u, 'pagos.pago.condonar', $amb, BigDecimal::of('1.00')))->toBeFalse();

    app(ConfigurarLimiteAutorizacion::class)->ejecutar('pagos.pago.condonar', BigDecimal::of('5000.00'), rol: $rol);

    expect($this->autorizador->puede($u, 'pagos.pago.condonar', $amb, BigDecimal::of('5000.00')))->toBeTrue()
        ->and($this->autorizador->puede($u, 'pagos.pago.condonar', $amb, BigDecimal::of('5000.01')))->toBeFalse();

    app(ConfigurarLimiteAutorizacion::class)->ejecutar('pagos.pago.condonar', BigDecimal::of('100.00'), usuario: $u);

    expect($this->autorizador->puede($u, 'pagos.pago.condonar', $amb, BigDecimal::of('100.00')))->toBeTrue()
        ->and($this->autorizador->puede($u, 'pagos.pago.condonar', $amb, BigDecimal::of('100.01')))->toBeFalse();

    try {
        $this->autorizador->verificar($u, 'pagos.pago.condonar', $amb, BigDecimal::of('999'));
    } catch (AutorizacionDenegada $e) {
        expect($e->motivo)->toBe('monto_excede_limite');
    }
});

it('la segregación impide aprobar lo propio', function () {
    $u = usuarioConPermisos($this->empresa, ['creditos.credito.aprobar']);
    $otro = usuarioConPermisos($this->empresa, ['creditos.credito.aprobar']);

    expect(fn () => $this->autorizador->verificarAprobacion($u, $u->id, 'creditos.credito.aprobar'))
        ->toThrow(AutorizacionDenegada::class, 'Segregación');

    $this->autorizador->verificarAprobacion($otro, $u->id, 'creditos.credito.aprobar');
    expect(true)->toBeTrue();
});

it('un usuario bloqueado no puede nada y sus tokens se revocan', function () {
    $u = usuarioConPermisos($this->empresa, ['caja.sesion.abrir']);
    tokenApi($u, $this->empresa);
    expect($u->tokens()->count())->toBe(1);

    app(BloquearUsuario::class)->ejecutar($u, 'Baja de colaborador');

    expect($this->autorizador->puede($u, 'caja.sesion.abrir'))->toBeFalse()
        ->and($u->tokens()->count())->toBe(0);
});

it('asignaciones vencidas o revocadas no otorgan acceso', function () {
    $u = usuarioConPermisos($this->empresa, ['caja.sesion.abrir'], $this->s1);
    $asignacion = AsignacionOrganizacional::query()->where('usuario_id', $u->id)->firstOrFail();

    app(RevocarAsignacion::class)->ejecutar($asignacion);
    expect($this->autorizador->puede($u, 'caja.sesion.abrir'))->toBeFalse();

    $v = usuarioConPermisos($this->empresa, ['caja.sesion.abrir'], $this->s1);
    DB::table('asignaciones_organizacionales')->where('usuario_id', $v->id)->update(['vigente_desde' => now()->subDays(10), 'vigente_hasta' => now()->subDay()]);
    expect($this->autorizador->puede($v, 'caja.sesion.abrir'))->toBeFalse();
});

it('las delegaciones otorgan permisos del delegante dentro de su ámbito y expiran', function () {
    $jefe = usuarioConPermisos($this->empresa, ['creditos.credito.aprobar', 'seguridad.delegacion.crear'], $this->s1);
    $suplente = User::factory()->create();
    asignarAmbito($suplente, $this->empresa, $this->s2);
    $amb1 = ($this->amb)(['sucursalId' => $this->s1->id]);
    $amb2 = ($this->amb)(['sucursalId' => $this->s2->id]);

    expect($this->autorizador->puede($suplente, 'creditos.credito.aprobar', $amb1))->toBeFalse();

    $delegacion = app(CrearDelegacion::class)->ejecutar($jefe, $suplente, ['creditos.credito.aprobar'], now()->subMinute(), now()->addDay(), 'Vacaciones');

    expect($this->autorizador->puede($suplente, 'creditos.credito.aprobar', $amb1))->toBeTrue()
        ->and($this->autorizador->puede($suplente, 'creditos.credito.aprobar', $amb2))->toBeFalse()
        // El delegado no puede aprobar lo que solicitó el propio delegante (segregación por delegación).
        ->and(fn () => $this->autorizador->verificarAprobacion($suplente, $jefe->id, 'creditos.credito.aprobar', $amb1))->toThrow(AutorizacionDenegada::class);

    $this->travel(2)->days();

    expect($this->autorizador->puede($suplente, 'creditos.credito.aprobar', $amb1))->toBeFalse();
    expect($delegacion->fresh()?->revocada_en)->toBeNull();
});

it('no se pueden delegar permisos que el delegante no tiene', function () {
    $jefe = usuarioConPermisos($this->empresa, ['seguridad.delegacion.crear']);
    $otro = User::factory()->create();
    asegurarPermisos(['creditos.credito.aprobar']);

    app(CrearDelegacion::class)->ejecutar($jefe, $otro, ['creditos.credito.aprobar'], now(), now()->addDay(), 'x');
})->throws(AuthorizationException::class);

it('el superadministrador pasa y queda auditado; no evade la segregación', function () {
    $sa = User::factory()->create();
    DB::table('users')->where('id', $sa->id)->update(['es_superadministrador' => true]);
    $sa->refresh();
    asegurarPermisos(['caja.sesion.abrir']);

    $this->autorizador->verificar($sa, 'caja.sesion.abrir', ($this->amb)(['sucursalId' => $this->s1->id]));

    expect(DB::table('bitacoras_auditoria')->where('accion', 'seguridad.superadministrador.autorizacion')->where('recurso_id', $sa->id)->count())->toBe(1)
        ->and(fn () => $this->autorizador->verificarAprobacion($sa, $sa->id, 'caja.sesion.abrir'))->toThrow(AutorizacionDenegada::class);
});

it('alcance() resume las unidades cubiertas para filtrar listados', function () {
    $u = User::factory()->create();
    usuarioConPermisos($this->empresa, ['organizacion.sucursal.ver'], $this->r1, $u);
    usuarioConPermisos($this->empresa, ['organizacion.sucursal.ver'], $this->s3, $u);

    $alcance = app(AutorizadorCoreLana::class)->alcance($u, 'organizacion.sucursal.ver');

    expect($alcance->total)->toBeFalse()
        ->and($alcance->regiones)->toBe([$this->r1->id])
        ->and($alcance->sucursales)->toBe([$this->s3->id]);
});
