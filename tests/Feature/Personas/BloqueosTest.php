<?php

use App\Dominios\Organizacion\Modelos\Corporativo;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Acciones\GestionarBloqueos;
use App\Dominios\Personas\Enums\AlcanceBloqueo;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Personas\Excepciones\ReglaNegocioPersonas;
use App\Dominios\Personas\Modelos\BloqueoPersona;
use App\Dominios\Personas\Servicios\VerificadorBloqueos;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    personasEnEmpresa();
    $this->persona = registrarFisica(['curp' => 'PELJ900101HDFRPN09']);
    $this->bloqueos = app(GestionarBloqueos::class);
    $this->verificador = app(VerificadorBloqueos::class);
});

it('un bloqueo vigente impide la operación y su motivo es visible para la propia empresa', function () {
    $this->bloqueos->bloquear($this->persona, TipoBloqueo::Fraude, 'Documentos apócrifos');

    $r = $this->verificador->verificar($this->persona->id, 'desembolso');

    expect($r)->toHaveCount(1)
        ->and($r[0]->tipo)->toBe('fraude')
        ->and($r[0]->motivo)->toBe('Documentos apócrifos')
        ->and($r[0]->deOtraEmpresa)->toBeFalse();
});

it('ignora bloqueos expirados, futuros y los que no aplican a la operación', function () {
    $this->bloqueos->bloquear($this->persona, TipoBloqueo::Impago, 'viejo', vigenteDesde: Carbon::now()->subDays(10), vigenteHasta: Carbon::now()->subDay());
    $this->bloqueos->bloquear($this->persona, TipoBloqueo::Otro, 'futuro', vigenteDesde: Carbon::now()->addDay());
    $this->bloqueos->bloquear($this->persona, TipoBloqueo::DecisionComite, 'solo originación', operaciones: ['originacion']);

    expect($this->verificador->verificar($this->persona->id, 'desembolso'))->toBe([])
        ->and($this->verificador->verificar($this->persona->id, 'originacion'))->toHaveCount(1);
});

it('levantar un bloqueo lo deja de aplicar, conserva el registro y no se puede levantar dos veces', function () {
    $b = $this->bloqueos->bloquear($this->persona, TipoBloqueo::Pld, 'Coincidencia en lista');
    $this->bloqueos->levantar($b, 'Falso positivo validado por oficial de cumplimiento', null);

    expect($this->verificador->verificar($this->persona->id, 'originacion'))->toBe([])
        ->and(BloqueoPersona::count())->toBe(1)
        ->and(BloqueoPersona::first()->motivo_levantamiento)->toContain('Falso positivo')
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'personas.bloqueo.levantado')->count())->toBe(1)
        ->and(DB::table('eventos_outbox')->where('tipo', 'personas.bloqueo_levantado')->count())->toBe(1);

    expect(fn () => $this->bloqueos->levantar($b, 'otra vez', null))->toThrow(ReglaNegocioPersonas::class);
});

it('los bloqueos nunca se borran (trigger)', function () {
    $this->bloqueos->bloquear($this->persona, TipoBloqueo::Castigo, 'castigado');

    expect(fn () => DB::table('bloqueos_personas')->delete())->toThrow(QueryException::class);
});

it('un bloqueo corporativo se detecta en otra empresa del corporativo solo por hash, sin revelar motivo', function () {
    $corp = Corporativo::create(['nombre' => 'Grupo', 'clave' => 'GRP']);
    $a = Empresa::factory()->create(['corporativo_id' => $corp->id]);
    $b = Empresa::factory()->create(['corporativo_id' => $corp->id]);
    $ajena = Empresa::factory()->create();

    personasEnEmpresa($a);
    $enA = registrarFisica(['curp' => 'GOMA800202MDFRRR01']);
    $this->bloqueos->bloquear($enA, TipoBloqueo::Fraude, 'Motivo confidencial', alcance: AlcanceBloqueo::Corporativo);

    expect(DB::table('bloqueos_personas')->where('alcance', 'corporativo')->value('hash_corporativo'))
        ->not->toContain('GOMA800202');

    personasEnEmpresa($b);
    $enB = registrarFisica(['curp' => 'GOMA800202MDFRRR01']);
    $r = app(VerificadorBloqueos::class)->verificar($enB->id, 'originacion');
    expect($r)->toHaveCount(1)
        ->and($r[0]->deOtraEmpresa)->toBeTrue()
        ->and($r[0]->motivo)->toBeNull()
        ->and($r[0]->uuid)->toBeNull();

    // Prospecto aún sin persona en B: también se detecta por documento.
    expect(app(VerificadorBloqueos::class)->verificarPorDocumento('curp', 'GOMA800202MDFRRR01', 'originacion'))->toHaveCount(1);

    // Empresa fuera del corporativo: no ve nada.
    personasEnEmpresa($ajena);
    $enAjena = registrarFisica(['curp' => 'GOMA800202MDFRRR01']);
    expect(app(VerificadorBloqueos::class)->verificar($enAjena->id, 'originacion'))->toBe([]);
});

it('un bloqueo de alcance empresa no se ve en otras empresas del corporativo', function () {
    $corp = Corporativo::create(['nombre' => 'Grupo', 'clave' => 'GRP2']);
    $a = Empresa::factory()->create(['corporativo_id' => $corp->id]);
    $b = Empresa::factory()->create(['corporativo_id' => $corp->id]);

    personasEnEmpresa($a);
    $this->bloqueos->bloquear(registrarFisica(['curp' => 'GOMA800202MDFRRR01']), TipoBloqueo::Impago, 'local');

    personasEnEmpresa($b);
    expect(app(VerificadorBloqueos::class)->verificar(registrarFisica(['curp' => 'GOMA800202MDFRRR01'])->id, 'originacion'))->toBe([]);
});

it('el bloqueo corporativo exige corporativo y documento', function () {
    $sinDoc = registrarFisica(['nombres' => 'Sin', 'curp' => null]);

    expect(fn () => $this->bloqueos->bloquear($sinDoc, TipoBloqueo::Fraude, 'x', alcance: AlcanceBloqueo::Corporativo))
        ->toThrow(ReglaNegocioPersonas::class);
});
