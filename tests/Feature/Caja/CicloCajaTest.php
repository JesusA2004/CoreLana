<?php

use App\Dominios\Caja\Datos\DatosCierreSesion;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

/*
 * Ciclo estricto por caja: apertura → cierre → apertura → cierre. Reforzado por el trigger de
 * cajas (ultimo_evento_ciclo / sesion_vigente_id) y por numero_ciclo único y consecutivo.
 */
beforeEach(function () {
    $this->empresa = E::empresa();
    E::autorizador();
    $this->caja = E::caja(['fondo_fijo' => '0.00']);
    $this->cajero = User::factory()->create();
});

function cajaCodigoError(Closure $operacion): string
{
    try {
        $operacion();
    } catch (ErrorCaja $e) {
        return $e->codigo.'/'.$e->estado;
    }

    throw new RuntimeException('Se esperaba ErrorCaja');
}

it('abrir → cerrar → abrir → cerrar funciona con numero_ciclo consecutivo', function () {
    $s1 = E::abrir($this->caja, $this->cajero);
    expect($this->caja->fresh()->ultimo_evento_ciclo)->toBe('apertura')
        ->and($this->caja->fresh()->sesion_vigente_id)->toBe($s1->id);
    E::cerrar($s1, $this->cajero, '0.00');
    expect($this->caja->fresh()->ultimo_evento_ciclo)->toBe('cierre');

    $s2 = E::abrir($this->caja, $this->cajero);
    E::movimiento($s2, $this->cajero, TipoMovimientoCaja::IngresoPago, '80.00');
    E::cerrar($s2, $this->cajero, '80.00');
    $s3 = E::abrir($this->caja, $this->cajero);

    expect(SesionCaja::query()->where('caja_id', $this->caja->id)->orderBy('id')->pluck('numero_ciclo')->all())->toBe([1, 2, 3])
        ->and($this->caja->fresh()->ultimo_numero_ciclo)->toBe(3)
        ->and($s3->estado)->toBe(EstadoSesionCaja::Abierta);
});

it('rechaza abrir sobre abrir y cerrar sobre cerrar (servicio y trigger)', function () {
    $s1 = E::abrir($this->caja, $this->cajero);
    expect(cajaCodigoError(fn () => E::abrir($this->caja, $this->cajero)))->toBe('caja.sesion_ya_abierta/409');

    E::cerrar($s1, $this->cajero, '0.00');
    expect(cajaCodigoError(fn () => E::cerrar($s1, $this->cajero, '0.00')))->toBe('caja.sesion_ya_cerrada/409');

    // Una sesión cerrada nunca se reabre ni se vuelve a cerrar en la base.
    expect(E::errorBd(fn () => DB::table('sesiones_caja')->where('id', $s1->id)->update(['estado' => 'abierta'])))->toContain('cerrada');
    // Trigger: un segundo evento de cierre (caja ya cerrada) se rechaza.
    expect(E::errorBd(fn () => DB::table('cajas')->where('id', $this->caja->id)->update(['ultimo_evento_ciclo' => 'cierre', 'ultimo_numero_ciclo' => 2])))->toContain('cierre sobre cierre');
    // Trigger: numero_ciclo con hueco.
    expect(E::errorBd(fn () => DB::table('sesiones_caja')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'caja_id' => $this->caja->id, 'folio' => 'X-9', 'numero_ciclo' => 5,
        'usuario_id' => $this->cajero->id, 'estado' => 'abierta', 'exclusiva_usuario' => false, 'fecha_operativa' => now()->toDateString(),
        'moneda' => 'MXN', 'fondo_esperado' => '0', 'fondo_contado' => '0', 'abierta_en' => now(), 'created_at' => now(), 'updated_at' => now(),
    ])))->toContain('ciclo');
});

it('no abre mientras la sesión anterior está pendiente de entrega', function () {
    [, $coordinadora] = E::boveda();
    $s1 = E::abrir($this->caja, $this->cajero);
    E::movimiento($s1, $this->cajero, TipoMovimientoCaja::IngresoPago, '50.00');
    E::cerrar($s1, $this->cajero, '50.00', null, $coordinadora, recibir: false);

    expect(cajaCodigoError(fn () => E::abrir($this->caja, $this->cajero)))->toBe('caja.sesion_anterior_sin_cerrar/409')
        ->and(cajaCodigoError(fn () => app(ServicioSesionesCaja::class)->cerrar($s1->uuid, new DatosCierreSesion($this->cajero, E::conteoDe('50.00'), coordinadora: $coordinadora))))
        ->toBe('caja.sesion_ya_cerrada/409');
});

it('una cancelación cuenta como evento de cierre', function () {
    $s1 = E::abrir($this->caja, $this->cajero);
    app(ServicioSesionesCaja::class)->cancelar($s1->uuid, $this->cajero, 'Apertura por error');
    expect($this->caja->fresh()->ultimo_evento_ciclo)->toBe('cierre')
        ->and(E::abrir($this->caja, $this->cajero)->numero_ciclo)->toBe(2);
});
