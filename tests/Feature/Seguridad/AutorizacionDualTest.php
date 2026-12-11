<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Seguridad\Acciones\ConfigurarLimiteAutorizacion;
use App\Dominios\Seguridad\Enums\EstadoSolicitudAutorizacion;
use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Servicios\ServicioAutorizacionDual;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->empresa = Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($this->empresa->id);
    $this->s1 = Sucursal::factory()->create();
    $this->s2 = Sucursal::factory()->create();
    $this->amb = new AmbitoOperacion($this->empresa->id, sucursalId: $this->s1->id);
    asegurarPermisos(['desembolsos.desembolso.autorizar'], ['por_monto' => true, 'dual' => true]);

    $this->solicitante = usuarioConPermisos($this->empresa, ['desembolsos.desembolso.autorizar'], $this->s1);
    $this->aprobador1 = usuarioConPermisos($this->empresa, ['desembolsos.desembolso.autorizar'], $this->s1);
    $this->aprobador2 = usuarioConPermisos($this->empresa, ['desembolsos.desembolso.autorizar']);
    $this->ajeno = usuarioConPermisos($this->empresa, ['desembolsos.desembolso.autorizar'], $this->s2);

    foreach ([$this->aprobador1, $this->aprobador2, $this->ajeno] as $u) {
        app(ConfigurarLimiteAutorizacion::class)->ejecutar('desembolsos.desembolso.autorizar', BigDecimal::of('100000.00'), usuario: $u);
    }

    $this->servicio = app(ServicioAutorizacionDual::class);
    $this->carga = ['credito' => 'abc', 'monto' => '50000.00', 'cuenta' => ['banco' => '002', 'clabe' => '0123']];
    $this->solicitud = $this->servicio->solicitar($this->solicitante, 'desembolsos.desembolso.autorizar', $this->carga, $this->amb, BigDecimal::of('50000.00'), aprobacionesRequeridas: 2);
});

it('requiere N aprobaciones de personas distintas con permiso, ámbito y límite', function () {
    expect($this->solicitud->estado)->toBe(EstadoSolicitudAutorizacion::Pendiente);

    $s = $this->servicio->aprobar($this->solicitud, $this->aprobador1, 'ok');
    expect($s->estado)->toBe(EstadoSolicitudAutorizacion::Pendiente)->and($s->aprobaciones_obtenidas)->toBe(1);

    // El mismo aprobador no cuenta dos veces.
    expect(fn () => $this->servicio->aprobar($this->solicitud, $this->aprobador1))->toThrow(AutorizacionDenegada::class);

    $s = $this->servicio->aprobar($this->solicitud, $this->aprobador2);
    expect($s->estado)->toBe(EstadoSolicitudAutorizacion::Aprobada)
        ->and(DB::table('eventos_outbox')->where('tipo', 'seguridad.solicitud_autorizacion_aprobada')->count())->toBe(1);
});

it('el solicitante no puede aprobar su propia solicitud', function () {
    app(ConfigurarLimiteAutorizacion::class)->ejecutar('desembolsos.desembolso.autorizar', BigDecimal::of('100000.00'), usuario: $this->solicitante);

    $this->servicio->aprobar($this->solicitud, $this->solicitante);
})->throws(AutorizacionDenegada::class, 'Segregación');

it('un aprobador fuera del ámbito o sin límite suficiente no puede aprobar', function () {
    expect(fn () => $this->servicio->aprobar($this->solicitud, $this->ajeno))->toThrow(AutorizacionDenegada::class);

    $corto = usuarioConPermisos($this->empresa, ['desembolsos.desembolso.autorizar'], $this->s1);
    app(ConfigurarLimiteAutorizacion::class)->ejecutar('desembolsos.desembolso.autorizar', BigDecimal::of('49999.99'), usuario: $corto);

    expect(fn () => $this->servicio->aprobar($this->solicitud, $corto))->toThrow(AutorizacionDenegada::class)
        ->and($this->solicitud->fresh()?->aprobaciones_obtenidas)->toBe(0);
});

it('un rechazo cierra la solicitud', function () {
    $s = $this->servicio->rechazar($this->solicitud, $this->aprobador1, 'Documentación incompleta');

    expect($s->estado)->toBe(EstadoSolicitudAutorizacion::Rechazada)
        ->and(fn () => $this->servicio->aprobar($this->solicitud, $this->aprobador2))->toThrow(AutorizacionDenegada::class);
});

it('expira si no se resuelve a tiempo', function () {
    $this->travel(25)->hours();

    expect(fn () => $this->servicio->aprobar($this->solicitud, $this->aprobador1))->toThrow(AutorizacionDenegada::class)
        ->and($this->solicitud->fresh()?->estado)->toBe(EstadoSolicitudAutorizacion::Expirada);
});

it('solo se ejecuta una vez y con la misma carga aprobada', function () {
    $this->servicio->aprobar($this->solicitud, $this->aprobador1);
    $this->servicio->aprobar($this->solicitud, $this->aprobador2);

    $alterada = $this->carga;
    $alterada['monto'] = '90000.00';

    expect(fn () => DB::transaction(fn () => $this->servicio->consumir($this->solicitud, $alterada)))->toThrow(AutorizacionDenegada::class);

    // El orden de llaves no altera el hash (carga canónica).
    $reordenada = ['monto' => '50000.00', 'cuenta' => ['clabe' => '0123', 'banco' => '002'], 'credito' => 'abc'];
    $s = DB::transaction(fn () => $this->servicio->consumir($this->solicitud, $reordenada));

    expect($s->estado)->toBe(EstadoSolicitudAutorizacion::Ejecutada)
        ->and(fn () => DB::transaction(fn () => $this->servicio->consumir($this->solicitud, $this->carga)))->toThrow(AutorizacionDenegada::class);
});

it('las aprobaciones son inmutables', function () {
    $this->servicio->aprobar($this->solicitud, $this->aprobador1);

    DB::table('aprobaciones_autorizacion')->update(['comentario' => 'editado']);
})->throws(QueryException::class);

it('quien no tiene el permiso no puede solicitar', function () {
    $nadie = User::factory()->create();
    asignarAmbito($nadie, $this->empresa);

    $this->servicio->solicitar($nadie, 'desembolsos.desembolso.autorizar', ['x' => 1], $this->amb);
})->throws(AutorizacionDenegada::class);
