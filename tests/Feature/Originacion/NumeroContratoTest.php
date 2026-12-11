<?php

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Acciones\GenerarContrato;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\Contrato;
use App\Dominios\Originacion\Servicios\NumeroContrato;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->ctx = prepararOriginacion($this);
    $this->ctx['empresa']->forceFill(['zona_horaria' => 'America/Mexico_City'])->save();
});

function numeroContrato(Sucursal $s, Frecuencia $f, string $fecha, $producto = null): string
{
    return DB::transaction(fn () => app(NumeroContrato::class)->siguiente($s, $f, $producto, CarbonImmutable::parse($fecha)));
}

it('arma el número con prefijo, año, letra de frecuencia y consecutivo secuencial independiente', function () {
    $ori = $this->ctx['sucursal'];
    $cor = Sucursal::factory()->create(['prefijo_contrato' => 'COR']);

    expect(numeroContrato($ori, Frecuencia::Semanal, '2026-03-01 12:00:00'))->toBe('ORI26S0001')
        ->and(numeroContrato($ori, Frecuencia::Semanal, '2026-03-02 12:00:00'))->toBe('ORI26S0002')
        ->and(numeroContrato($ori, Frecuencia::Mensual, '2026-03-02 12:00:00'))->toBe('ORI26M0001')
        ->and(numeroContrato($cor, Frecuencia::Semanal, '2026-03-02 12:00:00'))->toBe('COR26S0001')
        ->and(numeroContrato($ori, Frecuencia::Catorcenal, '2026-03-02'))->toBe('ORI26C0001')
        ->and(numeroContrato($ori, Frecuencia::Quincenal, '2026-03-02'))->toBe('ORI26Q0001')
        ->and(numeroContrato($ori, Frecuencia::Diaria, '2026-03-02'))->toBe('ORI26D0001')
        ->and(numeroContrato($ori, Frecuencia::Semanal, '2026-03-03 12:00:00'))->toBe('ORI26S0003');
});

it('el año es el de la zona horaria de la empresa y al cambiar de año reinicia', function () {
    $ori = $this->ctx['sucursal'];
    numeroContrato($ori, Frecuencia::Semanal, '2026-06-01 12:00:00');
    // 2027-01-01 03:00 UTC = 2026-12-31 21:00 en Ciudad de México → sigue 26.
    expect(numeroContrato($ori, Frecuencia::Semanal, '2027-01-01 03:00:00+00:00'))->toBe('ORI26S0002')
        ->and(numeroContrato($ori, Frecuencia::Semanal, '2027-01-01 12:00:00+00:00'))->toBe('ORI27S0001');
});

it('crece a 5 dígitos después de 9999 y no repite números', function () {
    $ori = $this->ctx['sucursal'];
    numeroContrato($ori, Frecuencia::Semanal, '2026-03-01 12:00:00');
    DB::table('secuencias_folios')->where('serie', 'contrato')->where('ambito', "{$ori->id}:26:S")->update(['ultimo_valor' => 9998]);
    expect(numeroContrato($ori, Frecuencia::Semanal, '2026-03-01 12:00:00'))->toBe('ORI26S9999')
        ->and(numeroContrato($ori, Frecuencia::Semanal, '2026-03-01 12:00:00'))->toBe('ORI26S10000');

    $numeros = [];
    for ($i = 0; $i < 40; $i++) {
        $numeros[] = numeroContrato($ori, Frecuencia::Mensual, '2026-03-01 12:00:00');
    }
    expect(array_unique($numeros))->toHaveCount(40)->and(end($numeros))->toBe('ORI26M0040');
});

it('permite letra fija por producto vía configuración', function () {
    [$producto] = productoOriginacion($this->ctx['usuario']);
    config(['originacion.numero_contrato.letra_por_producto' => [$producto->clave => 'U']]);
    expect(numeroContrato($this->ctx['sucursal'], Frecuencia::Mensual, '2026-03-01', $producto))->toBe('ORI26U0001');
});

it('sin prefijo de contrato en la sucursal la formalización falla con 422 y no genera nada', function () {
    $c = $this->ctx;
    $sin = Sucursal::factory()->create(['prefijo_contrato' => null]);
    [$producto] = productoOriginacion($c['usuario']);
    $s = capturar(clienteOriginacion($sin), $producto, $sin, $c['usuario']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    aprobarConNuevo($s, $c['empresa']);

    try {
        app(GenerarContrato::class)->ejecutar($s, $c['usuario']);
        $this->fail('Debió fallar');
    } catch (ErrorOriginacion $e) {
        expect($e->codigo)->toBe('sucursal_sin_prefijo_contrato')->and($e->estadoHttp)->toBe(422);
    }
    expect($s->fresh()->estado)->toBe(EstadoSolicitud::Aprobada)->and(Contrato::query()->count())->toBe(0);

    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/generar_contrato", [], claveIdem())
        ->assertUnprocessable()->assertJsonPath('codigo', 'sucursal_sin_prefijo_contrato');
});

it('busca contratos por número exacto y por prefijo; la BD rechaza formatos inválidos y duplicados', function () {
    $c = $this->ctx;
    [$producto] = productoOriginacion($c['usuario']);
    $s = capturar(clienteOriginacion($c['sucursal']), $producto, $c['sucursal'], $c['usuario']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    aprobarConNuevo($s, $c['empresa']);
    $contrato = app(GenerarContrato::class)->ejecutar($s, $c['usuario']);
    expect($contrato->numero_contrato)->toBe('ORI26M0001');

    $this->getJson('/api/v1/originacion/contratos?numero_contrato=ORI26M0001')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.numero_contrato', 'ORI26M0001');
    $this->getJson('/api/v1/originacion/contratos?numero_contrato=ori26&prefijo=1')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/originacion/contratos?numero_contrato=ORI26')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/originacion/solicitudes?numero_contrato=ORI26M')->assertOk()->assertJsonCount(1, 'data');

    $fila = (array) DB::table('contratos')->where('id', $contrato->id)->first();
    unset($fila['id']);
    foreach (['ORI26M0001' => 'duplicado', 'ORI2M0001' => 'formato', 'ori26M0002' => 'minúsculas', 'ORI26M001' => '3 dígitos'] as $numero => $caso) {
        $copia = ['uuid' => (string) Str::uuid(), 'numero_contrato' => $numero, 'estado' => 'cancelado', 'cancelado_en' => now()] + $fila;
        expect(fn () => DB::transaction(fn () => DB::table('contratos')->insert($copia)))->toThrow(QueryException::class);
    }
});
