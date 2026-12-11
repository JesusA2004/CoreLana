<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Modelos\BloqueoPersona;
use App\Dominios\Personas\Modelos\Colaborador;
use App\Dominios\Personas\Modelos\Documento;
use App\Dominios\Personas\Modelos\IntegracionPeople;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/ayudantes.php';

describe('documentos', function () {
    beforeEach(function () {
        Storage::fake('documentos_prueba');
        config(['personas.documentos.disco' => 'documentos_prueba']);
    });

    it('sube un documento bajo la ruta de empresa/persona con hash y entrega URL temporal auditada', function () {
        actuarComoUsuarioPersonas($this);
        $empresa = Empresa::first();
        $p = registrarFisica();
        $archivo = UploadedFile::fake()->create('ine.pdf', 120, 'application/pdf');

        $r = $this->postJson("/api/v1/personas/{$p->uuid}/documentos", ['tipo' => 'identificacion_oficial', 'archivo' => $archivo])->assertCreated();

        $doc = Documento::first();
        expect($doc->ruta)->toStartWith("empresas/{$empresa->uuid}/personas/{$p->uuid}/documentos/")
            ->and($doc->hash_sha256)->toBe(hash_file('sha256', $archivo->getRealPath()))
            ->and($r->json('data'))->not->toHaveKey('ruta');
        Storage::disk('documentos_prueba')->assertExists($doc->ruta);

        $this->getJson("/api/v1/documentos/{$doc->uuid}/descarga")->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        expect(DB::table('bitacoras_auditoria')->where('accion', 'personas.documento.descargado')->count())->toBe(1);
    });

    it('rechaza tipos de archivo no permitidos y archivos demasiado grandes', function () {
        actuarComoUsuarioPersonas($this);
        $p = registrarFisica();

        $this->postJson("/api/v1/personas/{$p->uuid}/documentos", ['tipo' => 'otro', 'archivo' => UploadedFile::fake()->create('x.exe', 10, 'application/x-msdownload')])
            ->assertUnprocessable()->assertJsonValidationErrors('archivo');
        $this->postJson("/api/v1/personas/{$p->uuid}/documentos", ['tipo' => 'otro', 'archivo' => UploadedFile::fake()->create('g.pdf', 20000, 'application/pdf')])
            ->assertUnprocessable()->assertJsonValidationErrors('archivo');
    });

    it('quien sube un documento no puede validarlo; otro usuario sí', function () {
        $subio = actuarComoUsuarioPersonas($this);
        $p = registrarFisica();
        $this->postJson("/api/v1/personas/{$p->uuid}/documentos", ['tipo' => 'curp', 'archivo' => UploadedFile::fake()->create('c.pdf', 10, 'application/pdf')])->assertCreated();
        $doc = Documento::first();

        $this->postJson("/api/v1/documentos/{$doc->uuid}/validacion", ['resultado' => 'validado'])->assertForbidden();

        Sanctum::actingAs(User::factory()->create());
        $this->postJson("/api/v1/documentos/{$doc->uuid}/validacion", ['resultado' => 'validado'])->assertOk()->assertJsonPath('data.estado', 'validado');
        expect($doc->fresh()->validado_por)->not->toBe($subio->id);
    });
});

describe('registro de cliente por QR (API pública)', function () {
    beforeEach(function () {
        $this->usuario = actuarComoUsuarioPersonas($this);
        $this->empresa = Empresa::first();
        $this->persona = registrarFisica(['fecha_nacimiento' => '1990-01-01']);
        $this->cliente = app(GestionarRoles::class)->altaCliente($this->persona);
        creditosFalsos([$this->cliente->id]);
    });

    it('el gestor emite la invitación (no-store), la app valida y completa una sola vez', function () {
        $emision = $this->postJson("/api/v1/clientes/{$this->cliente->uuid}/invitaciones")
            ->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        parse_str((string) parse_url($emision->json('data.url'), PHP_URL_QUERY), $q);
        expect($emision->json('data.qr_svg'))->toContain('<svg');

        $this->postJson('/api/v1/registro-cliente/validar', ['token' => $q['token'], 'empresa_uuid' => $this->empresa->uuid])
            ->assertOk()->assertJsonPath('data.valida', true)->assertJsonPath('data.codigo_corto', $q['codigo']);

        $cuerpo = ['token' => $q['token'], 'empresa_uuid' => $this->empresa->uuid, 'correo' => 'ana@correo.mx',
            'password' => 'ClaveSegura-2026', 'password_confirmation' => 'ClaveSegura-2026', 'fecha_nacimiento' => '1990-01-01',
            'dispositivo' => ['id' => 'abc-123', 'plataforma' => 'android']];
        $this->postJson('/api/v1/registro-cliente/completar', $cuerpo)->assertCreated()->assertJsonPath('data.repetida', false);
        $this->postJson('/api/v1/registro-cliente/completar', $cuerpo)->assertOk()->assertJsonPath('data.repetida', true);
        $this->postJson('/api/v1/registro-cliente/completar', ['dispositivo' => ['id' => 'otro']] + $cuerpo)->assertStatus(410);

        expect(User::where('tipo_usuario', 'cliente')->count())->toBe(1);
    });

    it('sin crédito vigente la emisión se rechaza con 422', function () {
        creditosFalsos([]);
        $this->postJson("/api/v1/clientes/{$this->cliente->uuid}/invitaciones")->assertUnprocessable();
    });

    it('limita la tasa de intentos por IP (fuerza bruta de tokens)', function () {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/v1/registro-cliente/validar', ['token' => Str::random(64), 'empresa_uuid' => $this->empresa->uuid])->assertNotFound();
        }

        $this->postJson('/api/v1/registro-cliente/validar', ['token' => Str::random(64), 'empresa_uuid' => $this->empresa->uuid])->assertStatus(429);
    });

    it('revocar invitación exige permiso', function () {
        $e = $this->postJson("/api/v1/clientes/{$this->cliente->uuid}/invitaciones")->assertCreated();
        autorizadorFalso(['personas.invitacion.revocar']);

        $this->postJson('/api/v1/invitaciones/'.$e->json('data.invitacion.uuid').'/revocar', ['motivo' => 'Entregada por error'])->assertForbidden();
    });
});

describe('webhook de People', function () {
    beforeEach(function () {
        $this->empresa = personasEnEmpresa();
        IntegracionPeople::create(['people_empresa_id' => 2]);
        config(['services.people.token' => 'ppl_int_x', 'services.people.base_url' => 'https://people.test/api/integracion/v1', 'services.people.webhook_secreto' => 'secreto-webhook']);
        Http::preventStrayRequests();
        Http::fake(['people.test/*' => Http::response(['data' => [
            'id' => 900, 'numero_empleado' => 'MRL-900', 'nombres' => 'Pedro', 'apellidos' => 'Luna Mar', 'activo' => true,
            'estatus' => ['valor' => 'activo', 'etiqueta' => 'Activo'], 'fecha_ingreso' => '2025-01-01', 'fecha_baja' => null,
            'puesto' => ['id' => 1, 'nombre' => 'Cajero'], 'identificacion' => ['curp' => 'LUMP800101HDFNRD02'],
        ]])]);
        $this->enviar = function (array $cuerpo, ?string $secreto = 'secreto-webhook', ?int $ts = null) {
            $json = json_encode($cuerpo);
            $ts ??= time();

            return $this->call('POST', "/api/v1/integraciones/people/webhook/{$this->empresa->uuid}", [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_PEOPLE_TIMESTAMP' => (string) $ts,
                'HTTP_X_PEOPLE_FIRMA' => 'sha256='.hash_hmac('sha256', $ts.'.'.$json, (string) $secreto),
            ], $json);
        };
    });

    it('rechaza firmas inválidas y marcas de tiempo viejas', function () {
        $cuerpo = ['evento' => 'colaborador.actualizado', 'id_evento' => (string) Str::uuid(), 'colaborador_id' => 900];

        ($this->enviar)($cuerpo, 'otro-secreto')->assertUnauthorized();
        ($this->enviar)($cuerpo, 'secreto-webhook', time() - 3600)->assertUnauthorized();
        Http::assertNothingSent();
    });

    it('procesa un evento firmado una sola vez por id_evento', function () {
        $cuerpo = ['evento' => 'colaborador.actualizado', 'id_evento' => (string) Str::uuid(), 'colaborador_id' => 900];

        ($this->enviar)($cuerpo)->assertOk()->assertJsonPath('data.procesado', true);
        ($this->enviar)($cuerpo)->assertOk()->assertJsonPath('data.repetido', true);

        Http::assertSentCount(1);
        expect(Colaborador::where('people_id', 900)->count())->toBe(1);
    });
});

describe('colaboradores, bloqueos y domicilios por API', function () {
    it('CRUD de colaborador y baja que emite el evento outbox', function () {
        actuarComoUsuarioPersonas($this);
        $p = registrarFisica();
        $r = $this->postJson('/api/v1/colaboradores', ['persona_uuid' => $p->uuid, 'numero_empleado' => 'E-77'])->assertCreated();
        $uuid = $r->json('data.uuid');

        $this->postJson('/api/v1/colaboradores', ['persona_uuid' => registrarFisica(['nombres' => 'Z'])->uuid, 'numero_empleado' => 'E-77'])->assertStatus(409);
        $this->postJson("/api/v1/colaboradores/{$uuid}/baja", ['fecha_baja' => '2026-12-10', 'motivo' => 'Renuncia voluntaria'])
            ->assertOk()->assertJsonPath('data.estado', 'baja');

        expect(DB::table('eventos_outbox')->where('tipo', 'personas.colaborador_dado_de_baja')->count())->toBe(1);
    });

    it('bloquea por API y levantar exige permiso propio', function () {
        actuarComoUsuarioPersonas($this, ['personas.bloqueo.levantar']);
        $p = registrarFisica();

        $this->postJson("/api/v1/personas/{$p->uuid}/bloqueos", ['tipo' => 'impago', 'motivo' => 'Castigo de cartera', 'operaciones' => ['originacion']])->assertCreated();
        $this->getJson("/api/v1/personas/{$p->uuid}/bloqueos/verificacion?operacion=originacion")->assertOk()->assertJsonPath('data.bloqueada', true);
        $this->getJson("/api/v1/personas/{$p->uuid}/bloqueos/verificacion?operacion=desembolso")->assertOk()->assertJsonPath('data.bloqueada', false);

        $this->postJson('/api/v1/bloqueos/'.BloqueoPersona::first()->uuid.'/levantar', ['motivo' => 'Pagó el adeudo completo'])->assertForbidden();
        expect(BloqueoPersona::first()->levantado_en)->toBeNull();
    });

    it('la ubicación de un domicilio exige consentimiento de geolocalización vigente', function () {
        actuarComoUsuarioPersonas($this);
        $p = registrarFisica();
        $base = ['tipo' => 'particular', 'calle' => 'Reforma 10', 'codigo_postal' => '06600', 'latitud' => '19.4326', 'longitud' => '-99.1332', 'origen_ubicacion' => 'gps_dispositivo'];

        $this->postJson("/api/v1/personas/{$p->uuid}/domicilios", $base + ['consentimiento_uuid' => (string) Str::uuid()])->assertUnprocessable();

        $c = $this->postJson("/api/v1/personas/{$p->uuid}/consentimientos", ['tipo' => 'geolocalizacion', 'version_texto' => 'v1', 'texto' => 'Acepto...', 'medio' => 'app'])->assertCreated();
        $d = $this->postJson("/api/v1/personas/{$p->uuid}/domicilios", $base + ['consentimiento_uuid' => $c->json('data.uuid')])->assertCreated();

        expect((float) $d->json('data.ubicacion.latitud'))->toEqualWithDelta(19.4326, 0.0001)
            ->and((float) $d->json('data.ubicacion.longitud'))->toEqualWithDelta(-99.1332, 0.0001);
    });

    it('contactos se cifran y enmascaran en la respuesta', function () {
        actuarComoUsuarioPersonas($this, ['personas.persona.ver_datos_sensibles']);
        $p = registrarFisica();

        $this->postJson("/api/v1/personas/{$p->uuid}/contactos", ['tipo' => 'celular', 'valor' => '5512345678'])->assertCreated()
            ->assertJsonPath('data.valor', '******5678');

        expect(DB::table('contactos')->value('valor_cifrado'))->not->toContain('5512345678');
    });
});
