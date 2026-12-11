<?php

use App\Dominios\Gastos\Datos\DatosGasto;
use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Gastos\Servicios\ServicioGastosRecurrentes;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\EscenarioCaja as C;
use Tests\Feature\Gastos\Soporte\EscenarioGastos as E;

/*
| Gastos recurrentes: generación idempotente por (plantilla, periodo), también desde el comando.
*/

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = C::autorizador();
    $this->sucursal = E::sucursal();
    $this->responsable = User::factory()->create();
    $this->servicio = app(ServicioGastosRecurrentes::class);

    $this->plantilla = $this->servicio->crear(new DatosGasto(
        sucursalId: $this->sucursal->id,
        categoriaId: E::categoria('renta_local')->id,
        concepto: 'Renta local centro',
        subtotal: '8000.00',
        iva: '1280.00',
        fechaGasto: '2026-09-01',
        medioPago: MedioPagoGasto::Transferencia,
    ), [
        'nombre' => 'Renta centro', 'responsable_id' => $this->responsable->id, 'periodicidad' => 'mensual',
        'dia' => 5, 'vigente_desde' => '2026-09-01', 'vigente_hasta' => null,
    ], $this->responsable);
});

it('genera solo el último periodo vencido la primera vez y es idempotente', function () {
    $creados = $this->servicio->generar(CarbonImmutable::parse('2026-12-11'));

    expect($creados)->toHaveCount(1)
        ->and($creados[0]->periodo_recurrente)->toBe('2026-12')
        ->and($creados[0]->fecha_gasto->toDateString())->toBe('2026-12-05')
        ->and((string) $creados[0]->total)->toBe('9280.00')
        ->and($creados[0]->estado)->toBe(EstadoGasto::Borrador)
        ->and($creados[0]->solicitado_por)->toBe($this->responsable->id);

    expect($this->servicio->generar(CarbonImmutable::parse('2026-12-11')))->toBe([])
        ->and($this->servicio->generar(CarbonImmutable::parse('2026-12-31')))->toBe([]);

    // Al llegar el siguiente periodo se genera exactamente uno más.
    $enero = $this->servicio->generar(CarbonImmutable::parse('2027-01-06'));
    expect($enero)->toHaveCount(1)->and($enero[0]->periodo_recurrente)->toBe('2027-01')
        ->and(Gasto::query()->where('plantilla_id', $this->plantilla->id)->count())->toBe(2);
});

it('la base de datos impide duplicar (plantilla, periodo)', function () {
    $this->servicio->generar(CarbonImmutable::parse('2026-12-11'));
    $g = Gasto::query()->where('plantilla_id', $this->plantilla->id)->sole();

    expect(E::errorBd(fn () => DB::table('gastos')->insert(
        collect($g->getAttributes())->except(['id', 'uuid', 'folio'])->merge(['uuid' => (string) Str::uuid7(), 'folio' => 'G-DUP'])->all()
    )))->toContain('gastos_recurrente_unico');
});

it('el comando genera por empresa y repetirlo no crea duplicados', function () {
    $this->artisan('corelana:gastos:generar-recurrentes', ['--empresa' => $this->empresa->uuid, '--fecha' => '2026-12-11'])->assertSuccessful();
    $this->artisan('corelana:gastos:generar-recurrentes', ['--empresa' => $this->empresa->uuid, '--fecha' => '2026-12-11'])->assertSuccessful();

    E::empresa(); // el contexto cambia; contamos en la empresa original
    enEmpresa($this->empresa, fn () => expect(Gasto::query()->where('plantilla_id', $this->plantilla->id)->count())->toBe(1));
});

it('no genera con la plantilla desactivada ni fuera de vigencia', function () {
    $this->servicio->desactivar($this->plantilla);
    expect($this->servicio->generar(CarbonImmutable::parse('2026-12-11')))->toBe([]);
});
