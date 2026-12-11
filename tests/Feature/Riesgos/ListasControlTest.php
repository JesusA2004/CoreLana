<?php

use App\Dominios\Personas\Servicios\VerificadorBloqueos;
use App\Dominios\Riesgos\Modelos\CoincidenciaLista;
use App\Dominios\Riesgos\Permisos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    $this->empresa = riesgosEmpresa();
    $this->oficial = usuarioConPermisos($this->empresa, permisosRiesgos());
    $this->h = encabezadosApi($this->oficial, $this->empresa);
    // Juan Pérez López (1990-01-01) y María Gómez Ruiz con CURP conocida.
    $this->juan = personaRiesgo();
    $this->maria = personaRiesgo(['nombres' => 'María', 'primer_apellido' => 'Gómez', 'segundo_apellido' => 'Ruiz', 'fecha_nacimiento' => '1980-02-02', 'curp' => 'GOMA800202MDFRRR01']);
    $this->pedro = personaRiesgo(['nombres' => 'Pedro', 'primer_apellido' => 'Pérez', 'segundo_apellido' => 'López', 'fecha_nacimiento' => '1975-05-05', 'curp' => 'HEMR750315HJCRRB02']);
});

function csvLista(): UploadedFile
{
    $csv = "\xEF\xBB\xBFnombre,fecha_nacimiento,curp,rfc,alias,referencia,pais,programa\n"
        ."\"PEREZ LOPEZ, JUAN\",01/01/1990,,,,OFAC-1,MX,SDNT\n"                  // nombre (orden distinto) + fecha ⇒ coincide con Juan
        ."Persona Totalmente Distinta,,GOMA800202MDFRRR01,,,OFAC-2,MX,SDNT\n"    // CURP ⇒ coincide con María aunque el nombre no
        ."Pedro Perez Lopez,1999-09-09,,,,OFAC-3,MX,SDNT\n"                    // nombre igual a Pedro pero fecha distinta ⇒ descartada
        ."Zacarías Quintanilla Ybarra,,,,,OFAC-4,MX,SDNT\n"                    // sin coincidencia
        .",1990-01-01,,,,OFAC-5,,\n"                                          // rechazada: sin nombre
        ."Fecha Mala,31/02/1990,,,,OFAC-6,,\n";                                // rechazada: fecha inválida

    return UploadedFile::fake()->createWithContent('sdn.csv', $csv);
}

it('importa CSV, guarda CURP solo como hash y criba con pg_trgm + documento', function () {
    $r = $this->withHeaders($this->h)->post('/api/v1/riesgos/listas-control', [
        'archivo' => csvLista(), 'tipo' => 'ofac', 'nombre' => 'SDN OFAC', 'fuente' => 'Descarga manual',
    ])->assertCreated();

    expect($r->json('data.total_registros'))->toBe(4)
        ->and($r->json('data.registros_rechazados'))->toBe(2)
        ->and(collect($r->json('data.errores'))->pluck('linea')->all())->toBe([6, 7])
        ->and($r->json('data.coincidencias_nuevas'))->toBe(2)
        ->and(json_encode(DB::table('registros_lista_control')->get()))->not->toContain('GOMA800202');

    $porPersona = CoincidenciaLista::query()->get()->keyBy('persona_id');
    expect($porPersona->keys()->sort()->values()->all())->toBe(collect([$this->juan->id, $this->maria->id])->sort()->values()->all())
        ->and($porPersona[$this->juan->id]->criterios)->toBe(['nombre', 'fecha_nacimiento'])
        ->and($porPersona[$this->maria->id]->criterios)->toBe(['curp'])
        ->and((string) $porPersona[$this->maria->id]->similitud)->toBe('1.0000')
        ->and(CoincidenciaLista::query()->where('estado', 'pendiente')->count())->toBe(2);

    // Re-cribar no duplica.
    $this->withHeaders($this->h)->postJson("/api/v1/riesgos/personas/{$this->juan->uuid}/cribado")->assertOk()->assertJsonPath('data.coincidencias_nuevas', 0);
});

it('confirmar una coincidencia crea el bloqueo PLD en Personas; descartar no', function () {
    $this->withHeaders($this->h)->post('/api/v1/riesgos/listas-control', ['archivo' => csvLista(), 'tipo' => 'ofac', 'nombre' => 'SDN'])->assertCreated();
    $deJuan = CoincidenciaLista::query()->where('persona_id', $this->juan->id)->firstOrFail();
    $deMaria = CoincidenciaLista::query()->where('persona_id', $this->maria->id)->firstOrFail();

    $this->withHeaders($this->h)->getJson('/api/v1/riesgos/coincidencias?estado=pendiente')->assertOk()->assertJsonCount(2, 'data');

    $r = $this->withHeaders($this->h)->postJson("/api/v1/riesgos/coincidencias/{$deMaria->uuid}/revisar", ['decision' => 'confirmada', 'comentario' => 'CURP idéntica verificada'])
        ->assertOk()->assertJsonPath('data.estado', 'confirmada');
    $this->withHeaders($this->h)->postJson("/api/v1/riesgos/coincidencias/{$deJuan->uuid}/revisar", ['decision' => 'descartada', 'comentario' => 'Homónimo, distinto domicilio'])
        ->assertOk()->assertJsonPath('data.bloqueo_uuid', null);

    $bloqueos = app(VerificadorBloqueos::class)->verificar($this->maria->id, 'originacion');
    expect($bloqueos)->toHaveCount(1)->and($bloqueos[0]->tipo)->toBe('pld')
        ->and($r->json('data.bloqueo_uuid'))->toBe($bloqueos[0]->uuid)
        ->and(app(VerificadorBloqueos::class)->verificar($this->juan->id, 'originacion'))->toBe([])
        ->and(DB::table('bloqueos_personas')->value('referencia_uuid'))->toBe($deMaria->uuid)
        ->and(DB::table('eventos_outbox')->where('tipo', 'riesgos.coincidencia_confirmada')->count())->toBe(1);

    $this->withHeaders($this->h)->postJson("/api/v1/riesgos/coincidencias/{$deMaria->uuid}/revisar", ['decision' => 'descartada', 'comentario' => 'otra vez'])->assertStatus(409);
});

it('revisar e importar exigen permisos específicos', function () {
    $lector = usuarioConPermisos($this->empresa, [Permisos::LISTA_VER, Permisos::COINCIDENCIA_VER]);
    $h = encabezadosApi($lector, $this->empresa);
    $this->withHeaders($h)->post('/api/v1/riesgos/listas-control', ['archivo' => csvLista(), 'tipo' => 'ofac', 'nombre' => 'SDN'])->assertForbidden();

    olvidarAutenticacion();
    $this->withHeaders($this->h)->post('/api/v1/riesgos/listas-control', ['archivo' => csvLista(), 'tipo' => 'ofac', 'nombre' => 'SDN'])->assertCreated();
    $c = CoincidenciaLista::query()->firstOrFail();

    olvidarAutenticacion();
    $this->withHeaders($h)->postJson("/api/v1/riesgos/coincidencias/{$c->uuid}/revisar", ['decision' => 'confirmada', 'comentario' => 'confirmo'])->assertForbidden();
    $this->withHeaders($h)->getJson('/api/v1/riesgos/listas-control')->assertOk()->assertJsonCount(1, 'data');
});

it('las listas y coincidencias de una empresa no cruzan a otra', function () {
    $this->withHeaders($this->h)->post('/api/v1/riesgos/listas-control', ['archivo' => csvLista(), 'tipo' => 'ofac', 'nombre' => 'SDN'])->assertCreated();

    $otra = riesgosEmpresa();
    personaRiesgo(); // mismo nombre y CURP en la otra empresa: no se criba contra la lista ajena
    $ajeno = usuarioConPermisos($otra, permisosRiesgos());
    $h = encabezadosApi($ajeno, $otra);

    expect($this->withHeaders($h)->getJson('/api/v1/riesgos/listas-control')->json('data'))->toBe([])
        ->and($this->withHeaders($h)->getJson('/api/v1/riesgos/coincidencias')->json('data'))->toBe([]);
});
