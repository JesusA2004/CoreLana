<?php

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Desembolsos\Datos\DatosDesembolsoCampo;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\RecepcionDesembolsoCampo;
use App\Dominios\Desembolsos\Servicios\ServicioDesembolsoCampo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararDesembolsos($this);
    $this->campo = app(ServicioDesembolsoCampo::class);
});

it('registra la entrega de campo una sola vez por uuid de operación offline (ADR 0006)', function () {
    $s = autorizada($this->c);
    $operacion = (string) Str::uuid7();
    $datos = new DatosDesembolsoCampo($operacion, $s->uuid, $this->c['cajero'], '2026-01-10', '9650.00', metadatos: ['dispositivo' => 'gestor-01']);

    $r1 = $this->campo->registrarDesembolsoCampo($datos);
    $r2 = $this->campo->registrarDesembolsoCampo($datos);

    expect($r1->estado)->toBe('aplicada')->and($r1->repetida)->toBeFalse()->and($r1->desembolsoUuid)->not->toBeNull()
        ->and($r2->repetida)->toBeTrue()->and($r2->desembolsoUuid)->toBe($r1->desembolsoUuid)
        ->and(RecepcionDesembolsoCampo::query()->count())->toBe(1)
        ->and(Desembolso::query()->count())->toBe(1)
        ->and(Desembolso::query()->value('canal'))->toBe('campo')
        ->and(Desembolso::query()->value('uuid_operacion_campo'))->toBe($operacion)
        ->and(creditoDe($s)->estado)->toBe(EstadoCredito::Vigente);
});

it('una entrega que no cuadra se persiste EN REVISIÓN y no se pierde ni ejecuta', function () {
    $s = autorizada($this->c);
    $r = $this->campo->registrarDesembolsoCampo(new DatosDesembolsoCampo((string) Str::uuid7(), $s->uuid, $this->c['cajero'], '2026-01-10', '9000.00'));

    expect($r->estado)->toBe('en_revision')->and($r->observaciones[0]['codigo'])->toBe('monto_distinto')
        ->and(RecepcionDesembolsoCampo::query()->sole()->monto_entregado->__toString())->toBe('9000.00')
        ->and(Desembolso::query()->count())->toBe(0)
        ->and($s->fresh()->estado)->toBe(EstadoSolicitudDesembolso::Autorizada)
        ->and(DB::table('eventos_outbox')->where('tipo', 'desembolsos.entrega_campo_en_revision')->count())->toBe(1);

    // Solicitud inexistente: también se guarda (en revisión).
    $r = $this->campo->registrarDesembolsoCampo(new DatosDesembolsoCampo((string) Str::uuid7(), (string) Str::uuid7(), $this->c['cajero'], '2026-01-10', '100.00'));
    expect($r->estado)->toBe('en_revision')->and($r->observaciones[0]['codigo'])->toBe('solicitud_inexistente');
});

it('una segunda entrega de la misma solicitud por otro canal queda en revisión (posible duplicado)', function () {
    $s = autorizada($this->c);
    $this->campo->registrarDesembolsoCampo(new DatosDesembolsoCampo((string) Str::uuid7(), $s->uuid, $this->c['cajero'], '2026-01-10', '9650.00'));
    $r = $this->campo->registrarDesembolsoCampo(new DatosDesembolsoCampo((string) Str::uuid7(), $s->uuid, $this->c['cajero'], '2026-01-10', '9650.00'));

    expect($r->estado)->toBe('en_revision')->and($r->observaciones[0]['codigo'])->toBe('ya_ejecutada')
        ->and(Desembolso::query()->count())->toBe(1);
});

it('rechaza montos float en la captura de campo', function () {
    expect(fn () => new DatosDesembolsoCampo((string) Str::uuid7(), (string) Str::uuid7(), $this->c['cajero'], '2026-01-10', 9650.0))
        ->toThrow(InvalidArgumentException::class, 'float');
});
