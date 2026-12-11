<?php

use App\Dominios\Creditos\Datos\DatosCargo;
use App\Dominios\Creditos\Datos\DatosCondonacion;
use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Creditos\Servicios\VerificadorIntegridad;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararCreditos($this);
    $this->credito = creditoActivo($this->c);
    $this->autoriza = usuarioOriginacion($this->c['empresa']);
});

function condonacion(object $t, string $monto, array $categorias = [], ?object $autoriza = null, ?string $origen = null): DatosCondonacion
{
    return new DatosCondonacion($t->credito->uuid, $monto, '2026-02-20', $origen ?? (string) Str::uuid7(), 'Acuerdo con el cliente por siniestro',
        $t->c['usuario'], $autoriza ?? $t->autoriza, $categorias);
}

it('condona el moratorio con autorización de otra persona y lo reversa exacto', function () {
    $servicio = app(ServicioCredito::class);
    // moratorio al 2026-02-20: 788.49 × 0.18 × 5/360 = 1.97
    $origen = (string) Str::uuid7();
    $r = $servicio->condonar(condonacion($this, '1.97', [CategoriaConcepto::InteresMoratorio], origen: $origen));
    expect($r->aplicado)->toBe('1.97')->and($r->aplicaciones[0]->categoria)->toBe('interes_moratorio');
    expect(saldosCuotas($this->credito)[1]['interes_moratorio'])->toBe('0.00');
    expect(DB::table('movimientos_credito')->where('tipo', 'condonacion')->value('autorizado_por'))->toBe($this->autoriza->id);

    $servicio->reversarAplicacion($origen, 'Condonación capturada por error', $this->autoriza, 'condonacion');
    expect(saldosCuotas($this->credito)[1]['interes_moratorio'])->toBe('1.97');
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);
});

it('aplica segregación y límite por monto en la condonación', function () {
    $servicio = app(ServicioCredito::class);
    // Nadie autoriza lo propio.
    expect(fn () => $servicio->condonar(condonacion($this, '1.00', [], $this->c['usuario'])))->toThrow(AuthorizationException::class);
    // Límite del autorizador: 50.00
    $this->c['autorizador']->limites[$this->autoriza->id] = '50.00';
    expect(fn () => $servicio->condonar(condonacion($this, '50.01')))->toThrow(AuthorizationException::class);
    expect($servicio->condonar(condonacion($this, '50.00'))->aplicado)->toBe('50.00');
    // No se condona más que el saldo de las categorías elegidas.
    expect(fn () => $servicio->condonar(condonacion($this, '5.00', [CategoriaConcepto::InteresMoratorio])))->toThrow(ErrorCredito::class);
    expect(DB::table('movimientos_credito')->where('tipo', 'condonacion')->count())->toBe(1);
});

it('registra cargos por evento como exigibles en la cuota vigente', function () {
    $servicio = app(ServicioCredito::class);
    $r = $servicio->registrarCargo(new DatosCargo($this->credito->uuid, CategoriaConcepto::CargoEvento, 'gastos_cobranza', '150.00', '2026-02-20', (string) Str::uuid7()));
    expect($r->monto)->toBe('150.00');
    // Se carga a la primera cuota con vencimiento ≥ fecha (cuota 2, 2026-03-15); producto sin IVA.
    expect(saldosCuotas($this->credito)[2]['cargo_evento'])->toBe('150.00');
    // Prelación configurada no incluye cargos: se agregan al final (después de capital).
    $p = pagar($this->credito, '2000.00', '2026-03-15');
    $categorias = array_values(array_map(fn ($a) => $a->categoria, array_filter($p->aplicaciones, fn ($a) => $a->numeroCuota === 2 && ! $a->esPagoAdelantado)));
    expect(end($categorias))->toBe('cargo_evento');
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);
});
