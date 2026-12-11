<?php

use App\Dominios\Personas\Acciones\FusionarPersonas;
use App\Dominios\Personas\Acciones\GestionarBloqueos;
use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Personas\Excepciones\ReglaNegocioPersonas;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\RelacionPersona;
use App\Dominios\Personas\Servicios\VerificadorBloqueos;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    personasEnEmpresa();
    autorizadorFalso();
    $this->solicitante = User::factory()->create();
    $this->aprobador = User::factory()->create();
    $this->fusion = app(FusionarPersonas::class);
});

it('fusiona re-apuntando roles y relaciones, sin borrar a la persona absorbida', function () {
    $destino = registrarFisica(['curp' => 'PELJ900101HDFRPN09']);
    $origen = registrarFisica(['nombres' => 'Juan', 'segundo_apellido' => 'Lopes']);
    $cliente = app(GestionarRoles::class)->altaCliente($origen);
    $tercero = registrarFisica(['nombres' => 'Aval']);
    RelacionPersona::create(['persona_id' => $origen->id, 'persona_relacionada_id' => $tercero->id, 'tipo' => 'aval']);
    RelacionPersona::create(['persona_id' => $origen->id, 'persona_relacionada_id' => $destino->id, 'tipo' => 'familiar']);
    app(GestionarBloqueos::class)->bloquear($origen, TipoBloqueo::Impago, 'adeudo previo');

    $sol = $this->fusion->solicitar($origen, $destino, 'Duplicado por captura sin CURP', $this->solicitante);
    $aplicada = $this->fusion->aplicar($sol, $this->aprobador);

    $origen->refresh();
    expect(Persona::count())->toBe(3)
        ->and($origen->estado->value)->toBe('fusionada')
        ->and($origen->persona_destino_id)->toBe($destino->id)
        ->and($origen->fusionada_en)->not->toBeNull()
        ->and(Cliente::find($cliente->id)->persona_id)->toBe($destino->id)
        ->and(RelacionPersona::where('persona_id', $destino->id)->where('tipo', 'aval')->count())->toBe(1)
        ->and(RelacionPersona::where('tipo', 'familiar')->first()->vigente)->toBeFalse()
        ->and($aplicada->resumen)->toHaveKey('clientes.persona_id')
        ->and(app(VerificadorBloqueos::class)->verificar($destino->id, 'originacion'))->toHaveCount(1)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'personas.fusion.aplicada')->count())->toBe(1);
});

it('exige autorización dual: el solicitante no puede aplicar su propia fusión', function () {
    $sol = $this->fusion->solicitar(registrarFisica(['nombres' => 'A']), registrarFisica(['nombres' => 'B']), 'dup', $this->solicitante);

    $this->fusion->aplicar($sol, $this->solicitante);
})->throws(AuthorizationException::class);

it('no aplica dos veces ni fusiona si ambas personas son clientes', function () {
    $a = registrarFisica(['nombres' => 'A']);
    $b = registrarFisica(['nombres' => 'B']);
    $sol = $this->fusion->solicitar($a, $b, 'dup', $this->solicitante);
    $this->fusion->aplicar($sol, $this->aprobador);
    expect(fn () => $this->fusion->aplicar($sol, $this->aprobador))->toThrow(ReglaNegocioPersonas::class);

    $c = registrarFisica(['nombres' => 'C']);
    $d = registrarFisica(['nombres' => 'D']);
    app(GestionarRoles::class)->altaCliente($c);
    app(GestionarRoles::class)->altaCliente($d);
    $sol2 = $this->fusion->solicitar($c, $d, 'dup', $this->solicitante);
    expect(fn () => $this->fusion->aplicar($sol2, $this->aprobador))->toThrow(ReglaNegocioPersonas::class);
});
