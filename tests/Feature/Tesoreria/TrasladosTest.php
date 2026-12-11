<?php

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Tesoreria\Enums\TipoTraslado;
use App\Dominios\Tesoreria\Modelos\ConfiguracionTesoreria;
use App\Dominios\Tesoreria\Modelos\Fondeo;
use App\Dominios\Tesoreria\Modelos\HistorialTraslado;
use App\Dominios\Tesoreria\Permisos;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    [$this->empresa, $this->solicitante, $this->autorizador] = prepararTesoreria($this);
    $this->aprobador = User::factory()->create();
    $this->aprobador2 = User::factory()->create();
    $this->receptor = User::factory()->create();
    $this->sucursal = Sucursal::factory()->create();
    $this->origen = cuentaPrueba(['alias' => 'Tesorería']);
    $this->concentradora = cuentaPrueba(['alias' => 'Concentradora'], CLABE_BBVA, '012');
});

function como(User $u): void
{
    Sanctum::actingAs($u);
}

function cuerpoFondeo(array $extra = []): array
{
    return array_merge([
        'cuenta_origen' => test()->origen->uuid,
        'destino_tipo' => 'sucursal',
        'sucursal' => test()->sucursal->uuid,
        'monto' => '25000.00',
        'medio' => 'efectivo',
        'concepto' => 'Fondeo para desembolsos',
    ], $extra);
}

function accionTraslado(string $recurso, string $uuid, string $accion, string $clave, array $cuerpo = [])
{
    return test()->postJson("/api/v1/tesoreria/{$recurso}/{$uuid}/{$accion}", $cuerpo, ['Idempotency-Key' => $clave]);
}

function eventosOutbox(): array
{
    return DB::table('eventos_outbox')->where('tipo', 'like', 'tesoreria.%')->orderBy('id')->pluck('tipo')->all();
}

it('recorre la máquina de estados del fondeo con eventos, historial y segregación', function () {
    $uuid = $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(), ['Idempotency-Key' => 'f-1'])
        ->assertCreated()->assertJsonPath('data.estado', 'solicitado')->assertJsonPath('data.folio', 'FON-00000001')->json('data.uuid');

    // Transición inválida: no se envía sin autorizar.
    accionTraslado('fondeos', $uuid, 'enviar', 'f-env-0')->assertStatus(409)->assertJsonPath('codigo', 'tesoreria.transicion_invalida');
    // Segregación: quien solicita no autoriza.
    accionTraslado('fondeos', $uuid, 'autorizar', 'f-aut-0')->assertForbidden();

    como($this->aprobador);
    accionTraslado('fondeos', $uuid, 'autorizar', 'f-aut-1')->assertOk()->assertJsonPath('data.estado', 'autorizado');
    accionTraslado('fondeos', $uuid, 'enviar', 'f-env-1', ['referencia' => 'GUIA-123', 'evidencia' => ['folio' => 'TV-1']])
        ->assertOk()->assertJsonPath('data.estado', 'enviado')->assertJsonPath('data.evidencia.envio.folio', 'TV-1');
    // Quien envía no confirma la recepción.
    accionTraslado('fondeos', $uuid, 'confirmar-recepcion', 'f-rec-0')->assertForbidden()->assertJsonPath('codigo', 'tesoreria.segregacion');

    como($this->receptor);
    accionTraslado('fondeos', $uuid, 'confirmar-recepcion', 'f-rec-1')->assertOk()->assertJsonPath('data.estado', 'recibido');
    accionTraslado('fondeos', $uuid, 'cancelar', 'f-can-1', ['motivo' => 'tarde'])->assertStatus(409);

    $fondeo = Fondeo::query()->where('uuid', $uuid)->firstOrFail();
    expect(eventosOutbox())->toContain('tesoreria.fondeo_solicitado', 'tesoreria.fondeo_autorizado', 'tesoreria.fondeo_enviado', 'tesoreria.fondeo_recibido')
        ->and(HistorialTraslado::query()->where('traslado_id', $fondeo->id)->pluck('accion')->all())->toBe(['solicitar', 'autorizar', 'enviar', 'confirmar_recepcion'])
        ->and($fondeo->enviado_por)->toBe($this->aprobador->id)
        ->and($fondeo->recibido_por)->toBe($this->receptor->id);

    $carga = json_decode((string) DB::table('eventos_outbox')->where('tipo', 'tesoreria.fondeo_enviado')->value('carga'), true);
    expect($carga['uuid'])->toBe($uuid)->and($carga['monto'])->toBe('25000.00')->and($carga['destino_sucursal_uuid'])->toBe($this->sucursal->uuid);

    // La BD también refuerza la segregación y el historial es inmutable.
    expect(fn () => DB::table('fondeos')->where('id', $fondeo->id)->update(['recibido_por' => $this->aprobador->id]))->toThrow(QueryException::class)
        ->and(fn () => DB::table('historial_traslados_tesoreria')->where('traslado_id', $fondeo->id)->delete())->toThrow(QueryException::class);
});

it('exige autorización dual de dos personas distintas desde el umbral', function () {
    ConfiguracionTesoreria::query()->create(['umbral_dual_fondeo' => '50000.00']);
    $uuid = $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(['monto' => '80000.00']), ['Idempotency-Key' => 'd-1'])
        ->assertCreated()->assertJsonPath('data.requiere_dual', true)->json('data.uuid');

    como($this->aprobador);
    accionTraslado('fondeos', $uuid, 'autorizar', 'd-a1')->assertOk()->assertJsonPath('data.estado', 'solicitado')->assertJsonPath('data.autorizaciones', 1);
    accionTraslado('fondeos', $uuid, 'autorizar', 'd-a2')->assertForbidden()->assertJsonPath('codigo', 'tesoreria.autorizacion_dual');
    accionTraslado('fondeos', $uuid, 'enviar', 'd-e0')->assertStatus(409);

    como($this->aprobador2);
    accionTraslado('fondeos', $uuid, 'autorizar', 'd-a3')->assertOk()->assertJsonPath('data.estado', 'autorizado')->assertJsonPath('data.autorizaciones', 2);

    // Debajo del umbral basta una autorización.
    como($this->solicitante);
    $chico = $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(['monto' => '49999.99']), ['Idempotency-Key' => 'd-2'])->assertJsonPath('data.requiere_dual', false)->json('data.uuid');
    como($this->aprobador);
    accionTraslado('fondeos', $chico, 'autorizar', 'd-a4')->assertJsonPath('data.estado', 'autorizado');

    // La BD impide autorizar un fondeo dual con una sola persona.
    $f = Fondeo::query()->where('uuid', $uuid)->firstOrFail();
    expect(fn () => DB::table('fondeos')->where('id', $f->id)->update(['primer_autorizador_id' => $f->autorizado_por]))->toThrow(QueryException::class);
});

it('es idempotente ante doble envío y rechaza reutilizar la clave con otro contenido', function () {
    $a = $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(), ['Idempotency-Key' => 'dup-1'])->assertCreated();
    $b = $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(), ['Idempotency-Key' => 'dup-1'])->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    expect($b->json('data.uuid'))->toBe($a->json('data.uuid'))->and(Fondeo::query()->count())->toBe(1);
    $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(['monto' => '1.00']), ['Idempotency-Key' => 'dup-1'])->assertStatus(409);
    $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo())->assertStatus(428);

    como($this->aprobador);
    accionTraslado('fondeos', $a->json('data.uuid'), 'autorizar', 'aut-dup')->assertOk();
    accionTraslado('fondeos', $a->json('data.uuid'), 'autorizar', 'aut-dup')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    expect(HistorialTraslado::query()->where('accion', 'autorizar')->count())->toBe(1);
});

it('rechaza montos float, negativos o con más de 2 decimales', function () {
    $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(['monto' => 1500.5]), ['Idempotency-Key' => 'fl-1'])->assertUnprocessable();
    $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(['monto' => '-10.00']), ['Idempotency-Key' => 'fl-2'])->assertUnprocessable();
    $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(['monto' => '10.005']), ['Idempotency-Key' => 'fl-3'])->assertUnprocessable();

    expect(Fondeo::query()->count())->toBe(0);
});

it('niega la operación sin permiso y verifica el permiso con monto', function () {
    $this->autorizador->denegados = [Permisos::traslado(TipoTraslado::Fondeo, 'solicitar')];
    $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(), ['Idempotency-Key' => 'p-1'])->assertForbidden();
    expect(Fondeo::query()->count())->toBe(0);

    $this->autorizador->denegados = [];
    $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(), ['Idempotency-Key' => 'p-2'])->assertCreated();
    expect($this->autorizador->verificados)->toContain(['tesoreria.fondeo.solicitar', $this->solicitante->id, '25000.00']);
});

it('contabiliza en la misma transacción cuando hay regla y deja evento pendiente cuando no', function () {
    // Sin catálogo/regla: el envío procede y queda tesoreria.contabilizacion_pendiente (nunca se omite en silencio).
    $uuid = $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(), ['Idempotency-Key' => 'c-1'])->json('data.uuid');
    como($this->aprobador);
    accionTraslado('fondeos', $uuid, 'autorizar', 'c-a1');
    accionTraslado('fondeos', $uuid, 'enviar', 'c-e1')->assertOk();
    $pendiente = json_decode((string) DB::table('eventos_outbox')->where('tipo', 'tesoreria.contabilizacion_pendiente')->value('carga'), true);
    expect($pendiente['evento_contable']['tipo'])->toBe('tesoreria.fondeo_enviado')
        ->and($pendiente['evento_contable']['importes'])->toBe(['importe' => '25000.00']);

    // Con catálogo y reglas (instaladas por la prueba, como lo haría Contabilidad).
    app(InstalarCatalogoBase::class)->ejecutar();
    $cuenta = fn (string $c) => CuentaContable::query()->where('codigo', $c)->firstOrFail();
    $regla = ReglaContabilizacion::query()->create(['evento' => 'tesoreria.fondeo_enviado', 'tipo_poliza' => TipoPoliza::Egreso, 'descripcion' => 'Fondeo enviado', 'vigente_desde' => '2000-01-01', 'activa' => true]);
    LineaReglaContabilizacion::query()->create(['empresa_id' => $this->empresa->id, 'regla_id' => $regla->id, 'concepto' => 'importe', 'cuenta_cargo_id' => $cuenta('1.1.03')->id, 'variable_abono' => 'banco_origen', 'orden' => 0]);
    $regla2 = ReglaContabilizacion::query()->create(['evento' => 'tesoreria.fondeo_recibido', 'tipo_poliza' => TipoPoliza::Diario, 'descripcion' => 'Fondeo recibido', 'vigente_desde' => '2000-01-01', 'activa' => true]);
    LineaReglaContabilizacion::query()->create(['empresa_id' => $this->empresa->id, 'regla_id' => $regla2->id, 'concepto' => 'importe', 'cuenta_cargo_id' => $cuenta('1.1.01')->id, 'variable_cargo' => 'destino', 'cuenta_abono_id' => $cuenta('1.1.03')->id, 'orden' => 0]);
    $this->origen->update(['cuenta_contable_id' => $cuenta('1.1.02')->id]);

    como($this->solicitante);
    $uuid2 = $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(['monto' => '1234.56']), ['Idempotency-Key' => 'c-2'])->json('data.uuid');
    como($this->aprobador);
    accionTraslado('fondeos', $uuid2, 'autorizar', 'c-a2');
    accionTraslado('fondeos', $uuid2, 'enviar', 'c-e2')->assertOk();
    como($this->receptor);
    accionTraslado('fondeos', $uuid2, 'confirmar-recepcion', 'c-r2')->assertOk();

    $envio = Poliza::query()->with('partidas.cuenta')->where('evento_tipo', 'tesoreria.fondeo_enviado')->where('evento_uuid', $uuid2)->firstOrFail();
    $partidas = $envio->partidas->mapWithKeys(fn ($p) => [$p->cuenta->codigo => [(string) $p->cargo, (string) $p->abono]])->all();
    expect($partidas)->toBe(['1.1.03' => ['1234.56', '0.00'], '1.1.02' => ['0.00', '1234.56']])
        ->and(Poliza::query()->where('evento_tipo', 'tesoreria.fondeo_recibido')->where('evento_uuid', $uuid2)->exists())->toBeTrue();
});

it('registra y confirma remesas con sus eventos para Caja', function () {
    $uuid = $this->postJson('/api/v1/tesoreria/remesas', [
        'origen_tipo' => 'caja', 'sucursal' => $this->sucursal->uuid, 'caja_uuid' => '0190a8c0-0000-7000-8000-0000000000aa',
        'cuenta_destino' => $this->concentradora->uuid, 'monto' => '18500.00', 'medio' => 'deposito', 'referencia' => 'FICHA-881',
        'evidencia' => ['folio' => 'FICHA-881', 'archivo_hash' => str_repeat('a', 64)],
    ], ['Idempotency-Key' => 'r-1'])->assertCreated()->assertJsonPath('data.folio', 'REM-00000001')->json('data.uuid');

    como($this->aprobador);
    accionTraslado('remesas', $uuid, 'autorizar', 'r-a')->assertOk();
    accionTraslado('remesas', $uuid, 'enviar', 'r-e')->assertOk();
    como($this->receptor);
    accionTraslado('remesas', $uuid, 'confirmar-recepcion', 'r-c')->assertOk()->assertJsonPath('data.estado', 'recibido');

    expect(eventosOutbox())->toContain('tesoreria.remesa_registrada', 'tesoreria.remesa_enviada', 'tesoreria.remesa_confirmada');
    $carga = json_decode((string) DB::table('eventos_outbox')->where('tipo', 'tesoreria.remesa_registrada')->value('carga'), true);
    expect($carga['origen_caja_uuid'])->toBe('0190a8c0-0000-7000-8000-0000000000aa')->and($carga['destino_cuenta_uuid'])->toBe($this->concentradora->uuid);

    $this->getJson('/api/v1/tesoreria/remesas?estado=recibido')->assertOk()->assertJsonCount(1, 'data');
});

it('cancela y rechaza con motivo respetando la segregación', function () {
    $a = $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(), ['Idempotency-Key' => 'x-1'])->json('data.uuid');
    $b = $this->postJson('/api/v1/tesoreria/fondeos', cuerpoFondeo(), ['Idempotency-Key' => 'x-2'])->json('data.uuid');

    accionTraslado('fondeos', $a, 'cancelar', 'x-c', ['motivo' => 'Ya no se requiere'])->assertOk()->assertJsonPath('data.estado', 'cancelado');
    accionTraslado('fondeos', $b, 'rechazar', 'x-r0', ['motivo' => 'propio'])->assertForbidden();
    como($this->aprobador);
    accionTraslado('fondeos', $b, 'rechazar', 'x-r1', ['motivo' => 'Sin presupuesto'])->assertOk()->assertJsonPath('data.estado', 'rechazado');
    expect(eventosOutbox())->toContain('tesoreria.fondeo_cancelado', 'tesoreria.fondeo_rechazado');
});
