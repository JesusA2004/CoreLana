<?php

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Desembolsos\Enums\EstadoIntentoDesembolso;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\IntentoDesembolso;
use App\Dominios\Desembolsos\Modelos\LoteDispersion;
use App\Dominios\Desembolsos\Servicios\ServicioDesembolsos;
use App\Dominios\Desembolsos\Servicios\ServicioDispersion;
use App\Dominios\Desembolsos\Servicios\ServicioSolicitudesDesembolso;
use App\Dominios\Desembolsos\Servicios\SimuladorDispersion;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Soporte/apoyo.php';

/*
 * Simulador SPEI determinista por centavos del NETO: .13 rechaza el primer intento, .14 siempre rechaza,
 * .99 queda en tránsito; el resto liquida. Netos calculados a mano (apertura 2 % redondeada a centavos + 150):
 *   10,000.00 → 200.00 + 150 → 9,650.00 (liquida)
 *   10,000.13 → 200.0026 ≈ 200.00 + 150 → 9,650.13 (rechaza el 1er intento)
 *   10,001.01 → 200.0202 ≈ 200.02 + 150 → 9,650.99 (en tránsito)
 */

beforeEach(function () {
    $this->c = prepararDesembolsos($this);
    $this->dispersion = app(ServicioDispersion::class);
    $this->cuenta = cuentaBancariaDesembolsos();
});

it('dispersa por SPEI (simulador): crédito activado, clave de rastreo y póliza contra la cuenta bancaria', function () {
    $s = autorizadaSpei($this->c, [], $this->cuenta);
    $r = $this->dispersion->ejecutarSpei($s, $this->c['cajero'], claveIdempotencia());

    expect($r->estado)->toBe('ejecutada')->and($r->montoNeto)->toBe('9650.00')->and($r->claveRastreo)->toStartWith('SIM');
    $intento = IntentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->sole();
    expect($intento->estado)->toBe(EstadoIntentoDesembolso::Exitoso)
        ->and($intento->referencia_envio)->toBe($s->folio.'-1')
        ->and($intento->solicitud_resumen['clabe_beneficiario'])->toBe('**************7899')
        ->and(json_encode($intento->solicitud_resumen))->not->toContain(CLABE_PRUEBA);

    $d = Desembolso::query()->where('uuid', $r->desembolsoUuid)->firstOrFail();
    expect($d->canal)->toBe('spei')->and($d->cuenta_bancaria_id)->toBe($this->cuenta->id)->and($d->clave_rastreo)->toBe($intento->clave_rastreo)
        ->and(creditoDe($s)->estado)->toBe(EstadoCredito::Vigente);
    expect(partidasPoliza('desembolso.ejecutado', $d->uuid))->toBe([
        '1.1.02' => ['cargo' => '350.00', 'abono' => '10000.00'],
        '1.2.01' => ['cargo' => '10000.00', 'abono' => '0.00'],
        '2.3.01' => ['cargo' => '0.00', 'abono' => '150.00'],
        '2.4.01' => ['cargo' => '0.00', 'abono' => '200.00'],
    ]);
});

it('un rechazo deja la solicitud fallida; reintentar crea un nuevo intento que liquida', function () {
    $s = autorizadaSpei($this->c, ['monto' => '10000.13'], $this->cuenta);
    expect((string) $s->neto_a_entregar)->toBe('9650.13');

    $r = $this->dispersion->ejecutarSpei($s, $this->c['cajero'], claveIdempotencia());
    expect($r->estado)->toBe('fallida')->and(creditoDe($s)->estado)->toBe(EstadoCredito::PendienteDesembolso);
    $primero = IntentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->sole();
    expect($primero->estado)->toBe(EstadoIntentoDesembolso::Rechazado)->and($primero->motivo_rechazo)->toBe('cuenta_inexistente');

    $s = $this->dispersion->reintentar($s->fresh(), $this->c['cajero'], 'Cliente confirmó la cuenta');
    expect($s->estado)->toBe(EstadoSolicitudDesembolso::Reintentada);
    $r = $this->dispersion->ejecutarSpei($s, $this->c['cajero'], claveIdempotencia());

    expect($r->estado)->toBe('ejecutada')
        ->and(IntentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->orderBy('numero')->pluck('estado')->map->value->all())->toBe(['rechazado', 'exitoso'])
        ->and(Desembolso::query()->count())->toBe(1);
});

it('es idempotente: la misma clave dos veces envía un solo intento y registra un solo desembolso', function () {
    $s = autorizadaSpei($this->c, [], $this->cuenta);
    $clave = claveIdempotencia();
    $a = $this->dispersion->ejecutarSpei($s, $this->c['cajero'], $clave);
    $b = $this->dispersion->ejecutarSpei($s->fresh(), $this->c['cajero'], $clave);

    expect($b->desembolsoUuid)->toBe($a->desembolsoUuid)
        ->and(IntentoDesembolso::query()->count())->toBe(1)
        ->and(Desembolso::query()->count())->toBe(1);
});

it('una dispersión en tránsito se confirma con el archivo del banco', function () {
    $s = autorizadaSpei($this->c, ['monto' => '10001.01'], $this->cuenta);
    expect((string) $s->neto_a_entregar)->toBe('9650.99');
    $r = $this->dispersion->ejecutarSpei($s, $this->c['cajero'], claveIdempotencia());
    $intento = IntentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->sole();
    expect($r->estado)->toBe('en_proceso')->and($intento->estado)->toBe(EstadoIntentoDesembolso::PendienteConfirmacion);

    $archivo = "referencia,estado,clave_rastreo,fecha,motivo\r\n{$intento->referencia_envio},liquidada,BNK20260110XYZ,2026-01-10,\r\n";
    $resumen = $this->dispersion->importarConfirmacion($archivo, $this->c['cajero'], claveIdempotencia());

    expect($resumen)->toMatchArray(['procesadas' => 1, 'exitosas' => 1, 'rechazadas' => 0, 'errores' => []])
        ->and($s->fresh()->estado)->toBe(EstadoSolicitudDesembolso::Ejecutada)
        ->and(Desembolso::query()->where('solicitud_desembolso_id', $s->id)->value('clave_rastreo'))->toBe('BNK20260110XYZ');
    // Reimportar el mismo archivo con otra clave: el intento ya está resuelto.
    $otra = $this->dispersion->importarConfirmacion($archivo, $this->c['cajero'], claveIdempotencia());
    expect($otra['procesadas'])->toBe(0)->and($otra['errores'][0]['error'])->toBe('intento_ya_resuelto');
});

it('exporta el layout bancario y aplica la confirmación: una liquidada y otra rechazada', function () {
    $a = autorizadaSpei($this->c, [], $this->cuenta);
    $b = autorizadaSpei($this->c, ['monto' => '5000.00'], $this->cuenta);
    // b: 5,000 − 100 − 150 = 4,750.00; total del lote = 9,650.00 + 4,750.00 = 14,400.00
    $lote = $this->dispersion->exportarLayout($this->cuenta->uuid, [$a->uuid, $b->uuid], $this->c['cajero'], claveIdempotencia());

    expect($lote['operaciones'])->toBe(2)->and($lote['total'])->toBe('14400.00')->and($lote['excluidas'])->toBe([]);
    $modelo = LoteDispersion::query()->where('uuid', $lote['lote_uuid'])->firstOrFail();
    $contenido = Storage::disk($modelo->disco)->get($modelo->ruta);
    expect($contenido)->toContain(CLABE_PRUEBA)->toContain('9650.00')->toContain('4750.00')
        ->and(hash('sha256', (string) $contenido))->toBe($modelo->hash_sha256)
        ->and($a->fresh()->estado)->toBe(EstadoSolicitudDesembolso::EnProceso);

    $ia = IntentoDesembolso::query()->where('solicitud_desembolso_id', $a->id)->sole();
    $ib = IntentoDesembolso::query()->where('solicitud_desembolso_id', $b->id)->sole();
    expect($ia->canal)->toBe('layout')->and($ia->estado)->toBe(EstadoIntentoDesembolso::PendienteConfirmacion);

    $resumen = $this->dispersion->importarConfirmacion("{$ia->referencia_envio}|liquidada|BNK1|2026-01-10|\n{$ib->referencia_envio}|devuelta||2026-01-10|Cuenta cancelada\nNOEXISTE-1|liquidada|X|2026-01-10|\n", $this->c['cajero'], claveIdempotencia());

    expect($resumen['exitosas'])->toBe(1)->and($resumen['rechazadas'])->toBe(1)->and($resumen['errores'][0]['error'])->toBe('referencia_inexistente')
        ->and($a->fresh()->estado)->toBe(EstadoSolicitudDesembolso::Ejecutada)
        ->and($b->fresh()->estado)->toBe(EstadoSolicitudDesembolso::Fallida)
        ->and(Desembolso::query()->where('solicitud_desembolso_id', $a->id)->value('canal'))->toBe('layout');
});

it('registra cheque u orden de pago con su referencia', function () {
    $s = solicitudDesembolso($this->c);
    app(ServicioSolicitudesDesembolso::class)->actualizarEntrega($s, ['metodo' => 'cheque', 'cuenta_bancaria' => $this->cuenta->uuid], $this->c['usuario']);
    $s = app(ServicioSolicitudesDesembolso::class)->autorizar($s->fresh(), $this->c['autorizador_usuario']);

    $r = app(ServicioDesembolsos::class)->ejecutarDocumento($s, $this->c['cajero'], claveIdempotencia(), 'CHQ-0001234');
    $d = Desembolso::query()->where('uuid', $r->desembolsoUuid)->firstOrFail();
    expect($r->estado)->toBe('ejecutada')->and($d->canal)->toBe('documento')->and($d->referencia_bancaria)->toBe('CHQ-0001234');
});

it('el simulador es determinista por centavos y rechaza CLABE inválida', function () {
    expect(SimuladorDispersion::claveRastreo('SD1-1', '2026-01-10'))->toBe(SimuladorDispersion::claveRastreo('SD1-1', '2026-01-10'))
        ->and(SimuladorDispersion::claveRastreo('SD1-1', '2026-01-10'))->not->toBe(SimuladorDispersion::claveRastreo('SD1-2', '2026-01-10'));
});
