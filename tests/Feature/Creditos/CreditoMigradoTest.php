<?php

use App\Dominios\Creditos\Datos\DatosCreditoMigrado;
use App\Dominios\Creditos\Datos\DatosCuotaMigrada;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\VersionCondicionesCredito;
use App\Dominios\Creditos\Servicios\CalculoMoratorioCredito;
use App\Dominios\Creditos\Servicios\ServicioCreditoMigrado;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Créditos migrados (docs/creditos.md «Créditos migrados»). Corte 2026-01-10. Crédito vencido sintético:
| cuota 2 (2025-11-26, capital 700.00, interés 20.00, moratorio del sistema anterior 40.00) y cuota 3
| (2026-01-26, capital 700.00, interés 20.00). Moratorio 18 % anual / 360 (factor 1.5 × 12 %) sobre capital.
| A mano, al 2026-01-20 (10 días después del corte) la cuota 2 debe: 40.00 + 700.00 × 0.18 / 360 × 10 = 43.50.
*/

function datosMigrado(array $c, string $origen, string $numero = '10XYZ000001'): DatosCreditoMigrado
{
    $cliente = clienteOriginacion($c['sucursal']);

    return new DatosCreditoMigrado(
        origenUuid: $origen,
        numeroContrato: $numero,
        numeroContratoOrigen: $numero,
        clienteId: $cliente->id,
        personaId: $cliente->persona_id,
        versionProductoId: $c['version']->id,
        sucursalId: $c['sucursal']->id,
        promotorUsuarioId: $c['usuario']->id,
        gestorUsuarioId: $c['usuario']->id,
        estado: EstadoCredito::Vencido,
        fechaCorte: CarbonImmutable::parse('2026-01-10'),
        fechaDesembolso: CarbonImmutable::parse('2025-10-26'),
        monto: '2100.00',
        desembolsoNeto: '2100.00',
        tasaAnual: '0.12',
        tasaMoratoriaAnual: '0.18',
        frecuencia: Frecuencia::Mensual,
        plazo: 3,
        cuotas: [
            new DatosCuotaMigrada(2, CarbonImmutable::parse('2025-10-26'), CarbonImmutable::parse('2025-11-26'), ['capital' => '700.00', 'interes_ordinario' => '20.00', 'interes_moratorio' => '40.00']),
            new DatosCuotaMigrada(3, CarbonImmutable::parse('2025-12-26'), CarbonImmutable::parse('2026-01-26'), ['capital' => '700.00', 'interes_ordinario' => '20.00']),
        ],
        usuarioId: $c['usuario']->id,
    );
}

beforeEach(function () {
    $this->c = prepararCreditos($this);
});

it('crea el crédito migrado con saldos iniciales inmutables y es idempotente por origen', function () {
    $servicio = app(ServicioCreditoMigrado::class);
    $origen = (string) Str::uuid7();
    $datos = datosMigrado($this->c, $origen);
    $credito = $servicio->crearMigrado($datos);

    expect($credito->estado)->toBe(EstadoCredito::Vencido)->and($credito->esMigrado())->toBeTrue()
        ->and($credito->solicitud_credito_id)->toBeNull()
        ->and(DB::table('movimientos_credito')->where('credito_id', $credito->id)->pluck('tipo')->unique()->all())->toBe(['saldo_inicial_migracion'])
        ->and((string) DB::table('saldos_credito')->where('credito_id', $credito->id)->value('saldo_total'))->toBe('1480.00');

    // Mismo origen ⇒ mismo crédito; otro origen con el mismo número ⇒ conflicto.
    expect($servicio->crearMigrado($datos)->id)->toBe($credito->id)
        ->and(Credito::query()->count())->toBe(1);
    expect(fn () => $servicio->crearMigrado(datosMigrado($this->c, (string) Str::uuid7())))->toThrow(ErrorCredito::class);

    // Los movimientos de migración son inmutables.
    expect(fn () => DB::table('movimientos_credito')->where('credito_id', $credito->id)->update(['fecha_valor' => '2026-01-01']))->toThrow(Exception::class);
});

it('el moratorio del sistema anterior es debido y CoreLana sigue generando desde el corte', function () {
    $credito = app(ServicioCreditoMigrado::class)->crearMigrado(datosMigrado($this->c, (string) Str::uuid7()));
    $version = VersionCondicionesCredito::query()->where('credito_id', $credito->id)->sole();
    $cuota2 = Cuota::query()->where('credito_id', $credito->id)->where('numero', 2)->sole();

    [$alCorte] = app(CalculoMoratorioCredito::class)->debido($credito, $version, $cuota2, CarbonImmutable::parse('2026-01-10'));
    [$despues] = app(CalculoMoratorioCredito::class)->debido($credito, $version, $cuota2, CarbonImmutable::parse('2026-01-20'));
    expect((string) $alCorte)->toBe('40.00')->and((string) $despues)->toBe('43.50');
});

it('valida los datos del crédito migrado', function () {
    $d = datosMigrado($this->c, (string) Str::uuid7());
    $sinCuotas = new DatosCreditoMigrado(...array_merge(get_object_vars($d), ['cuotas' => []]));
    expect(fn () => app(ServicioCreditoMigrado::class)->crearMigrado($sinCuotas))->toThrow(ErrorCredito::class);
    expect(Credito::query()->count())->toBe(0);
});
