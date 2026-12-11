<?php

use App\Dominios\Gastos\Datos\DatosGasto;
use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Modelos\AutorizacionGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Gastos\Modelos\HistorialEstadoGasto;
use App\Dominios\Gastos\Permisos;
use App\Dominios\Gastos\Servicios\ServicioGastos;
use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Seguridad\Acciones\ConfigurarLimiteAutorizacion;
use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Gastos\Soporte\EscenarioGastos as E;

/*
| Flujo de autorización con el Autorizador REAL de Seguridad: permisos por ámbito, niveles por
| límite de monto, segregación (nadie autoriza lo propio) y autorización dual.
*/

beforeEach(function () {
    $this->empresa = E::empresa();
    sincronizarPermisos();
    $this->sucursal = E::sucursal();
    $this->otraSucursal = E::sucursal();
    $this->servicio = app(ServicioGastos::class);

    $this->solicitante = usuarioConPermisos($this->empresa, [Permisos::GASTO_CREAR, Permisos::GASTO_SOLICITAR, Permisos::GASTO_AUTORIZAR, Permisos::GASTO_EDITAR, Permisos::GASTO_CANCELAR], $this->sucursal);
    $this->gerente = usuarioConPermisos($this->empresa, [Permisos::GASTO_AUTORIZAR, Permisos::GASTO_RECHAZAR], $this->sucursal);
    $this->director = usuarioConPermisos($this->empresa, [Permisos::GASTO_AUTORIZAR, Permisos::GASTO_RECHAZAR]);

    $limites = app(ConfigurarLimiteAutorizacion::class);
    $limites->ejecutar(Permisos::GASTO_AUTORIZAR, BigDecimal::of('5000.00'), usuario: $this->gerente);
    $limites->ejecutar(Permisos::GASTO_AUTORIZAR, BigDecimal::of('100000.00'), usuario: $this->director);
    $limites->ejecutar(Permisos::GASTO_AUTORIZAR, BigDecimal::of('100000.00'), usuario: $this->solicitante);
});

it('calcula total = subtotal + IVA y PostgreSQL rechaza un total incongruente', function () {
    $gasto = E::gasto($this->solicitante, $this->sucursal, '1000.00', '160.00');

    expect((string) $gasto->total)->toBe('1160.00')
        ->and((string) $gasto->monto_empresa)->toBe('1160.00')
        ->and($gasto->folio)->toStartWith('G-')
        ->and($gasto->estado)->toBe(EstadoGasto::Borrador);

    expect(E::errorBd(fn () => DB::update('UPDATE gastos SET total = 1000 WHERE id = ?', [$gasto->id])))->toContain('gastos_montos_chk')
        ->and(E::errorBd(fn () => DB::update('UPDATE gastos SET monto_empleado = 10 WHERE id = ?', [$gasto->id])))->toContain('gastos_reparto_chk');
});

it('rechaza montos float en el DTO', function () {
    expect(fn () => E::gasto($this->solicitante, $this->sucursal, '100.005'))->toThrow(InvalidArgumentException::class, '2 decimales');
    expect(fn () => new DatosGasto($this->sucursal->id, 1, 'x', 100.5, null, '2026-12-01', MedioPagoGasto::EfectivoCaja))
        ->toThrow(InvalidArgumentException::class, 'float');
});

it('autoriza dentro del límite del gerente y exige al director por encima (niveles por monto)', function () {
    $chico = E::gasto($this->solicitante, $this->sucursal, '4000.00');
    $grande = E::gasto($this->solicitante, $this->sucursal, '8000.00');
    $this->servicio->solicitar($chico, $this->solicitante);
    $this->servicio->solicitar($grande, $this->solicitante);

    $this->servicio->autorizar($chico, $this->gerente, 'ok');
    expect($chico->fresh()->estado)->toBe(EstadoGasto::Autorizado)
        ->and($chico->fresh()->autorizado_por)->toBe($this->gerente->id);

    try {
        $this->servicio->autorizar($grande, $this->gerente);
        $this->fail('Debió exceder el límite');
    } catch (AutorizacionDenegada $e) {
        expect($e->motivo)->toBe('monto_excede_limite');
    }
    expect($grande->fresh()->estado)->toBe(EstadoGasto::Solicitado);

    $this->servicio->autorizar($grande, $this->director);
    expect($grande->fresh()->estado)->toBe(EstadoGasto::Autorizado);
});

it('aplica segregación: nadie autoriza su propio gasto (servicio y trigger de BD)', function () {
    $gasto = E::gasto($this->solicitante, $this->sucursal, '100.00');
    $this->servicio->solicitar($gasto, $this->solicitante);

    expect(fn () => $this->servicio->autorizar($gasto, $this->solicitante))->toThrow(ErrorGasto::class, 'Segregación');

    expect(E::errorBd(fn () => DB::table('autorizaciones_gasto')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'gasto_id' => $gasto->id, 'usuario_id' => $this->solicitante->id,
        'decision' => 'aprobado', 'nivel' => 1, 'monto' => '100.00',
    ])))->toContain('segregación')
        ->and(E::errorBd(fn () => DB::update('UPDATE gastos SET autorizado_por = solicitado_por WHERE id = ?', [$gasto->id])))->toContain('gastos_segregacion_chk');
});

it('exige autorización dual por categoría: dos personas distintas', function () {
    E::categoria('combustible')->forceFill(['autorizacion_dual_desde' => '3000.00'])->save();
    $gasto = E::gasto($this->solicitante, $this->sucursal, '3500.00');
    $this->servicio->solicitar($gasto, $this->solicitante);
    expect($gasto->fresh()->aprobaciones_requeridas)->toBe(2);

    $this->servicio->autorizar($gasto, $this->gerente);
    expect($gasto->fresh()->estado)->toBe(EstadoGasto::Solicitado);
    expect(fn () => $this->servicio->autorizar($gasto, $this->gerente))->toThrow(ErrorGasto::class, 'personas distintas');

    $this->servicio->autorizar($gasto, $this->director);
    expect($gasto->fresh()->estado)->toBe(EstadoGasto::Autorizado)
        ->and(AutorizacionGasto::query()->where('gasto_id', $gasto->id)->pluck('nivel')->all())->toBe([1, 2]);
});

it('exige autorización dual cuando la política de Seguridad lo configura para la empresa', function () {
    app(ServicioConfiguracion::class)->establecer($this->empresa->id, 'seguridad.dual.'.Permisos::GASTO_AUTORIZAR, TipoConfiguracion::Booleano, true);
    $gasto = E::gasto($this->solicitante, $this->sucursal, '50.00');
    $this->servicio->solicitar($gasto, $this->solicitante);

    expect($gasto->fresh()->aprobaciones_requeridas)->toBe(2);
});

it('autoriza automáticamente bajo el umbral de la categoría', function () {
    E::categoria('papeleria')->forceFill(['requiere_autorizacion_desde' => '500.00'])->save();
    $gasto = E::gasto($this->solicitante, $this->sucursal, '120.00', categoria: 'papeleria');
    $this->servicio->solicitar($gasto, $this->solicitante);

    expect($gasto->fresh()->estado)->toBe(EstadoGasto::Autorizado)
        ->and($gasto->fresh()->aprobaciones_requeridas)->toBe(0)
        ->and(HistorialEstadoGasto::query()->where('gasto_id', $gasto->id)->pluck('estado_nuevo')->all())->toBe(['borrador', 'autorizado']);
});

it('niega por ámbito: un gerente de otra sucursal no autoriza y nadie sin permiso crea', function () {
    $ajeno = usuarioConPermisos($this->empresa, [Permisos::GASTO_AUTORIZAR], $this->otraSucursal);
    app(ConfigurarLimiteAutorizacion::class)->ejecutar(Permisos::GASTO_AUTORIZAR, BigDecimal::of('9000.00'), usuario: $ajeno);
    $gasto = E::gasto($this->solicitante, $this->sucursal, '100.00');
    $this->servicio->solicitar($gasto, $this->solicitante);

    try {
        $this->servicio->autorizar($gasto, $ajeno);
        $this->fail('Debió negarse por ámbito');
    } catch (AutorizacionDenegada $e) {
        expect($e->motivo)->toBe('fuera_de_ambito');
    }

    $sinPermiso = usuarioConPermisos($this->empresa, [Permisos::GASTO_VER], $this->sucursal);
    expect(fn () => E::gasto($sinPermiso, $this->sucursal, '10.00'))->toThrow(AutorizacionDenegada::class);
});

it('rechaza y cancela con motivo; los estados definitivos no admiten más cambios', function () {
    $g1 = E::gasto($this->solicitante, $this->sucursal, '100.00');
    $this->servicio->solicitar($g1, $this->solicitante);
    $this->servicio->rechazar($g1, $this->gerente, 'Sin justificación');
    expect($g1->fresh()->estado)->toBe(EstadoGasto::Rechazado)
        ->and($g1->fresh()->motivo_cierre)->toBe('Sin justificación');
    expect(fn () => $this->servicio->cancelar($g1, $this->solicitante, 'x'))->toThrow(ErrorGasto::class);

    $g2 = E::gasto($this->solicitante, $this->sucursal, '100.00');
    $this->servicio->cancelar($g2, $this->solicitante, 'Duplicado');
    expect($g2->fresh()->estado)->toBe(EstadoGasto::Cancelado);

    // Garantía final en BD: transición inválida y edición de importes fuera de borrador.
    expect(E::errorBd(fn () => DB::update("UPDATE gastos SET estado = 'pagado' WHERE id = ?", [$g2->id])))->toContain('no permitida');
    $g3 = E::gasto($this->solicitante, $this->sucursal, '100.00');
    $this->servicio->solicitar($g3, $this->solicitante);
    expect(E::errorBd(fn () => DB::update('UPDATE gastos SET subtotal = 50, total = 50, monto_empresa = 50 WHERE id = ?', [$g3->id])))->toContain('solo cambian en borrador')
        ->and(E::errorBd(fn () => DB::update("UPDATE gastos SET estado = 'pagado' WHERE id = ?", [$g3->id])))->toContain('transición');
});

it('aísla por empresa: los gastos de otra empresa no son visibles', function () {
    $gasto = E::gasto($this->solicitante, $this->sucursal, '100.00');
    $otra = E::empresa();

    expect(Gasto::query()->where('uuid', $gasto->uuid)->exists())->toBeFalse();
    enEmpresa($this->empresa, fn () => expect(Gasto::query()->where('uuid', $gasto->uuid)->exists())->toBeTrue());
    expect($otra->id)->not->toBe($this->empresa->id);
});

it('hace inmutables historial y autorizaciones', function () {
    $gasto = E::gasto($this->solicitante, $this->sucursal, '100.00');
    $this->servicio->solicitar($gasto, $this->solicitante);
    $this->servicio->autorizar($gasto, $this->gerente);

    expect(E::errorBd(fn () => DB::update("UPDATE historial_estados_gasto SET motivo = 'x' WHERE gasto_id = ?", [$gasto->id])))->toContain('inmutable')
        ->and(E::errorBd(fn () => DB::delete('DELETE FROM autorizaciones_gasto WHERE gasto_id = ?', [$gasto->id])))->toContain('inmutable');
    expect(User::query()->find($gasto->fresh()->autorizado_por)?->id)->toBe($this->gerente->id);
});
