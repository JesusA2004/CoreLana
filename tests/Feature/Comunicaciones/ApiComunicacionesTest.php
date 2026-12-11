<?php

use App\Dominios\Comunicaciones\Datos\DestinatarioNotificacion;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use App\Dominios\Comunicaciones\Modelos\PlantillaMensaje;
use App\Dominios\Comunicaciones\Permisos;
use App\Dominios\Comunicaciones\Servicios\ServicioNotificaciones;
use App\Dominios\Comunicaciones\Servicios\ServicioPlantillas;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    Http::preventStrayRequests();
    Mail::fake();
    Queue::fake();
    $this->empresa = comEmpresa();
});

function comNotificarBandeja(int $usuarioId, string $clave): Notificacion
{
    return app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($usuarioId), 'bienvenida_app', [], [CanalNotificacion::InApp], $clave)->notificacion;
}

describe('bandeja', function () {
    it('lista solo lo propio con cursor, cuenta no leídas y marca leídas', function () {
        $yo = comInterno($this->empresa, ['comunicaciones.notificacion.ver_propio', 'comunicaciones.notificacion.marcar_leida_propio']);
        $otro = comInterno($this->empresa);
        foreach (range(1, 3) as $i) {
            comNotificarBandeja($yo->id, "n{$i}");
        }
        comNotificarBandeja($otro->id, 'ajena');
        // Una notificación sin canal in_app no aparece en la bandeja.
        app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::usuario($yo->id), 'bienvenida_app', [], [CanalNotificacion::Email], 'solo-correo');
        comActuarComo($this, $yo, $this->empresa);

        $pagina = $this->getJson('/api/v1/comunicaciones/notificaciones?por_pagina=2')->assertOk()->assertJsonCount(2, 'data');
        $cursor = $pagina->json('meta.next_cursor');
        $this->getJson('/api/v1/comunicaciones/notificaciones?por_pagina=2&cursor='.$cursor)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/comunicaciones/notificaciones/no-leidas')->assertJsonPath('data.no_leidas', 3);

        $uuid = $pagina->json('data.0.uuid');
        $this->postJson("/api/v1/comunicaciones/notificaciones/{$uuid}/leida")->assertOk()->assertJsonPath('data.leida', true);
        $this->getJson('/api/v1/comunicaciones/notificaciones?solo_no_leidas=1')->assertJsonCount(2, 'data');

        $ajena = Notificacion::query()->where('usuario_id', $otro->id)->value('uuid');
        $this->postJson("/api/v1/comunicaciones/notificaciones/{$ajena}/leida")->assertNotFound();

        $this->postJson('/api/v1/comunicaciones/notificaciones/leidas')->assertOk()->assertJsonPath('data.marcadas', 2);
        $this->getJson('/api/v1/comunicaciones/notificaciones/no-leidas')->assertJsonPath('data.no_leidas', 0);
        expect(Notificacion::query()->where('usuario_id', $otro->id)->whereNull('leida_en')->count())->toBe(1);
    });

    it('un cliente de la app consulta su bandeja con su token de dispositivo (tokenApi)', function () {
        [, $cliente] = comCliente($this->empresa, permisos: ['comunicaciones.notificacion.ver_propio']);
        comNotificarBandeja($cliente->id, 'bienvenida');

        $r = $this->withHeaders(encabezadosApi($cliente, $this->empresa))->getJson('/api/v1/comunicaciones/notificaciones');
        $r->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.categoria', 'cuenta')->assertJsonMissingPath('data.0.id');
    });
});

describe('preferencias', function () {
    it('consulta y actualiza preferencias y horario de silencio; rechaza desactivar obligatorias', function () {
        $yo = comInterno($this->empresa, ['comunicaciones.preferencia.ver_propio', 'comunicaciones.preferencia.editar_propio']);
        comActuarComo($this, $yo, $this->empresa);

        $r = $this->getJson('/api/v1/comunicaciones/preferencias')->assertOk();
        expect(collect($r->json('data.preferencias'))->firstWhere(fn ($p) => $p['categoria'] === 'seguridad' && $p['canal'] === 'push'))
            ->toBe(['categoria' => 'seguridad', 'canal' => 'push', 'habilitado' => true, 'obligatoria' => true]);

        $r = $this->putJson('/api/v1/comunicaciones/preferencias', [
            'preferencias' => [['categoria' => 'comercial', 'canal' => 'email', 'habilitado' => false]],
            'silencio' => ['inicio' => '22:00', 'fin' => '07:00'],
        ])->assertOk();
        expect(collect($r->json('data.preferencias'))->firstWhere(fn ($p) => $p['categoria'] === 'comercial' && $p['canal'] === 'email')['habilitado'])->toBeFalse()
            ->and($r->json('data.silencio'))->toBe(['inicio' => '22:00', 'fin' => '07:00'])
            ->and($r->json('data.zona_horaria'))->toBe('America/Mexico_City');

        $this->putJson('/api/v1/comunicaciones/preferencias', ['preferencias' => [['categoria' => 'transaccional', 'canal' => 'email', 'habilitado' => false]]])
            ->assertStatus(422)->assertJsonPath('error.codigo', 'regla_comunicaciones');
        $this->putJson('/api/v1/comunicaciones/preferencias', ['preferencias' => [], 'silencio' => null])->assertOk()->assertJsonPath('data.silencio', null);
    });
});

describe('envíos y configuración (administración)', function () {
    it('lista envíos con filtros y destinos enmascarados', function () {
        $admin = comInterno($this->empresa, ['comunicaciones.envio.ver']);
        [$persona] = comCliente($this->empresa, ['comunicaciones'], 'luisa@example.com');
        app(ServicioNotificaciones::class)->notificar(DestinatarioNotificacion::persona($persona->id), 'recibo_pago', [], [CanalNotificacion::Email, CanalNotificacion::InApp], 'p:1');
        comActuarComo($this, $admin, $this->empresa);

        $this->getJson('/api/v1/comunicaciones/envios')->assertOk()->assertJsonCount(2, 'data');
        $r = $this->getJson('/api/v1/comunicaciones/envios?canal=in_app&estado=enviado')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/comunicaciones/envios/'.$r->json('data.0.uuid'))->assertOk()->assertJsonPath('data.notificacion.categoria', 'transaccional');
        $this->getJson('/api/v1/comunicaciones/envios?estado=fallido')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/comunicaciones/envios?estado=otro')->assertStatus(422);
    });

    it('configura remitente, silencio y FCM sin exponer la llave privada', function () {
        $admin = comInterno($this->empresa, ['comunicaciones.configuracion.ver', 'comunicaciones.configuracion.editar', 'comunicaciones.integracion.configurar']);
        comActuarComo($this, $admin, $this->empresa);

        $this->putJson('/api/v1/comunicaciones/configuracion', ['silencio_inicio' => '21:00', 'silencio_fin' => '08:00', 'remitente' => 'avisos@lana.mx', 'limite_email_por_minuto' => 30])
            ->assertOk()->assertJsonPath('data.silencio', ['inicio' => '21:00', 'fin' => '08:00'])
            ->assertJsonPath('data.correo.direccion', 'avisos@lana.mx')->assertJsonPath('data.limites_por_minuto.email', 30);

        $r = $this->putJson('/api/v1/comunicaciones/configuracion/fcm', ['cuenta_servicio' => comCuentaServicio()])->assertOk()
            ->assertJsonPath('data.fcm.configurado', true)->assertJsonPath('data.fcm.project_id', 'corelana-prueba');
        expect($r->getContent())->not->toContain('PRIVATE KEY');

        $this->putJson('/api/v1/comunicaciones/configuracion/fcm', ['cuenta_servicio' => ['type' => 'service_account', 'project_id' => 'x', 'client_email' => 'a@b', 'private_key' => 'no-es-llave']])
            ->assertStatus(422);
    });
});

describe('autorización y aislamiento', function () {
    it('el catálogo de permisos cubre cada acción de la API', function () {
        $nombres = array_keys(Permisos::definiciones());
        $usados = [];
        foreach (glob(app_path('Dominios/Comunicaciones/Http/Controladores/*.php')) as $archivo) {
            preg_match_all("/'(comunicaciones\.[a-z_]+\.[a-z_]+)'/", (string) file_get_contents($archivo), $m);
            $usados = [...$usados, ...$m[1]];
        }

        expect(array_diff(array_unique($usados), $nombres))->toBe([])
            ->and(array_diff($nombres, array_unique($usados)))->toBe([]);
    });

    it('niega cada endpoint sin su permiso (Autorizador real)', function (string $metodo, string $ruta) {
        $sinPermisos = comInterno($this->empresa, ['organizacion.sucursal.ver']);
        comActuarComo($this, $sinPermisos, $this->empresa);
        $uuid = (string) Str::uuid7();

        $this->json($metodo, '/api/v1/comunicaciones/'.str_replace('{uuid}', $uuid, $ruta), [])->assertForbidden();
    })->with([
        ['POST', 'dispositivos-push'], ['DELETE', 'dispositivos-push/{uuid}'],
        ['GET', 'notificaciones'], ['GET', 'notificaciones/no-leidas'], ['POST', 'notificaciones/leidas'], ['POST', 'notificaciones/{uuid}/leida'],
        ['GET', 'preferencias'], ['PUT', 'preferencias'],
        ['GET', 'plantillas'], ['POST', 'plantillas'], ['GET', 'plantillas/{uuid}'], ['PUT', 'plantillas/{uuid}'], ['POST', 'plantillas/{uuid}/desactivar'],
        ['POST', 'plantillas/previsualizacion'], ['GET', 'plantillas/marcadores'],
        ['GET', 'programaciones'], ['POST', 'programaciones'], ['GET', 'programaciones/{uuid}'], ['PUT', 'programaciones/{uuid}'],
        ['POST', 'programaciones/{uuid}/pausar'], ['POST', 'programaciones/{uuid}/reanudar'], ['POST', 'programaciones/{uuid}/prueba'],
        ['GET', 'programaciones/{uuid}/ejecuciones'],
        ['GET', 'envios'], ['GET', 'envios/{uuid}'],
        ['GET', 'configuracion'], ['PUT', 'configuracion'], ['PUT', 'configuracion/fcm'],
    ]);

    it('sin autenticación responde 401', function () {
        $this->getJson('/api/v1/comunicaciones/notificaciones')->assertUnauthorized();
    });

    it('un recurso de otra empresa responde 404 aunque se tenga el permiso', function () {
        $otra = comEmpresa();
        $ajena = enEmpresa($otra, fn () => app(ServicioPlantillas::class)->crear('propia', CanalNotificacion::Push, 'es', CategoriaNotificacion::Cuenta, 'Hola', 'Texto', null));
        $admin = comInterno($this->empresa, ['comunicaciones.plantilla.ver']);
        comActuarComo($this, $admin, $this->empresa);

        $this->getJson("/api/v1/comunicaciones/plantillas/{$ajena->uuid}")->assertNotFound();
        $this->getJson('/api/v1/comunicaciones/plantillas')->assertOk()->assertJsonCount(0, 'data');
        expect(enEmpresa($otra, fn () => PlantillaMensaje::query()->count()))->toBe(1);
    });

    it('un token emitido para otra empresa no accede a la empresa en contexto', function () {
        $otra = comEmpresa();
        $usuario = comInterno($otra, ['comunicaciones.notificacion.ver_propio']);
        asignarAmbito($usuario, $this->empresa);

        // Token de la otra empresa: el middleware real fija ESA empresa; la bandeja solo muestra lo de esa empresa.
        enEmpresa($this->empresa, fn () => comNotificarBandeja($usuario->id, 'en-empresa-a'));
        $this->withHeaders(encabezadosApi($usuario, $otra))->getJson('/api/v1/comunicaciones/notificaciones')->assertOk()->assertJsonCount(0, 'data');
    });
});
