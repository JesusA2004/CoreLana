<?php

use App\Dominios\Personas\Acciones\GestionarBloqueos;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Riesgos\Contratos\EvaluacionRiesgoCredito;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\PoliticaRiesgo;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    $this->empresa = riesgosEmpresa();
    $this->usuario = usuarioConPermisos($this->empresa, permisosRiesgos());
    $this->h = encabezadosApi($this->usuario, $this->empresa);
    $this->persona = personaRiesgo();
});

function politicaBase(array $extra = []): array
{
    return $extra + [
        'clave' => 'general',
        'nombre' => 'Política general',
        'reglas' => [
            ['clave' => 'score_minimo', 'variable' => 'score', 'operador' => '>=', 'valor' => '600', 'resultado_incumplimiento' => 'rechazar', 'explicacion' => 'Score menor al mínimo de 600.'],
            ['clave' => 'consultas', 'variable' => 'consultas_6m', 'operador' => '<=', 'valor' => '5', 'resultado_incumplimiento' => 'revisar', 'explicacion' => 'Más de 5 consultas en 6 meses.'],
            ['clave' => 'endeudamiento', 'variable' => 'endeudamiento', 'operador' => '<=', 'valor' => '0.40', 'resultado_incumplimiento' => 'revisar', 'explicacion' => 'Endeudamiento mayor a 40 %.'],
            ['clave' => 'lista', 'variable' => 'en_lista_control', 'operador' => '=', 'valor' => '0', 'resultado_incumplimiento' => 'rechazar', 'explicacion' => 'Persona en lista de control.'],
        ],
    ];
}

function crearYPublicar($test, array $cuerpo = []): string
{
    $uuid = $test->withHeaders($test->h)->postJson('/api/v1/riesgos/politicas', politicaBase($cuerpo))->assertCreated()->json('data.uuid');
    $test->withHeaders($test->h)->postJson("/api/v1/riesgos/politicas/{$uuid}/publicar")->assertOk()->assertJsonPath('data.estado', 'publicada');

    return $uuid;
}

it('evalúa con motivos explicados: score bajo rechaza, consultas excesivas piden revisión', function () {
    crearYPublicar($this);
    consultaConocida($this->persona, ['score' => 580, 'consultas_6m' => 7, 'num_cuentas_abiertas' => 3, 'saldo_total' => '12000.00', 'peor_atraso_dias' => 0, 'mop_maximo' => '01']);

    $r = $this->withHeaders($this->h)->postJson('/api/v1/riesgos/evaluaciones', [
        'persona_uuid' => $this->persona->uuid, 'variables' => ['endeudamiento' => '0.35'],
    ])->assertCreated();

    // Esperado a mano: 580 < 600 → rechazar; 7 > 5 → revisar; 0.35 ≤ 0.40 cumple; sin lista → cumple.
    expect($r->json('data.resultado'))->toBe('rechazar')
        ->and(collect($r->json('data.motivos'))->pluck('clave')->all())->toBe(['score_minimo', 'consultas'])
        ->and($r->json('data.motivos.0'))->toMatchArray(['observado' => '580', 'umbral' => '600', 'resultado' => 'rechazar', 'explicacion' => 'Score menor al mínimo de 600.'])
        ->and($r->json('data.motivos.1.resultado'))->toBe('revisar')
        ->and($r->json('data.variables.endeudamiento'))->toBe('0.35')
        ->and($r->json('data.consulta_buro_uuid'))->not->toBeNull();

    $this->withHeaders($this->h)->getJson('/api/v1/riesgos/evaluaciones/'.$r->json('data.uuid'))->assertOk()->assertJsonPath('data.resultado', 'rechazar');
    expect(fn () => DB::table('evaluaciones_riesgo')->update(['resultado' => 'aprobar']))->toThrow(QueryException::class);
});

it('aprueba cuando todo se cumple y no acepta del llamador variables propias de Riesgos', function () {
    crearYPublicar($this);
    consultaConocida($this->persona, ['score' => 700, 'consultas_6m' => 1]);

    $r = app(EvaluacionRiesgoCredito::class)->evaluar($this->persona->id, null, [
        'endeudamiento' => BigDecimal::of('0.10'), 'score' => 999, 'en_lista_control' => false,
    ]);

    expect($r->resultado->value)->toBe('aprobar')->and($r->motivos)->toBe([])->and($r->variables['score'])->toBe('700');
});

it('sin consulta de buró los datos faltantes piden revisión', function () {
    crearYPublicar($this);

    $r = app(EvaluacionRiesgoCredito::class)->evaluar($this->persona->id, null, ['endeudamiento' => '0.2']);

    expect($r->resultado->value)->toBe('revisar')
        ->and(collect($r->motivos)->pluck('clave')->all())->toBe(['score_minimo', 'consultas'])
        ->and($r->motivos[0]->explicacion)->toStartWith('Dato no disponible')
        ->and($r->consultaBuroId)->toBeNull();
});

it('un bloqueo PLD vigente se refleja como persona en lista de control', function () {
    crearYPublicar($this);
    consultaConocida($this->persona, ['score' => 750, 'consultas_6m' => 0]);
    app(GestionarBloqueos::class)->bloquear($this->persona, TipoBloqueo::Pld, 'PLD');

    $r = app(EvaluacionRiesgoCredito::class)->evaluar($this->persona->id, null, ['endeudamiento' => '0.1']);

    expect($r->resultado->value)->toBe('rechazar')->and(collect($r->motivos)->pluck('clave')->all())->toBe(['lista']);
});

it('falla cerrado sin política publicada', function () {
    expect(fn () => app(EvaluacionRiesgoCredito::class)->evaluar($this->persona->id, null))->toThrow(ErrorRiesgos::class);
    $this->withHeaders($this->h)->postJson('/api/v1/riesgos/evaluaciones', ['persona_uuid' => $this->persona->uuid])
        ->assertStatus(409)->assertJsonPath('error.codigo', 'riesgos.sin_politica_publicada');
});

it('versiona: publicada no se edita, nueva versión en borrador, publicar retira la anterior', function () {
    $v1 = crearYPublicar($this);
    $this->withHeaders($this->h)->patchJson("/api/v1/riesgos/politicas/{$v1}", ['nombre' => 'X'])->assertStatus(409);

    $v2 = $this->withHeaders($this->h)->postJson("/api/v1/riesgos/politicas/{$v1}/nueva-version")->assertCreated()
        ->assertJsonPath('data.version', 2)->assertJsonPath('data.estado', 'borrador')->json('data.uuid');
    $this->withHeaders($this->h)->postJson("/api/v1/riesgos/politicas/{$v1}/nueva-version")->assertStatus(409);
    $this->withHeaders($this->h)->patchJson("/api/v1/riesgos/politicas/{$v2}", ['reglas' => [
        ['clave' => 'score_minimo', 'variable' => 'score', 'operador' => '>=', 'valor' => '650', 'resultado_incumplimiento' => 'rechazar', 'explicacion' => 'Score menor a 650.'],
    ]])->assertOk()->assertJsonPath('data.reglas.0.valor', '650');
    $this->withHeaders($this->h)->postJson("/api/v1/riesgos/politicas/{$v2}/publicar")->assertOk();

    expect(PoliticaRiesgo::query()->where('uuid', $v1)->first()->estado->value)->toBe('retirada')
        ->and(PoliticaRiesgo::query()->where('estado', 'publicada')->count())->toBe(1);

    consultaConocida($this->persona, ['score' => 620, 'consultas_6m' => 9]);
    $r = app(EvaluacionRiesgoCredito::class)->evaluar($this->persona->id, null);
    expect($r->politicaVersion)->toBe(2)->and($r->resultado->value)->toBe('rechazar')->and(count($r->motivos))->toBe(1);

    // El trigger impide tocar reglas de versiones no borrador.
    expect(fn () => DB::table('reglas_politica_riesgo')->where('politica_riesgo_id', PoliticaRiesgo::query()->where('uuid', $v1)->value('id'))->update(['valor' => 1]))
        ->toThrow(QueryException::class);
});

it('valida las reglas (variable y operador del catálogo)', function () {
    $this->withHeaders($this->h)->postJson('/api/v1/riesgos/politicas', politicaBase(['reglas' => [
        ['clave' => 'x', 'variable' => 'inventada', 'operador' => '~', 'valor' => 'abc', 'resultado_incumplimiento' => 'aprobar', 'explicacion' => 'x'],
    ]]))->assertStatus(422)->assertJsonValidationErrors(['reglas.0.variable', 'reglas.0.operador', 'reglas.0.valor', 'reglas.0.resultado_incumplimiento']);
});
