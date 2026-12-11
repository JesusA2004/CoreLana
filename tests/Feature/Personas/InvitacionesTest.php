<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Acciones\GestionarBloqueos;
use App\Dominios\Personas\Acciones\GestionarInvitaciones;
use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Personas\Excepciones\ReglaNegocioPersonas;
use App\Dominios\Personas\Modelos\InvitacionRegistro;
use App\Dominios\Personas\Servicios\RegistroClienteApp;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    $this->empresa = personasEnEmpresa();
    $this->persona = registrarFisica(['fecha_nacimiento' => '1990-01-01']);
    $this->cliente = app(GestionarRoles::class)->altaCliente($this->persona);
    $this->gestor = User::factory()->create();
    creditosFalsos([$this->cliente->id]);
    $this->inv = app(GestionarInvitaciones::class);
    $this->registro = app(RegistroClienteApp::class);
    $this->completar = fn (string $token, string $disp = 'disp-1', string $fecha = '1990-01-01', string $correo = 'juan@correo.mx') => $this->registro->completar($token, $this->empresa->uuid, $correo, 'Secreta-123', $fecha, ['id' => $disp, 'plataforma' => 'android']);
});

it('emitir exige crédito vigente', function () {
    creditosFalsos([]);
    app(GestionarInvitaciones::class)->emitir($this->cliente, $this->gestor);
})->throws(ReglaNegocioPersonas::class, 'crédito vigente');

it('emitir rechaza personas con bloqueo vigente', function () {
    app(GestionarBloqueos::class)->bloquear($this->persona, TipoBloqueo::Fraude, 'x');
    $this->inv->emitir($this->cliente, $this->gestor);
})->throws(ReglaNegocioPersonas::class, 'bloqueo');

it('guarda solo el hash del token y entrega QR SVG con deep link', function () {
    $e = $this->inv->emitir($this->cliente, $this->gestor);

    $fila = DB::table('invitaciones_registro')->first();
    expect($fila->token_hash)->toBe(hash('sha256', $e->token))
        ->and(json_encode($fila))->not->toContain($e->token)
        ->and($e->url)->toContain('token='.$e->token)->toContain('empresa='.$this->empresa->uuid)
        ->and($e->qrSvg)->toStartWith('<?xml')->toContain('<svg')
        ->and($fila->expira_en)->not->toBeNull();
});

it('completa el registro una sola vez y repetir desde el mismo dispositivo es idempotente', function () {
    $e = $this->inv->emitir($this->cliente, $this->gestor);

    $r1 = ($this->completar)($e->token);
    $r2 = ($this->completar)($e->token);

    $usuario = User::find($r1['usuario_id']);
    expect($r1['repetida'])->toBeFalse()
        ->and($r2['repetida'])->toBeTrue()
        ->and($r2['usuario_id'])->toBe($r1['usuario_id'])
        ->and(User::where('tipo_usuario', 'cliente')->count())->toBe(1)
        ->and($usuario->persona_id)->toBe($this->persona->id)
        ->and(Hash::check('Secreta-123', $usuario->password))->toBeTrue()
        ->and(DB::table('eventos_outbox')->where('tipo', 'personas.cliente_registrado_en_app')->count())->toBe(1);

    expect(fn () => ($this->completar)($e->token, 'otro-dispositivo'))->toThrow(ReglaNegocioPersonas::class, 'utilizada');
});

it('rechaza invitaciones expiradas y revocadas', function () {
    $e = $this->inv->emitir($this->cliente, $this->gestor);
    $this->inv->revocar($e->invitacion, $this->gestor, 'Entregada a persona equivocada');
    expect(fn () => ($this->completar)($e->token))->toThrow(ReglaNegocioPersonas::class, 'revocada');

    $e2 = $this->inv->emitir($this->cliente, $this->gestor);
    Carbon::setTestNow(Carbon::now()->addHours(73));
    expect($this->registro->validar($e2->token, $this->empresa->uuid)['estado'])->toBe('expirada')
        ->and(fn () => ($this->completar)($e2->token))->toThrow(ReglaNegocioPersonas::class, 'expirada');
    Carbon::setTestNow();
});

it('emitir una nueva invitación revoca la anterior', function () {
    $e1 = $this->inv->emitir($this->cliente, $this->gestor);
    $this->inv->emitir($this->cliente, $this->gestor);

    expect($this->registro->validar($e1->token, $this->empresa->uuid)['estado'])->toBe('revocada');
});

it('cuenta fallos de verificación y bloquea la invitación al llegar al máximo', function () {
    $e = $this->inv->emitir($this->cliente, $this->gestor);

    for ($i = 0; $i < 5; $i++) {
        expect(fn () => ($this->completar)($e->token, 'd', '2000-12-31'))->toThrow(ReglaNegocioPersonas::class, 'no coinciden');
    }

    expect(InvitacionRegistro::first()->intentos_fallidos)->toBe(5)
        ->and(fn () => ($this->completar)($e->token))->toThrow(ReglaNegocioPersonas::class, 'bloqueada');
});

it('token desconocido o de otra empresa responde invitación inválida', function () {
    $e = $this->inv->emitir($this->cliente, $this->gestor);
    $otra = Empresa::factory()->create();

    expect(fn () => $this->registro->validar('no-existe', $this->empresa->uuid))->toThrow(ReglaNegocioPersonas::class, 'inválida')
        ->and(fn () => $this->registro->validar($e->token, $otra->uuid))->toThrow(ReglaNegocioPersonas::class, 'inválida');
});
