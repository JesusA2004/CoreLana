<?php

use App\Dominios\Riesgos\Contratos\FuenteCarteraRiesgo;
use App\Dominios\Riesgos\Datos\ExposicionPersona;
use App\Dominios\Riesgos\Modelos\AlertaRiesgo;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    $this->empresa = riesgosEmpresa();
    $this->a = personaRiesgo();
    $this->b = personaRiesgo(['nombres' => 'Beto', 'curp' => 'HEMR750315HJCRRB02']);
    $this->c = personaRiesgo(['nombres' => 'Caro', 'curp' => 'LOSA851120MDFRPN03']);
});

function carteraFalsa(array $exposiciones): void
{
    app()->instance(FuenteCarteraRiesgo::class, new class($exposiciones) implements FuenteCarteraRiesgo
    {
        public function __construct(private array $e) {}

        public function exposiciones(): iterable
        {
            return $this->e;
        }
    });
}

function relacionAval(int $titular, int $aval): void
{
    DB::table('relaciones_personas')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => app(ContextoEmpresa::class)->idRequerido(),
        'persona_id' => $titular, 'persona_relacionada_id' => $aval, 'tipo' => 'aval', 'vigente' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('sin implementación de Créditos no genera alertas de cartera (fuente nula)', function () {
    $this->artisan('corelana:riesgos:alertas', ['empresa' => $this->empresa->uuid])->assertSuccessful();

    expect(AlertaRiesgo::count())->toBe(0);
});

it('genera alertas de múltiples créditos, atraso creciente, concentración y garantía cruzada sin duplicar', function () {
    // Cartera total = 90000 + 5000 + 5000 = 100000. A concentra 90 % (≥ 5 %); B y C 5 % cada uno (≥ 5 %).
    carteraFalsa([
        new ExposicionPersona($this->a->id, 3, BigDecimal::of('90000.00'), 0, 0),   // múltiples + concentración
        new ExposicionPersona($this->b->id, 1, BigDecimal::of('5000.00'), 35, 10),  // atraso creciente (alta) + concentración
        new ExposicionPersona($this->c->id, 1, BigDecimal::of('5000.00'), 5, 0),    // atraso < 8: no alerta; concentración sí
    ]);
    relacionAval($this->a->id, $this->b->id);
    relacionAval($this->b->id, $this->a->id); // avales recíprocos

    $this->artisan('corelana:riesgos:alertas', ['--todas' => true])->assertSuccessful();

    $tipos = AlertaRiesgo::query()->orderBy('id')->get()->map(fn ($x) => $x->tipo->value.':'.$x->persona_id)->sort()->values()->all();
    expect($tipos)->toBe(collect([
        'multiples_creditos:'.$this->a->id,
        'atraso_creciente:'.$this->b->id,
        'concentracion:'.$this->a->id,
        'concentracion:'.$this->b->id,
        'concentracion:'.$this->c->id,
        'garantia_cruzada:'.min($this->a->id, $this->b->id),
    ])->sort()->values()->all())
        ->and(AlertaRiesgo::query()->where('tipo', 'concentracion')->where('persona_id', $this->a->id)->first()->datos['porcentaje'])->toBe('90.00')
        ->and(AlertaRiesgo::query()->where('tipo', 'atraso_creciente')->first()->severidad->value)->toBe('alta');

    $this->artisan('corelana:riesgos:alertas', ['empresa' => $this->empresa->uuid])->assertSuccessful();
    expect(AlertaRiesgo::count())->toBe(6);
});

it('atender una alerta por API la cierra y una nueva detección vuelve a abrirla', function () {
    carteraFalsa([new ExposicionPersona($this->a->id, 2, BigDecimal::of('100.00'), 0, 0)]);
    config()->set('riesgos.alertas.concentracion', '1.01');
    $this->artisan('corelana:riesgos:alertas', ['empresa' => $this->empresa->uuid])->assertSuccessful();
    $alerta = AlertaRiesgo::query()->firstOrFail();

    $usuario = usuarioConPermisos($this->empresa, permisosRiesgos());
    $h = encabezadosApi($usuario, $this->empresa);
    $this->withHeaders($h)->getJson('/api/v1/riesgos/alertas?estado=abierta')->assertOk()->assertJsonCount(1, 'data');
    $this->withHeaders($h)->postJson("/api/v1/riesgos/alertas/{$alerta->uuid}/atender", ['estado' => 'atendida', 'comentario' => 'Se revisó con el gerente'])
        ->assertOk()->assertJsonPath('data.estado', 'atendida');
    $this->withHeaders($h)->postJson("/api/v1/riesgos/alertas/{$alerta->uuid}/atender", ['estado' => 'descartada', 'comentario' => 'x'])->assertStatus(409);

    $this->artisan('corelana:riesgos:alertas', ['empresa' => $this->empresa->uuid])->assertSuccessful();
    expect(AlertaRiesgo::query()->where('estado', 'abierta')->count())->toBe(1)->and(AlertaRiesgo::count())->toBe(2);
});
