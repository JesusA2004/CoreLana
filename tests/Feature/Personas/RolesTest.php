<?php

use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Contratos\ConsultaCreditosCliente;
use App\Dominios\Personas\Enums\EstadoCliente;
use App\Dominios\Personas\Excepciones\ReglaNegocioPersonas;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Servicios\ConflictosDeInteres;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    personasEnEmpresa();
    $this->roles = app(GestionarRoles::class);
});

it('una persona puede ser cliente y colaborador a la vez sin duplicarse', function () {
    $p = registrarFisica(['curp' => 'PELJ900101HDFRPN09']);
    $cliente = $this->roles->altaCliente($p);
    $colab = $this->roles->altaColaborador($p, ['numero_empleado' => 'E-001']);

    expect(Persona::count())->toBe(1)
        ->and($cliente->persona_id)->toBe($p->id)
        ->and($colab->persona_id)->toBe($p->id)
        ->and($cliente->numero_cliente)->toBe('C00000001');
});

it('no permite dos roles cliente para la misma persona', function () {
    $p = registrarFisica();
    $this->roles->altaCliente($p);
    $this->roles->altaCliente($p);
})->throws(ReglaNegocioPersonas::class);

it('expone conflictos de interés y titularidad del usuario operador', function () {
    $p = registrarFisica();
    $usuario = User::factory()->create();
    $this->roles->altaCliente($p);
    $this->roles->altaColaborador($p, ['numero_empleado' => 'E-9', 'usuario_id' => $usuario->id]);
    $otro = registrarFisica(['nombres' => 'Otro']);

    $svc = app(ConflictosDeInteres::class);
    expect($svc->conflictosDeInteres($p->id))->toHaveCount(1)
        ->and($svc->conflictosDeInteres($p->id)[0]['tipo'])->toBe('colaborador_es_cliente')
        ->and($svc->usuarioEsTitular($usuario, $p->id))->toBeTrue()
        ->and($svc->usuarioEsTitular($usuario, $otro->id))->toBeFalse()
        ->and($svc->conflictosDeInteres($otro->id))->toBe([]);
});

it('la baja de colaborador emite evento outbox una sola vez (idempotente)', function () {
    $c = $this->roles->altaColaborador(registrarFisica(), ['numero_empleado' => 'E-2']);
    $this->roles->bajaColaborador($c, Carbon::parse('2026-12-01'), 'Renuncia');
    $this->roles->bajaColaborador($c, Carbon::parse('2026-12-01'), 'Renuncia');

    $evento = DB::table('eventos_outbox')->where('tipo', 'personas.colaborador_dado_de_baja')->get();
    expect($evento)->toHaveCount(1)
        ->and(json_decode($evento[0]->carga, true)['colaborador_uuid'])->toBe($c->uuid)
        ->and($c->fresh()->estado->value)->toBe('baja');
});

it('respeta la máquina de estados del cliente', function () {
    $cliente = $this->roles->altaCliente(registrarFisica());
    $this->roles->cambiarEstadoCliente($cliente, EstadoCliente::Baja, 'cierre');

    expect(fn () => $this->roles->cambiarEstadoCliente($cliente, EstadoCliente::Activo, 'x'))->toThrow(ReglaNegocioPersonas::class);
});

it('la implementación por defecto de ConsultaCreditosCliente falla cerrado', function () {
    expect(app(ConsultaCreditosCliente::class)->tieneCreditoVigente(1))->toBeFalse();
});
