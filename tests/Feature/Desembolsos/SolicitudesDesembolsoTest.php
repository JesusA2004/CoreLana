<?php

use App\Dominios\Desembolsos\Datos\DatosDescuentoManual;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Enums\TipoDescuento;
use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Dominios\Desembolsos\Modelos\AutorizacionDesembolso;
use App\Dominios\Desembolsos\Modelos\DescuentoDesembolso;
use App\Dominios\Desembolsos\Modelos\HistorialEstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Servicios\ServicioSolicitudesDesembolso;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Personas\Acciones\GestionarBloqueos;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Personas\Modelos\Persona;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararDesembolsos($this);
    $this->servicio = app(ServicioSolicitudesDesembolso::class);
});

it('crea la solicitud desde el evento de Originación con descuentos y neto exactos (cálculo a mano)', function () {
    $s = solicitudDesembolso($this->c);

    // 10,000.00 − (200.00 apertura 2 % + 150.00 seguro fijo) = 9,650.00
    expect($s->estado)->toBe(EstadoSolicitudDesembolso::Pendiente)
        ->and((string) $s->monto_credito)->toBe('10000.00')
        ->and((string) $s->total_descuentos)->toBe('350.00')
        ->and((string) $s->neto_a_entregar)->toBe('9650.00')
        ->and($s->origen)->toBe('evento');

    $descuentos = DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->orderBy('id')->get();
    expect($descuentos->map(fn ($d) => [$d->codigo, $d->tipo->value, (string) $d->monto, (string) $d->total, $d->categoria_lendus, $d->cuenta_contable])->all())->toBe([
        ['APERTURA', 'comision', '200.00', '200.00', 'apertura', '2.4.01'],
        ['SEGVIDA', 'seguro', '150.00', '150.00', 'seguro', '2.3.01'],
    ]);

    // Idempotente: repetir el evento no duplica.
    solicitudDesembolsoRepetida($this->c, $s);
    expect(SolicitudDesembolso::query()->count())->toBe(1)
        ->and(DB::table('eventos_outbox')->where('tipo', 'desembolsos.solicitud_creada')->count())->toBe(1);
});

it('agrega garantía líquida y otros descuentos, rechaza neto negativo y montos float', function () {
    $s = solicitudDesembolso($this->c);
    $this->servicio->agregarDescuento($s, new DatosDescuentoManual(TipoDescuento::GarantiaLiquida, '1000.00'), $this->c['usuario']);
    $s->refresh();
    // 9,650.00 − 1,000.00 = 8,650.00
    expect((string) $s->total_descuentos)->toBe('1350.00')->and((string) $s->neto_a_entregar)->toBe('8650.00');

    expect(fn () => $this->servicio->agregarDescuento($s, new DatosDescuentoManual(TipoDescuento::Otro, '8650.01'), $this->c['usuario']))
        ->toThrow(ErrorDesembolso::class, 'superan el monto');
    expect(fn () => new DatosDescuentoManual(TipoDescuento::Otro, 10.5))->toThrow(ErrorDesembolso::class, 'float');
    expect(fn () => new DatosDescuentoManual(TipoDescuento::Otro, '10.555'))->toThrow(ErrorDesembolso::class);
    expect(fn () => new DatosDescuentoManual(TipoDescuento::Comision, '10.00'))->toThrow(ErrorDesembolso::class);
    expect((string) $s->fresh()->neto_a_entregar)->toBe('8650.00');
});

it('refuerza en PostgreSQL neto = monto − descuentos ≥ 0 y la suma de descuentos', function () {
    $s = solicitudDesembolso($this->c);
    $error = function (callable $f): string {
        try {
            DB::transaction($f);
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return '';
    };

    expect($error(fn () => DB::update('UPDATE solicitudes_desembolso SET neto_a_entregar = 9000 WHERE id = ?', [$s->id])))->toContain('check')
        ->and($error(fn () => DB::update('UPDATE solicitudes_desembolso SET total_descuentos = 10350, neto_a_entregar = -350 WHERE id = ?', [$s->id])))->toContain('check')
        // Trigger diferido (se valida al COMMIT): en la prueba se fuerza con SET CONSTRAINTS IMMEDIATE.
        ->and($error(function () use ($s) {
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            DB::update('UPDATE solicitudes_desembolso SET total_descuentos = 400, neto_a_entregar = 9600 WHERE id = ?', [$s->id]);
        }))->toContain('descuadrados')
        ->and($error(fn () => DB::delete('DELETE FROM solicitudes_desembolso WHERE id = ?', [$s->id])))->not->toBe('')
        ->and($error(fn () => DB::update('UPDATE descuentos_desembolso SET monto = 1 WHERE solicitud_desembolso_id = ?', [$s->id])))->toContain('no se modifican');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    expect((string) $s->fresh()->neto_a_entregar)->toBe('9650.00');
});

it('autoriza con límite por monto y segregación: quien originó no autoriza', function () {
    $s = solicitudDesembolso($this->c);
    // El solicitante es el promotor de las condiciones aprobadas (capturista).
    expect($s->solicitada_por)->toBe($this->c['usuario']->id);
    expect(fn () => $this->servicio->autorizar($s, $this->c['usuario']))->toThrow(ErrorDesembolso::class, 'Segregación');

    $this->c['autorizador']->limites[$this->c['autorizador_usuario']->id] = '9999.99';
    expect(fn () => $this->servicio->autorizar($s, $this->c['autorizador_usuario']))->toThrow(AuthorizationException::class);
    expect($s->fresh()->estado)->toBe(EstadoSolicitudDesembolso::Pendiente);

    $this->c['autorizador']->limites[$this->c['autorizador_usuario']->id] = '10000.00';
    $s = $this->servicio->autorizar($s, $this->c['autorizador_usuario'], 'Expediente completo');
    expect($s->estado)->toBe(EstadoSolicitudDesembolso::Autorizada)
        ->and($s->autorizada_por)->toBe($this->c['autorizador_usuario']->id)
        ->and(AutorizacionDesembolso::query()->where('solicitud_desembolso_id', $s->id)->count())->toBe(1);
    // Una vez autorizada no se editan descuentos (trigger + servicio).
    expect(fn () => $this->servicio->agregarDescuento($s, new DatosDescuentoManual(TipoDescuento::Otro, '1.00'), $this->c['usuario']))->toThrow(ErrorDesembolso::class);
});

it('exige autorización dual desde el umbral configurado, con dos personas distintas', function () {
    DB::table('configuraciones')->insert(['empresa_id' => $this->c['empresa']->id, 'clave' => 'desembolsos.autorizacion_dual_desde', 'tipo' => 'decimal', 'valor' => json_encode('5000.00'), 'created_at' => now(), 'updated_at' => now()]);
    $s = solicitudDesembolso($this->c);

    $s = $this->servicio->autorizar($s, $this->c['autorizador_usuario']);
    expect($s->estado)->toBe(EstadoSolicitudDesembolso::Pendiente)->and($s->aprobaciones_requeridas)->toBe(2);
    expect(fn () => $this->servicio->autorizar($s, $this->c['autorizador_usuario']))->toThrow(ErrorDesembolso::class, 'personas distintas');

    $s = $this->servicio->autorizar($s, $this->c['cajero']);
    expect($s->estado)->toBe(EstadoSolicitudDesembolso::Autorizada)
        ->and(AutorizacionDesembolso::query()->where('solicitud_desembolso_id', $s->id)->pluck('nivel')->all())->toBe([1, 2]);
});

it('rechaza autorizar a una persona bloqueada y deja el rechazo registrado', function () {
    $s = solicitudDesembolso($this->c);
    app(GestionarBloqueos::class)->bloquear(Persona::query()->findOrFail($s->persona_id), TipoBloqueo::Fraude, 'Documentación apócrifa', autorizadoPor: $this->c['usuario']->id);

    expect(fn () => $this->servicio->autorizar($s, $this->c['autorizador_usuario']))->toThrow(ErrorDesembolso::class, 'bloqueo vigente');

    $registro = HistorialEstadoSolicitudDesembolso::query()->where('solicitud_desembolso_id', $s->id)->where('evento', 'rechazo_bloqueo')->firstOrFail();
    expect($registro->datos['momento'])->toBe('autorizacion')
        ->and($s->fresh()->estado)->toBe(EstadoSolicitudDesembolso::Pendiente)
        ->and(DB::table('eventos_outbox')->where('tipo', 'desembolsos.rechazado_por_bloqueo')->count())->toBe(1);
});

it('valida la CLABE con dígito de control y la guarda cifrada, con hash y enmascarada', function () {
    $s = solicitudDesembolso($this->c);
    $cuenta = cuentaBancariaDesembolsos();
    expect(fn () => $this->servicio->actualizarEntrega($s, ['metodo' => 'transferencia_spei', 'clabe' => '012180001234567890', 'cuenta_bancaria' => $cuenta->uuid], $this->c['usuario']))
        ->toThrow(ErrorDesembolso::class, 'CLABE');

    $s = $this->servicio->actualizarEntrega($s, ['metodo' => 'transferencia_spei', 'clabe' => CLABE_PRUEBA, 'cuenta_bancaria' => $cuenta->uuid], $this->c['usuario']);
    $crudo = DB::table('solicitudes_desembolso')->where('id', $s->id)->first();
    expect($crudo->beneficiario_clabe_cifrada)->not->toContain(CLABE_PRUEBA)
        ->and($crudo->beneficiario_clabe_ultimos4)->toBe('7899')
        ->and($crudo->beneficiario_banco_clave)->toBe('012')
        ->and($s->clabeEnmascarada())->toBe('**************7899')
        ->and($s->beneficiario_clabe_cifrada)->toBe(CLABE_PRUEBA);
});

it('cancela con motivo y la solicitud cancelada queda congelada', function () {
    $s = solicitudDesembolso($this->c);
    $s = $this->servicio->cancelar($s, $this->c['usuario'], 'Cliente desistió del crédito');
    expect($s->estado)->toBe(EstadoSolicitudDesembolso::Cancelada);
    expect(fn () => $this->servicio->autorizar($s, $this->c['autorizador_usuario']))->toThrow(ErrorDesembolso::class);
    expect(fn () => DB::transaction(fn () => DB::update("UPDATE solicitudes_desembolso SET referencia = 'x' WHERE id = ?", [$s->id])))->toThrow(Exception::class, 'estado final');
});

function solicitudDesembolsoRepetida(array $c, SolicitudDesembolso $s): void
{
    app(ServicioSolicitudesDesembolso::class)->crearDesdeSolicitudCredito(SolicitudCredito::query()->findOrFail($s->solicitud_credito_id)->uuid);
}
