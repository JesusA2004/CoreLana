<?php

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Acciones\ConcluirInvestigacion;
use App\Dominios\Originacion\Acciones\DictaminarSolicitud;
use App\Dominios\Originacion\Acciones\EnviarARevision;
use App\Dominios\Originacion\Acciones\EvaluarSolicitud;
use App\Dominios\Originacion\Acciones\GestionarVisitas;
use App\Dominios\Originacion\Acciones\RegistrarEstudioSocioeconomico;
use App\Dominios\Originacion\Acciones\ValidarMesaControl;
use App\Dominios\Originacion\Modelos\EvaluacionCrediticia;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Personas\Modelos\Consentimiento;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\CatalogoProveedorBuro;
use App\Dominios\Riesgos\Modelos\ConfiguracionBuroEmpresa;
use App\Dominios\Riesgos\Modelos\ConsultaBuro;
use App\Dominios\Riesgos\Modelos\EvaluacionRiesgo;
use App\Dominios\Riesgos\Modelos\PoliticaRiesgo;
use App\Dominios\Riesgos\Servicios\ServicioPoliticasRiesgo;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require_once __DIR__.'/../Creditos/Soporte/apoyo.php';

/*
| Integración Originación ↔ Riesgos (evaluación + buró), Fondeo/Grupos/Rutas (FK y uuid) y Créditos
| (la fuente y el grupo pasan al crédito). Resultados esperados calculados a mano en cada caso.
*/

beforeEach(function () {
    $this->ctx = prepararCreditos($this);
    $this->cliente = clienteOriginacion($this->ctx['sucursal']);
});

/** Lleva la solicitud hasta en_analisis (estudio con disponible 10,000 y visita positiva). */
function hastaAnalisisRiesgo(SolicitudCredito $s, User $u): void
{
    app(EnviarARevision::class)->ejecutar($s, $u);
    app(ValidarMesaControl::class)->ejecutar($s, $u);
    app(RegistrarEstudioSocioeconomico::class)->ejecutar($s, [
        'ingreso_principal_mensual' => '15000.00', 'otros_ingresos_mensuales' => '0.00', 'gastos_familiares_mensuales' => '5000.00',
        'renta_vivienda_mensual' => '0.00', 'pagos_deudas_mensuales' => '0.00', 'otros_egresos_mensuales' => '0.00', 'fuente_ingresos' => 'negocio_propio',
    ], $u);
    $visitas = app(GestionarVisitas::class);
    $v = $visitas->programar($s, ['tipo' => 'domicilio', 'programada_para' => now()->addDay()->toIso8601String(), 'investigador_usuario_id' => $u->id], $u);
    $visitas->registrarResultado($v, ['resultado' => 'positiva'], $u);
    app(ConcluirInvestigacion::class)->ejecutar($s, $u);
}

/** Política del producto (prevalece sobre la general): score ≥ 600, si no, rechazar. */
function politicaScoreProducto(array $ctx): PoliticaRiesgo
{
    $servicio = app(ServicioPoliticasRiesgo::class);
    $p = $servicio->crear(['clave' => 'producto-score', 'nombre' => 'Score mínimo', 'producto_crediticio_id' => $ctx['producto']->id, 'reglas' => [
        ['clave' => 'score_minimo', 'variable' => 'score', 'operador' => '>=', 'valor' => '600', 'resultado_incumplimiento' => 'rechazar', 'explicacion' => 'Score menor al mínimo de 600.'],
        ['clave' => 'lista', 'variable' => 'en_lista_control', 'operador' => '=', 'valor' => '0', 'resultado_incumplimiento' => 'rechazar', 'explicacion' => 'Persona en lista de control.'],
    ]], $ctx['usuario']->id);

    return $servicio->publicar($p, $ctx['usuario']->id);
}

function consentimientoBuroPersona(int $personaId, ?CarbonImmutable $otorgado = null): Consentimiento
{
    return Consentimiento::create([
        'persona_id' => $personaId, 'tipo' => 'consulta_buro', 'version_texto' => 'v1',
        'hash_texto' => hash('sha256', 'Autorizo la consulta de mi historial crediticio'), 'medio' => 'firma_autografa',
        'otorgado_en' => $otorgado ?? CarbonImmutable::now()->subDay(),
    ]);
}

function configuracionBuroHttpOriginacion(): ConfiguracionBuroEmpresa
{
    return ConfiguracionBuroEmpresa::create([
        'proveedor_buro_id' => CatalogoProveedorBuro::query()->where('clave', 'buro_de_credito')->value('id'),
        'ambiente' => 'sandbox',
        'endpoint_base' => 'https://apigateway.burodecredito.com.mx',
        'credenciales_cifradas' => ['api_key' => 'k', 'usuario' => 'u', 'contrasena' => 'c'],
        'limite_consultas_dia' => 100,
        'costo_consulta' => '20.00',
        'ventana_reutilizacion_dias' => 30,
    ]);
}

it('la evaluación guarda el resultado de Riesgos (política, motivos, score, consulta) y dictamen lo ve', function () {
    $c = $this->ctx;
    $politica = politicaScoreProducto($c);
    $s = capturar($this->cliente, $c['producto'], $c['sucursal'], $c['usuario']);
    hastaAnalisisRiesgo($s, $c['usuario']);

    // Consulta previa ya concluida (sin llamar a un proveedor): score 580.
    $config = ConfiguracionBuroEmpresa::create([
        'proveedor_buro_id' => CatalogoProveedorBuro::query()->where('clave', 'simulador')->value('id'), 'ambiente' => 'sandbox',
        'activo' => true, 'limite_consultas_dia' => 100, 'costo_consulta' => '0', 'ventana_reutilizacion_dias' => 30,
    ]);
    $consulta = new ConsultaBuro([
        'folio' => 'BURT'.Str::upper(Str::random(8)), 'persona_id' => $s->persona_id, 'proveedor_buro_id' => $config->proveedor_buro_id,
        'configuracion_buro_empresa_id' => $config->id, 'ambiente' => 'sandbox', 'tipo' => 'informe_completo',
        'consentimiento_id' => consentimientoBuroPersona($s->persona_id)->id, 'solicitada_por' => $c['usuario']->id, 'estado' => 'exitosa',
        'score' => 580, 'alertas' => [], 'costo' => '0', 'solicitada_en' => CarbonImmutable::now(), 'respondida_en' => CarbonImmutable::now(),
    ]);
    $consulta->save();

    $e = app(EvaluarSolicitud::class)->ejecutar($s, $c['usuario']);

    // A mano: 580 < 600 ⇒ rechazar (motivo score_minimo); sin lista ⇒ cumple. Pre-scoring sin reglas,
    // capacidad cumple (disponible 10,000) y puntaje 0 ≥ 0 ⇒ aprobar. Sugerencia = la más severa = rechazar.
    expect($e->resultado_riesgo->value)->toBe('rechazar')
        ->and($e->decision_reglas->value)->toBe('aprobar')
        ->and($e->decision_sugerida->value)->toBe('rechazar')
        ->and($e->politica_riesgo_id)->toBe($politica->id)
        ->and($e->politica_riesgo_clave)->toBe('producto-score')
        ->and($e->politica_riesgo_version)->toBe(1)
        ->and($e->score_buro)->toBe(580)
        ->and($e->consulta_buro_id)->toBe($consulta->id)
        ->and(collect($e->motivos_riesgo)->pluck('clave')->all())->toBe(['score_minimo'])
        ->and($e->motivos_riesgo[0])->toMatchArray(['observado' => '580', 'umbral' => '600', 'resultado' => 'rechazar', 'explicacion' => 'Score menor al mínimo de 600.']);
    /** @var EvaluacionRiesgo $er */
    $er = EvaluacionRiesgo::query()->findOrFail($e->evaluacion_riesgo_id);
    expect($er->solicitud_credito_id)->toBe($s->id)->and($er->resultado->value)->toBe('rechazar');

    // La sugerencia no cambia el estado: el dictamen humano decide y ve el resultado de Riesgos.
    $analista = usuarioOriginacion($c['empresa']);
    app(DictaminarSolicitud::class)->ejecutar($s, ['recomendacion' => 'aprobar', 'justificacion' => 'Score bajo compensado por garantía y visita.'], $analista);
    $r = $this->getJson("/api/v1/originacion/solicitudes/{$s->uuid}")->assertOk();
    expect($r->json('data.evaluaciones.0.riesgo'))->toMatchArray([
        'resultado' => 'rechazar', 'score_buro' => 580, 'consulta_buro' => $consulta->uuid, 'evaluacion_riesgo' => $er->uuid,
        'politica' => ['uuid' => $politica->uuid, 'clave' => 'producto-score', 'version' => 1],
    ])->and($r->json('data.evaluaciones.0.decision_sugerida'))->toBe('rechazar')
        ->and($r->json('data.dictamen.evaluacion.uuid'))->toBe($e->uuid)
        ->and($r->json('data.dictamen.evaluacion.riesgo.motivos.0.clave'))->toBe('score_minimo')
        ->and($r->json('data.evaluaciones.0'))->not->toHaveKey('consulta_buro_id');

    // Inmutable.
    expect(fn () => DB::transaction(fn () => DB::update("UPDATE evaluaciones_crediticias SET resultado_riesgo = 'aprobar' WHERE id = ?", [$e->id])))
        ->toThrow(QueryException::class);
});

it('sin política de riesgo publicada la evaluación falla cerrado', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $c['producto'], $c['sucursal'], $c['usuario']);
    hastaAnalisisRiesgo($s, $c['usuario']);
    app(ServicioPoliticasRiesgo::class)->retirar(PoliticaRiesgo::query()->where('estado', 'publicada')->firstOrFail());

    expect(fn () => app(EvaluarSolicitud::class)->ejecutar($s, $c['usuario']))->toThrow(ErrorRiesgos::class);
    expect(EvaluacionCrediticia::query()->where('solicitud_credito_id', $s->id)->count())->toBe(0);
});

it('ADR 0006: buró se consulta FUERA de transacción y sin locks; la evaluación usa esa consulta', function () {
    $c = $this->ctx;
    politicaScoreProducto($c);
    configuracionBuroHttpOriginacion();
    $s = capturar($this->cliente, $c['producto'], $c['sucursal'], $c['usuario']);
    hastaAnalisisRiesgo($s, $c['usuario']);
    $base = DB::transactionLevel();

    $observado = [];
    Http::fake(function () use (&$observado) {
        $observado[] = [
            'nivel' => DB::transactionLevel(),
            // Ningún lock de fila (solicitud, configuración) retenido por esta sesión mientras se espera al proveedor.
            'locks' => (int) DB::selectOne("SELECT count(*) AS n FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'tuple'")->n,
            'pendiente' => ConsultaBuro::query()->where('estado', 'pendiente')->count(),
        ];

        return Http::response(['respuesta' => ['persona' => ['scoreBuroCredito' => [['valorScore' => 640]], 'cuentas' => []]]]);
    });

    // Sin consentimiento previo: no se llama al proveedor.
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/evaluar", ['consultar_buro' => true])
        ->assertStatus(409)->assertJsonPath('codigo', 'sin_consentimiento_buro');
    // Consentimiento posterior a la consulta: Riesgos falla cerrado.
    $posterior = consentimientoBuroPersona($s->persona_id, CarbonImmutable::now()->addHour());
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/evaluar", ['consultar_buro' => true, 'consentimiento' => $posterior->uuid])
        ->assertStatus(422)->assertJsonPath('error.codigo', 'riesgos.consentimiento_posterior');
    expect(ConsultaBuro::count())->toBe(0)->and($observado)->toBe([]);

    consentimientoBuroPersona($s->persona_id);

    $r = $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/evaluar", ['consultar_buro' => true])->assertCreated();

    /** @var ConsultaBuro $consulta */
    $consulta = ConsultaBuro::query()->sole();
    // A mano: 640 ≥ 600 y sin lista ⇒ aprobar sin motivos.
    expect($observado)->toHaveCount(1)
        ->and($observado[0])->toBe(['nivel' => $base, 'locks' => 0, 'pendiente' => 1])
        ->and($consulta->estado->value)->toBe('exitosa')
        ->and($consulta->solicitud_credito_id)->toBe($s->id)
        ->and($r->json('data.consulta_buro'))->toBe($consulta->uuid)
        ->and($r->json('data.riesgo.score_buro'))->toBe(640)
        ->and($r->json('data.riesgo.resultado'))->toBe('aprobar')
        ->and($r->json('data.riesgo.motivos'))->toBe([])
        ->and($r->json('data.decision_sugerida'))->toBe('aprobar');

    // Dentro de una transacción ajena, la consulta se rechaza antes de llamar al proveedor.
    expect(fn () => DB::transaction(fn () => app(EvaluarSolicitud::class)->ejecutar($s, $c['usuario'], true)))->toThrow(LogicException::class);
    expect($observado)->toHaveCount(1);
});

it('API solo con uuid: fuente de fondeo, grupo y ruta se aceptan y exponen por uuid, nunca por id', function () {
    $c = $this->ctx;
    $fuente = FuenteFondeo::factory()->capitalPropio()->create();
    $grupo = GrupoSolidario::factory()->create(['sucursal_id' => $c['sucursal']->id]);
    $ruta = Ruta::factory()->enSucursal($c['sucursal'])->create();

    $r = $this->postJson('/api/v1/originacion/solicitudes', payloadSolicitud($this->cliente, $c['producto'], $c['sucursal'], [
        'fuente_fondeo_uuid' => $fuente->uuid, 'grupo_uuid' => $grupo->uuid, 'ruta_uuid' => $ruta->uuid,
        'fuente_fondeo_id' => 999, // ignorado: los ids internos no son entrada válida
    ]), claveIdem())->assertCreated()
        ->assertJsonPath('data.fuente_fondeo_uuid', $fuente->uuid)
        ->assertJsonPath('data.grupo_uuid', $grupo->uuid)
        ->assertJsonPath('data.ruta_uuid', $ruta->uuid);
    expect($r->json('data'))->not->toHaveKeys(['id', 'fuente_fondeo_id', 'grupo_id', 'ruta_id']);
    /** @var SolicitudCredito $s */
    $s = SolicitudCredito::query()->where('uuid', $r->json('data.uuid'))->firstOrFail();
    expect($s->fuente_fondeo_id)->toBe($fuente->id)->and($s->grupo_id)->toBe($grupo->id)->and($s->ruta_id)->toBe($ruta->id);

    // Listado (precarga sin N+1) y detalle.
    $this->getJson('/api/v1/originacion/solicitudes')->assertOk()->assertJsonPath('data.0.fuente_fondeo_uuid', $fuente->uuid);
    $this->getJson("/api/v1/originacion/solicitudes/{$s->uuid}")->assertOk()->assertJsonPath('data.ruta_uuid', $ruta->uuid);

    // Edición en captura: quitar el grupo, cambiar ruta; un id numérico no es uuid ⇒ 422.
    $otraRuta = Ruta::factory()->enSucursal($c['sucursal'])->create();
    $this->patchJson("/api/v1/originacion/solicitudes/{$s->uuid}", ['grupo_uuid' => null, 'ruta_uuid' => $otraRuta->uuid])
        ->assertOk()->assertJsonPath('data.grupo_uuid', null)->assertJsonPath('data.ruta_uuid', $otraRuta->uuid);
    $this->patchJson("/api/v1/originacion/solicitudes/{$s->uuid}", ['ruta_uuid' => $ruta->id])->assertUnprocessable()->assertJsonValidationErrors('ruta_uuid');

    // Reglas: ruta de otra sucursal y fuente suspendida se rechazan.
    $rutaAjena = Ruta::factory()->enSucursal(Sucursal::factory()->create())->create();
    $this->patchJson("/api/v1/originacion/solicitudes/{$s->uuid}", ['ruta_uuid' => $rutaAjena->uuid])->assertUnprocessable();
    $suspendida = FuenteFondeo::factory()->create(['estado' => 'suspendida']);
    $this->postJson('/api/v1/originacion/solicitudes', payloadSolicitud(clienteOriginacion($c['sucursal']), $c['producto'], $c['sucursal'], ['fuente_fondeo_uuid' => $suspendida->uuid]), claveIdem())
        ->assertUnprocessable();
});

it('integridad multiempresa: una fuente o grupo de otra empresa se rechaza en la API y en PostgreSQL', function () {
    $c = $this->ctx;
    $otra = Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($otra->id);
    $fuenteAjena = FuenteFondeo::factory()->capitalPropio()->create();
    $grupoAjeno = GrupoSolidario::factory()->create();
    $rutaAjena = Ruta::factory()->create();
    app(ContextoEmpresa::class)->establecer($c['empresa']->id);

    $this->postJson('/api/v1/originacion/solicitudes', payloadSolicitud($this->cliente, $c['producto'], $c['sucursal'], ['fuente_fondeo_uuid' => $fuenteAjena->uuid]), claveIdem())
        ->assertUnprocessable()->assertJsonValidationErrors('fuente_fondeo_uuid');
    $this->postJson('/api/v1/originacion/solicitudes', payloadSolicitud($this->cliente, $c['producto'], $c['sucursal'], ['grupo_uuid' => $grupoAjeno->uuid]), claveIdem())
        ->assertUnprocessable()->assertJsonValidationErrors('grupo_uuid');

    // Aunque alguien salte la aplicación, la FK compuesta (empresa_id, ...) lo impide.
    $s = capturar($this->cliente, $c['producto'], $c['sucursal'], $c['usuario']);
    foreach (['fuente_fondeo_id' => $fuenteAjena->id, 'grupo_id' => $grupoAjeno->id, 'ruta_id' => $rutaAjena->id] as $columna => $id) {
        expect(fn () => DB::transaction(fn () => DB::table('solicitudes_credito')->where('id', $s->id)->update([$columna => $id])))
            ->toThrow(QueryException::class);
    }
    expect(fn () => DB::transaction(fn () => DB::table('solicitudes_credito')->where('id', $s->id)->update(['fuente_fondeo_id' => 987654321])))
        ->toThrow(QueryException::class);
});

it('expone la elegibilidad de fuentes de fondeo para la solicitud (AsignadorFuenteFondeo)', function () {
    $c = $this->ctx;
    $propia = FuenteFondeo::factory()->capitalPropio()->create(['clave' => 'PROPIO']);
    FuenteFondeo::factory()->capitalPropio()->create(['clave' => 'CHICA', 'monto_maximo_credito' => '5000.00', 'prioridad' => 10]);
    $s = capturar($this->cliente, $c['producto'], $c['sucursal'], $c['usuario'], ['fuente_fondeo_id' => $propia->id]);

    $r = $this->getJson("/api/v1/originacion/solicitudes/{$s->uuid}/fuentes-fondeo")->assertOk();
    $porClave = collect($r->json('data'))->keyBy('clave');
    // Monto 10,000 > máximo 5,000 ⇒ CHICA no elegible por monto_maximo; PROPIO sin criterios ⇒ elegible.
    expect($porClave['CHICA'])->toMatchArray(['elegible' => false, 'motivos' => ['monto_maximo'], 'seleccionada' => false])
        ->and($porClave['PROPIO'])->toMatchArray(['elegible' => true, 'motivos' => [], 'seleccionada' => true]);
});

it('la fuente de fondeo, el grupo y la ruta pasan de la solicitud al crédito', function () {
    $c = $this->ctx;
    $fuente = FuenteFondeo::factory()->capitalPropio()->create();
    $grupo = GrupoSolidario::factory()->create(['sucursal_id' => $c['sucursal']->id]);
    $ruta = Ruta::factory()->enSucursal($c['sucursal'])->create();

    $credito = creditoPendiente($c, ['fuente_fondeo_id' => $fuente->id, 'grupo_id' => $grupo->id, 'ruta_id' => $ruta->id]);

    /** @var Credito $credito */
    $credito = $credito->fresh();
    expect($credito->fuente_fondeo_id)->toBe($fuente->id)
        ->and($credito->grupo_id)->toBe($grupo->id)
        ->and($credito->ruta_id)->toBe($ruta->id)
        ->and((int) DB::table('condiciones_aprobadas')->where('id', $credito->condiciones_aprobadas_id)->value('fuente_fondeo_id'))->toBe($fuente->id);
});
