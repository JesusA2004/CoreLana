<?php

use App\Dominios\Grupos\Enums\CargoIntegrante;
use App\Dominios\Grupos\Enums\EstadoCiclo;
use App\Dominios\Grupos\Enums\EstadoGrupo;
use App\Dominios\Grupos\Excepciones\ErrorGrupos;
use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\Grupos\Modelos\IntegranteGrupo;
use App\Dominios\Grupos\Modelos\ParticipacionCiclo;
use App\Dominios\Grupos\Servicios\ServicioGrupos;
use App\Dominios\Personas\Acciones\GestionarBloqueos;
use App\Dominios\Personas\Enums\TipoBloqueo;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Grupos\Soporte\EscenarioGrupos as E;

require_once __DIR__.'/../Creditos/Soporte/apoyo.php';

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->servicio = app(ServicioGrupos::class);
    E::politica(3, 4);
});

it('forma un grupo con folio, reunión, ubicación, historial y evento', function () {
    $grupo = E::formar(null, ['latitud' => '19.432608', 'longitud' => '-99.133209']);

    expect($grupo->clave)->toBe('GS-000001')
        ->and($grupo->estado)->toBe(EstadoGrupo::Formacion)
        ->and($grupo->dia_reunion)->toBe(2)
        ->and(substr((string) $grupo->hora_reunion, 0, 5))->toBe('10:30')
        ->and($this->servicio->ubicacion($grupo))->toBe(['latitud' => '19.432608', 'longitud' => '-99.133209'])
        ->and(DB::table('historial_estado_grupo')->where('grupo_solidario_id', $grupo->id)->value('estado_nuevo'))->toBe('formacion')
        ->and(DB::table('eventos_outbox')->where('tipo', 'grupos.grupo_formado')->count())->toBe(1);

    expect(fn () => DB::transaction(fn () => DB::table('historial_estado_grupo')->delete()))->toThrow(QueryException::class);
});

it('una persona tiene a lo más una membresía activa en el mismo grupo (servicio y PostgreSQL)', function () {
    $grupo = E::formar();
    $persona = E::persona('M');
    $integrante = $this->servicio->agregarIntegrante($grupo, $persona, CargoIntegrante::Integrante, '2026-01-05');

    expect(fn () => $this->servicio->agregarIntegrante($grupo, $persona))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.integrante_duplicada'));
    expect(fn () => DB::transaction(fn () => DB::table('integrantes_grupo')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'grupo_solidario_id' => $grupo->id,
        'persona_id' => $persona->id, 'cargo' => 'integrante', 'fecha_alta' => '2026-01-06', 'ciclo_ingreso' => 1,
    ])))->toThrow(QueryException::class);

    // Tras la baja, la persona puede reingresar (nueva membresía; el historial se conserva).
    $this->servicio->quitarIntegrante($integrante, 'Cambio de domicilio', '2026-01-10');
    $this->servicio->agregarIntegrante($grupo, $persona, CargoIntegrante::Integrante, '2026-01-12');
    expect(IntegranteGrupo::query()->where('persona_id', $persona->id)->count())->toBe(2)
        ->and(IntegranteGrupo::query()->where('persona_id', $persona->id)->whereNull('fecha_baja')->count())->toBe(1);
});

it('no admite a una persona activa en otro grupo salvo que la política lo permita', function () {
    $persona = E::persona();
    $this->servicio->agregarIntegrante(E::formar(), $persona, CargoIntegrante::Integrante, '2026-01-05');

    expect(fn () => $this->servicio->agregarIntegrante(E::formar(), $persona))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.persona_en_otro_grupo'));

    DB::table('politicas_integrantes_grupo')->update(['permite_multiples_grupos' => true]);
    expect($this->servicio->agregarIntegrante(E::formar(), $persona, CargoIntegrante::Integrante, '2026-01-05')->activo())->toBeTrue();
});

it('los cargos directivos son únicos entre integrantes activas', function () {
    $grupo = E::formar();
    $presidenta = $this->servicio->agregarIntegrante($grupo, E::persona(), CargoIntegrante::Presidenta, '2026-01-05');
    $otra = $this->servicio->agregarIntegrante($grupo, E::persona(), CargoIntegrante::Integrante, '2026-01-05');

    expect(fn () => $this->servicio->agregarIntegrante($grupo, E::persona(), CargoIntegrante::Presidenta))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.cargo_ocupado'))
        ->and(fn () => $this->servicio->cambiarCargo($otra, CargoIntegrante::Presidenta))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.cargo_ocupado'));

    $this->servicio->cambiarCargo($presidenta, CargoIntegrante::Integrante);
    expect($this->servicio->cambiarCargo($otra, CargoIntegrante::Presidenta)->cargo)->toBe(CargoIntegrante::Presidenta);
});

it('respeta el mínimo para activar y el máximo para agregar integrantes', function () {
    $grupo = E::formar();
    $this->servicio->agregarIntegrante($grupo, E::persona(), CargoIntegrante::Integrante, '2026-01-05');
    $this->servicio->agregarIntegrante($grupo, E::persona(), CargoIntegrante::Integrante, '2026-01-05');

    expect(fn () => $this->servicio->cambiarEstado($grupo, EstadoGrupo::Activo, 'Intento con dos'))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.integrantes_insuficientes')->and($e->detalles)->toBe(['minimo' => 3, 'actuales' => 2]));

    $this->servicio->agregarIntegrante($grupo, E::persona(), CargoIntegrante::Integrante, '2026-01-05');
    expect(fn () => $this->servicio->cambiarEstado($grupo, EstadoGrupo::Activo, 'Sin mesa directiva'))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.sin_presidenta'));

    $this->servicio->agregarIntegrante($grupo, E::persona(), CargoIntegrante::Presidenta, '2026-01-05');
    expect($this->servicio->cambiarEstado($grupo, EstadoGrupo::Activo, 'Completo')->estado)->toBe(EstadoGrupo::Activo);

    expect(fn () => $this->servicio->agregarIntegrante($grupo, E::persona()))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.integrantes_excedidos'));
});

it('sin política de la empresa usa la configuración y luego el valor por omisión (5 a 30)', function () {
    DB::table('politicas_integrantes_grupo')->delete();
    $grupo = E::formar();

    expect($this->servicio->validarElegibilidad($grupo)->limites->aArreglo())
        ->toBe(['minimo' => 5, 'maximo' => 30, 'permite_multiples_grupos' => false, 'origen' => 'omision']);

    config(['grupos.limites.grupal' => ['minimo' => 2, 'maximo' => 10]]);
    expect($this->servicio->validarElegibilidad($grupo)->limites->origen)->toBe('configuracion')
        ->and($this->servicio->validarElegibilidad($grupo)->limites->minimo)->toBe(2);
});

it('una integrante con bloqueo vigente hace inelegible al grupo y no se admite como nueva', function () {
    [$grupo, $personas] = E::grupoActivo(3);
    expect($this->servicio->validarElegibilidad($grupo)->elegible)->toBeTrue();

    $bloqueos = app(GestionarBloqueos::class);
    $bloqueos->bloquear($personas[1], TipoBloqueo::Impago, 'Adeudo vencido en crédito anterior');

    $r = $this->servicio->validarElegibilidad($grupo);
    $integrante = IntegranteGrupo::query()->where('persona_id', $personas[1]->id)->first();
    expect($r->elegible)->toBeFalse()
        ->and($r->motivos)->toBe(['integrantes_bloqueadas'])
        ->and($r->bloqueadas[0]['integrante_uuid'])->toBe($integrante->uuid)
        ->and($r->bloqueadas[0]['bloqueos'][0]['tipo'])->toBe('impago');

    expect(fn () => $this->servicio->iniciarCiclo($grupo, '2026-02-01'))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.grupo_no_elegible'));

    $nueva = E::persona();
    $bloqueos->bloquear($nueva, TipoBloqueo::Fraude, 'Documentos apócrifos');
    expect(fn () => $this->servicio->agregarIntegrante($grupo, $nueva))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.persona_bloqueada'));
});

it('recorre el ciclo de vida: iniciar, bloquear cambios, cerrar, reiniciar, cancelar y disolver', function () {
    // Créditos reales: ciclos_grupo / participaciones_ciclo tienen FK compuesta a creditos.
    [$creditoGrupal, $creditoIndividual] = creditosRealesEn($this, $this->empresa, 2);
    [$grupo, $personas] = E::grupoActivo(3);

    $ciclo1 = $this->servicio->iniciarCiclo($grupo, '2026-02-01');
    expect($ciclo1->numero)->toBe(1)
        ->and($ciclo1->estado)->toBe(EstadoCiclo::Abierto)
        ->and($ciclo1->integrantes_al_inicio)->toBe(3)
        ->and(ParticipacionCiclo::query()->where('ciclo_grupo_id', $ciclo1->id)->count())->toBe(3)
        ->and($grupo->refresh()->ciclo_actual)->toBe(1);

    expect(fn () => $this->servicio->iniciarCiclo($grupo, '2026-02-02'))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->detalles['motivos'])->toContain('ciclo_abierto'))
        ->and(fn () => $this->servicio->agregarIntegrante($grupo, E::persona()))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.ciclo_abierto'))
        ->and(fn () => $this->servicio->cambiarEstado($grupo, EstadoGrupo::Disuelto, 'Intento con ciclo abierto'))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.ciclo_abierto'));

    $integranteId = IntegranteGrupo::query()->where('persona_id', $personas[0]->id)->value('id');
    expect(fn () => $this->servicio->asociarCreditos($ciclo1, 999999999))->toThrow(QueryException::class)
        ->and(fn () => $this->servicio->asociarCreditos($ciclo1, null, [$integranteId => 999999999]))->toThrow(QueryException::class);
    $this->servicio->asociarCreditos($ciclo1, $creditoGrupal, [$integranteId => $creditoIndividual]);
    expect(ParticipacionCiclo::query()->where('integrante_grupo_id', $integranteId)->value('credito_id'))->toBe($creditoIndividual)
        ->and($ciclo1->refresh()->credito_grupal_id)->toBe($creditoGrupal);

    $this->servicio->cerrarCiclo($ciclo1, '2026-06-01');
    expect($ciclo1->refresh()->estado)->toBe(EstadoCiclo::Cerrado);

    $nueva = $this->servicio->agregarIntegrante($grupo, E::persona(), CargoIntegrante::Integrante, '2026-06-02');
    expect($nueva->ciclo_ingreso)->toBe(2);

    expect(fn () => $this->servicio->iniciarCiclo($grupo, '2026-05-01'))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.fecha_invalida'));
    $ciclo2 = $this->servicio->iniciarCiclo($grupo, '2026-06-03');
    expect($ciclo2->numero)->toBe(2)->and($ciclo2->integrantes_al_inicio)->toBe(4);

    expect(fn () => $this->servicio->cerrarCiclo($ciclo2, '2026-06-04', null, true))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.motivo_requerido'));
    $this->servicio->cerrarCiclo($ciclo2, '2026-06-04', 'Crédito no autorizado por comité', true);
    expect($ciclo2->refresh()->estado)->toBe(EstadoCiclo::Cancelado);

    $disuelto = $this->servicio->cambiarEstado($grupo, EstadoGrupo::Disuelto, 'El grupo decidió separarse', null, '2026-07-01');
    expect($disuelto->estado)->toBe(EstadoGrupo::Disuelto)
        ->and($disuelto->fecha_disolucion->toDateString())->toBe('2026-07-01')
        ->and(IntegranteGrupo::query()->where('grupo_solidario_id', $grupo->id)->whereNull('fecha_baja')->count())->toBe(0)
        ->and(fn () => $this->servicio->cambiarEstado($grupo, EstadoGrupo::Activo, 'Reactivar'))
        ->toThrow(fn (ErrorGrupos $e) => expect($e->codigo)->toBe('grupos.transicion_invalida'));

    expect(DB::table('historial_estado_grupo')->where('grupo_solidario_id', $grupo->id)->orderBy('id')->pluck('estado_nuevo')->all())
        ->toBe(['formacion', 'activo', 'disuelto']);
});

it('cuenta hombres y mujeres activas desde el sexo de Personas (sin almacenarlo)', function () {
    DB::table('politicas_integrantes_grupo')->delete();
    E::politica(1, 10, true);
    $grupo = E::formar();
    $mujeres = [];
    foreach (['M', 'M', 'M', 'H', 'H', null] as $sexo) {
        $i = $this->servicio->agregarIntegrante($grupo, E::persona($sexo), CargoIntegrante::Integrante, '2026-01-05');
        if ($sexo === 'M') {
            $mujeres[] = $i;
        }
    }

    expect($this->servicio->conteoPorSexo($grupo)->aArreglo())->toBe(['hombres' => 2, 'mujeres' => 3, 'otros' => 0, 'sin_dato' => 1, 'total' => 6]);

    $this->servicio->quitarIntegrante($mujeres[0], 'Renuncia voluntaria', '2026-01-20');
    $otro = E::formar();
    $conteos = $this->servicio->conteosPorSexo([$grupo->id, $otro->id]);
    expect($conteos[$grupo->id]->mujeres)->toBe(2)
        ->and($conteos)->not->toHaveKey($otro->id)
        ->and($this->servicio->conteoPorSexo($otro)->total())->toBe(0);
});

it('aísla los grupos por empresa', function () {
    $grupo = E::formar();
    $otra = E::empresa();

    expect(GrupoSolidario::query()->whereKey($grupo->id)->exists())->toBeFalse()
        ->and(fn () => $this->servicio->agregarIntegrante($grupo, E::persona()))->toThrow(Throwable::class);
});
