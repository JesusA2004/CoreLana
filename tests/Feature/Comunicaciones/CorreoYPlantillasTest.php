<?php

use App\Dominios\Comunicaciones\Correo\CorreoNotificacion;
use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\PlantillaMensaje;
use App\Dominios\Comunicaciones\Servicios\ConfiguracionComunicaciones;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use App\Dominios\Comunicaciones\Servicios\ServicioPlantillas;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    Http::preventStrayRequests();
    Mail::fake();
    $this->empresa = comEmpresa(['nombre_comercial' => 'Financiera Lana']);
});

describe('correo', function () {
    it('envía el correo con la plantilla de la empresa renderizada, remitente por empresa y destino enmascarado', function () {
        app(ConfiguracionComunicaciones::class)->guardarGenerales($this->empresa->id, ['remitente' => 'avisos@lana.mx', 'nombre_remitente' => 'Lana Avisos', 'responder_a' => 'soporte@lana.mx'], null);
        app(ServicioPlantillas::class)->crear('recibo_pago', CanalNotificacion::Email, 'es', CategoriaNotificacion::Transaccional,
            'Pago de {{pago.monto}} recibido', "Hola {{cliente.nombre}}:\nRecibimos {{pago.monto}} para {{credito.folio}}.", null);
        [$persona] = comCliente($this->empresa, correo: 'maria@example.com');

        app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::persona($persona->id), 'recibo_pago',
            ['pago' => ['monto' => '$1,250.00'], 'credito' => ['folio' => 'CR-77']], [CanalNotificacion::Email], 'pago:1');

        Mail::assertSent(CorreoNotificacion::class, function (CorreoNotificacion $correo) {
            $html = $correo->render();

            return $correo->hasTo('maria@example.com')
                && $correo->hasFrom('avisos@lana.mx', 'Lana Avisos')
                && $correo->hasReplyTo('soporte@lana.mx')
                && $correo->hasSubject('Pago de $1,250.00 recibido')
                && str_contains($html, 'Hola María Hernández López:<br>')
                && str_contains($html, 'CR-77')
                && str_contains($html, 'Financiera Lana')
                && ! str_contains($html, 'https://cdn') && ! str_contains($html, '<script');
        });
        $envio = EnvioNotificacion::query()->firstOrFail();
        expect($envio->estado->value)->toBe('enviado')->and($envio->destino_enmascarado)->toBe('m***@example.com');
    });

    it('escapa el HTML inyectado en los datos y en la plantilla', function () {
        [$persona] = comCliente($this->empresa, correo: 'x@example.com', nombre: '<script>alert("x")</script> Pérez');
        app(ServicioPlantillas::class)->crear('aviso', CanalNotificacion::Email, 'es', CategoriaNotificacion::Transaccional,
            'Aviso <b>importante</b>', '<a href="https://phishing">Hola</a> {{cliente.nombre}}', null);

        app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::persona($persona->id), 'aviso', [], [CanalNotificacion::Email], 'aviso:1');

        Mail::assertSent(CorreoNotificacion::class, function (CorreoNotificacion $correo) {
            $html = $correo->render();

            return ! str_contains($html, '<script>') && ! str_contains($html, '<a href="https://phishing">')
                && str_contains($html, '&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; Pérez')
                && str_contains($html, '&lt;a href=&quot;https://phishing&quot;&gt;')
                && str_contains($html, 'Aviso &lt;b&gt;importante&lt;/b&gt;');
        });
    });

    it('sin correo disponible el envío se descarta', function () {
        [$persona] = comCliente($this->empresa, correo: null, conUsuario: false);

        app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::persona($persona->id), 'recibo_pago', [], [CanalNotificacion::Email], 'pago:sin');

        Mail::assertNothingSent();
        expect(EnvioNotificacion::query()->firstOrFail()->motivo_descarte)->toBe('sin_destino');
    });
});

describe('API de plantillas', function () {
    beforeEach(function () {
        $this->admin = comInterno($this->empresa, ['comunicaciones.plantilla.ver', 'comunicaciones.plantilla.crear', 'comunicaciones.plantilla.editar',
            'comunicaciones.plantilla.desactivar', 'comunicaciones.plantilla.previsualizar']);
        comActuarComo($this, $this->admin, $this->empresa);
    });

    it('rechaza al guardar un marcador fuera de la lista blanca', function () {
        $this->postJson('/api/v1/comunicaciones/plantillas', [
            'clave' => 'recordatorio_pago', 'canal' => 'push', 'categoria' => 'recordatorio_pago', 'asunto' => 'Hola', 'cuerpo' => 'Tu CURP {{cliente.curp}} y {{ config.app_key }}',
        ])->assertStatus(422)->assertJsonPath('error.codigo', 'plantilla_invalida')
            ->assertJsonPath('error.detalles.errores.0', 'Marcador no permitido: {{cliente.curp}}');

        $this->postJson('/api/v1/comunicaciones/plantillas', ['clave' => 'x', 'canal' => 'email', 'categoria' => 'cuenta', 'cuerpo' => 'Sin asunto'])
            ->assertStatus(422);
        expect(PlantillaMensaje::query()->count())->toBe(0);
    });

    it('versiona al editar: la versión anterior queda inactiva y solo hay una activa', function () {
        $uuid = $this->postJson('/api/v1/comunicaciones/plantillas', [
            'clave' => 'recordatorio_pago', 'canal' => 'push', 'categoria' => 'recordatorio_pago', 'asunto' => 'Recordatorio', 'cuerpo' => 'Vence {{cuota.fecha}}',
        ])->assertCreated()->assertJsonPath('data.version', 1)->json('data.uuid');

        $this->postJson('/api/v1/comunicaciones/plantillas', ['clave' => 'recordatorio_pago', 'canal' => 'push', 'categoria' => 'recordatorio_pago', 'cuerpo' => 'otra'])
            ->assertStatus(422);

        $nuevo = $this->putJson("/api/v1/comunicaciones/plantillas/{$uuid}", ['asunto' => 'Recordatorio', 'cuerpo' => 'Tu cuota de {{cuota.monto}} vence {{cuota.fecha}}'])
            ->assertOk()->assertJsonPath('data.version', 2)->json('data.uuid');

        $this->putJson("/api/v1/comunicaciones/plantillas/{$uuid}", ['cuerpo' => 'x'])->assertStatus(422);
        $this->getJson('/api/v1/comunicaciones/plantillas')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.uuid', $nuevo);
        $this->getJson('/api/v1/comunicaciones/plantillas?incluir_inactivas=1')->assertJsonCount(2, 'data');
        expect(DB::table('bitacoras_auditoria')->where('accion', 'comunicaciones.plantilla.versionada')->count())->toBe(1);

        $this->postJson("/api/v1/comunicaciones/plantillas/{$nuevo}/desactivar")->assertOk()->assertJsonPath('data.activa', false);
    });

    it('previsualiza con datos de ejemplo y el correo completo escapado', function () {
        $r = $this->postJson('/api/v1/comunicaciones/plantillas/previsualizacion', [
            'canal' => 'email', 'asunto' => 'Cuota {{credito.folio}}', 'cuerpo' => 'Hola {{cliente.nombre}}, paga {{cuota.monto}}',
            'datos' => ['cliente' => ['nombre' => '<i>Ana</i>'], 'otro' => ['x' => 'ignorado']],
        ])->assertOk();

        expect($r->json('data.asunto'))->toBe('Cuota CR-000123')
            ->and($r->json('data.cuerpo'))->toBe('Hola <i>Ana</i>, paga $1,250.00')
            ->and($r->json('data.html'))->toContain('&lt;i&gt;Ana&lt;/i&gt;')->not->toContain('<i>Ana</i>');

        $this->postJson('/api/v1/comunicaciones/plantillas/previsualizacion', ['canal' => 'push', 'cuerpo' => '{{nope}}'])->assertStatus(422);
        $this->getJson('/api/v1/comunicaciones/plantillas/marcadores')->assertOk()->assertJsonFragment(['marcador' => '{{cuenta_deposito.clabe_enmascarada}}']);
    });

    it('la plantilla de la empresa tiene prioridad sobre la de sistema en el despacho', function () {
        Queue::fake();
        $this->postJson('/api/v1/comunicaciones/plantillas', ['clave' => 'bienvenida_app', 'canal' => 'in_app', 'categoria' => 'cuenta', 'asunto' => 'Hola {{usuario.nombre}}', 'cuerpo' => 'Texto propio de {{empresa.nombre}}'])
            ->assertCreated();

        $r = app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($this->admin->id), 'bienvenida_app', [], [CanalNotificacion::InApp, CanalNotificacion::Push], 'b:1');

        expect($r->notificacion->cuerpo)->toBe('Texto propio de Financiera Lana')
            ->and(EnvioNotificacion::query()->where('canal', 'push')->value('asunto'))->toBe('Bienvenido a Financiera Lana');
    });
});
