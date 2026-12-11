<?php

use App\Dominios\Organizacion\Enums\EstadoDispositivo;
use App\Dominios\Organizacion\Enums\EstadoOperativoNodo;
use App\Dominios\Organizacion\Permisos;
use App\Dominios\Seguridad\Datos\CadenaAmbito;
use App\Dominios\Seguridad\Enums\EstadoSolicitudAutorizacion;
use App\Dominios\Seguridad\Enums\NivelAmbito;
use App\Dominios\Seguridad\Servicios\CatalogoRolesBase;
use App\Dominios\Seguridad\Servicios\ResolutorAmbito;
use App\Dominios\Seguridad\Servicios\ServicioAutorizacionDual;
use App\Dominios\Seguridad\Servicios\SincronizadorPermisos;

it('cubre por nivel: superior cubre inferior, hermanos no', function () {
    $cadena = new CadenaAmbito(1, regionId: 10, zonaId: 20, sucursalId: 30, nodoId: 40, cajaId: 50);

    expect(ResolutorAmbito::cubre(NivelAmbito::Empresa, null, null, null, null, null, $cadena))->toBeTrue()
        ->and(ResolutorAmbito::cubre(NivelAmbito::Region, 10, null, null, null, null, $cadena))->toBeTrue()
        ->and(ResolutorAmbito::cubre(NivelAmbito::Region, 11, null, null, null, null, $cadena))->toBeFalse()
        ->and(ResolutorAmbito::cubre(NivelAmbito::Zona, null, 20, null, null, null, $cadena))->toBeTrue()
        ->and(ResolutorAmbito::cubre(NivelAmbito::Sucursal, null, null, 31, null, null, $cadena))->toBeFalse()
        ->and(ResolutorAmbito::cubre(NivelAmbito::Nodo, null, null, null, 40, null, $cadena))->toBeTrue()
        ->and(ResolutorAmbito::cubre(NivelAmbito::Caja, null, null, null, null, 50, $cadena))->toBeTrue();

    // Una asignación de nodo NO cubre la sucursal completa.
    $sucursal = new CadenaAmbito(1, sucursalId: 30);
    expect(ResolutorAmbito::cubre(NivelAmbito::Nodo, null, null, null, 40, null, $sucursal))->toBeFalse();
});

it('el hash de carga es canónico (independiente del orden de llaves)', function () {
    $a = ServicioAutorizacionDual::hash(['b' => 1, 'a' => ['y' => '2', 'x' => '1'], 'l' => [3, 1]]);
    $b = ServicioAutorizacionDual::hash(['a' => ['x' => '1', 'y' => '2'], 'l' => [3, 1], 'b' => 1]);
    $c = ServicioAutorizacionDual::hash(['a' => ['x' => '1', 'y' => '2'], 'l' => [1, 3], 'b' => 1]);

    expect($a)->toBe($b)->not->toBe($c)->and(strlen($a))->toBe(64);
});

it('máquinas de estado: transiciones permitidas y terminales', function () {
    expect(EstadoSolicitudAutorizacion::Pendiente->puedeCambiarA(EstadoSolicitudAutorizacion::Aprobada))->toBeTrue()
        ->and(EstadoSolicitudAutorizacion::Rechazada->puedeCambiarA(EstadoSolicitudAutorizacion::Aprobada))->toBeFalse()
        ->and(EstadoSolicitudAutorizacion::Pendiente->puedeCambiarA(EstadoSolicitudAutorizacion::Ejecutada))->toBeFalse()
        ->and(EstadoSolicitudAutorizacion::Ejecutada->transicionesPermitidas())->toBe([])
        ->and(EstadoOperativoNodo::Cerrado->transicionesPermitidas())->toBe([])
        ->and(EstadoOperativoNodo::Suspendido->puedeCambiarA(EstadoOperativoNodo::Activo))->toBeTrue()
        ->and(EstadoDispositivo::Revocado->puedeCambiarA(EstadoDispositivo::Autorizado))->toBeFalse();
});

it('roles base: patrones y exclusiones', function () {
    $permisos = ['caja.sesion.abrir', 'caja.diferencia.autorizar', 'pagos.pago.aplicar', 'pagos.pago.reversar',
        'seguridad.rol.crear', 'seguridad.bitacora.ver', 'creditos.estado_cuenta.ver_propio', 'organizacion.sucursal.ver'];

    expect(CatalogoRolesBase::resolver('cajero', $permisos))->toBe(['caja.sesion.abrir', 'pagos.pago.aplicar'])
        ->and(CatalogoRolesBase::resolver('cliente', $permisos))->toBe(['creditos.estado_cuenta.ver_propio'])
        ->and(CatalogoRolesBase::resolver('administrador_empresa', $permisos))->not->toContain('creditos.estado_cuenta.ver_propio')
        ->and(CatalogoRolesBase::resolver('director', $permisos))->not->toContain('seguridad.rol.crear')
        ->and(CatalogoRolesBase::resolver('inexistente', $permisos))->toBe([]);

    $base = ['superadministrador', 'administrador_empresa', 'director', 'gerente_regional', 'gerente_sucursal', 'supervisor',
        'analista_credito', 'comite', 'ejecutivo', 'cajero', 'coordinador_caja', 'gestor', 'gestor_volante', 'mesa_control', 'tesorero', 'contador', 'auditor', 'cliente'];
    // superadministrador es bandera de plataforma, no rol de empresa.
    expect(array_keys(CatalogoRolesBase::definiciones()))->toEqualCanonicalizing(array_values(array_diff($base, ['superadministrador'])));
});

it('formato de nombre de permiso <dominio>.<recurso>.<accion>', function () {
    expect(preg_match(SincronizadorPermisos::PATRON_NOMBRE, 'pagos.pago.aplicar'))->toBe(1)
        ->and(preg_match(SincronizadorPermisos::PATRON_NOMBRE, 'pagos.aplicar'))->toBe(0)
        ->and(preg_match(SincronizadorPermisos::PATRON_NOMBRE, 'Pagos.pago.aplicar'))->toBe(0)
        ->and(preg_match(SincronizadorPermisos::PATRON_NOMBRE, 'pagos.pago.aplicar.extra'))->toBe(0);
});

it('los catálogos de Organización y Seguridad son válidos y cubren ver/crear/editar/exportar', function () {
    $todos = [...array_keys(Permisos::definiciones()), ...array_keys(App\Dominios\Seguridad\Permisos::definiciones())];

    foreach ($todos as $p) {
        expect(preg_match(SincronizadorPermisos::PATRON_NOMBRE, $p))->toBe(1);
    }

    foreach (['region', 'zona', 'sucursal'] as $r) {
        foreach (['ver', 'crear', 'editar', 'desactivar', 'exportar'] as $a) {
            expect($todos)->toContain("organizacion.{$r}.{$a}");
        }
    }

    expect(count($todos))->toBe(count(array_unique($todos)));
});
