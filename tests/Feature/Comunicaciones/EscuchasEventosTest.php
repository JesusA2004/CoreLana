<?php

use App\Dominios\Comunicaciones\Correo\CorreoNotificacion;
use App\Dominios\Comunicaciones\Escuchas\NotificarAlertaRuta;
use App\Dominios\Comunicaciones\Escuchas\NotificarBienvenidaCliente;
use App\Dominios\Comunicaciones\Escuchas\NotificarPagoAplicado;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\PublicarEventoOutbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    Http::preventStrayRequests();
    Mail::fake();
    $this->empresa = comEmpresa();
});

describe('rutas.alerta_fuera_de_ruta', function () {
    it('entiende el contrato v1 de Rutas (destinatarios gestor/supervisores)', function () {
        Queue::fake();
        $gestor = comInterno($this->empresa);
        $supervisor = comInterno($this->empresa);
        $evento = comEvento($this->empresa, 'rutas.alerta_fuera_de_ruta', [
            'version' => 1,
            'alerta_uuid' => (string) Str::uuid7(),
            'destinatarios' => ['gestor' => [$gestor->uuid], 'supervisores' => [$supervisor->uuid]],
        ]);

        app(NotificarAlertaRuta::class)->handle($evento);

        $porUsuario = Notificacion::query()->get()->keyBy('usuario_id');
        expect($porUsuario->keys()->sort()->values()->all())->toBe(collect([$gestor->id, $supervisor->id])->sort()->values()->all())
            ->and($porUsuario[$supervisor->id]->prioridad->value)->toBe('alta');
    });

    it('avisa al gestor y a sus responsables por push y bandeja con prioridad alta', function () {
        Queue::fake();
        $gestor = comInterno($this->empresa, atributos: ['name' => 'Pedro Ruiz']);
        $gerente = comInterno($this->empresa);
        $supervisor = comInterno($this->empresa);
        $evento = comEvento($this->empresa, 'rutas.alerta_fuera_de_ruta', [
            'alerta_uuid' => (string) Str::uuid7(),
            'gestor_usuario_uuid' => $gestor->uuid,
            'destinatarios_usuarios_uuids' => [$gerente->uuid, $supervisor->uuid, $gestor->uuid, (string) Str::uuid7()],
            'descripcion' => 'Salió de la geocerca Centro',
            'ocurrida_en' => '2026-12-11T16:42:00+00:00',
        ]);

        app(NotificarAlertaRuta::class)->handle($evento);

        $porUsuario = Notificacion::query()->get()->keyBy('usuario_id');
        expect($porUsuario)->toHaveCount(3)
            ->and($porUsuario[$gestor->id]->titulo)->toBe('Estás fuera de tu ruta')
            ->and($porUsuario[$gestor->id]->cuerpo)->toContain('Salió de la geocerca Centro')->toContain('10:42')
            ->and($porUsuario[$gerente->id]->titulo)->toBe('Gestor fuera de ruta')
            ->and($porUsuario[$gerente->id]->cuerpo)->toStartWith('Pedro Ruiz:')
            ->and($porUsuario[$supervisor->id]->prioridad->value)->toBe('alta')
            ->and($porUsuario[$gerente->id]->datos['pantalla'])->toBe('alerta_ruta')
            ->and($porUsuario->every(fn (Notificacion $n) => $n->visible_en_bandeja))->toBeTrue()
            ->and(EnvioNotificacion::query()->where('canal', 'push')->count())->toBe(3);
    });

    it('procesa cada evento una sola vez aunque la cola lo entregue dos veces', function () {
        Queue::fake();
        $gestor = comInterno($this->empresa);
        $evento = comEvento($this->empresa, 'rutas.alerta_fuera_de_ruta', ['gestor_usuario_uuid' => $gestor->uuid]);

        app(NotificarAlertaRuta::class)->handle($evento);
        app(NotificarAlertaRuta::class)->handle($evento);

        expect(Notificacion::query()->count())->toBe(1)
            ->and(DB::table('eventos_procesados')->where('evento_uuid', $evento->uuid)->count())->toBe(1);
    });

    it('acepta la carga con destinatarios como objetos con rol y avisa el cierre', function () {
        Queue::fake();
        $gestor = comInterno($this->empresa);
        $gerente = comInterno($this->empresa);
        $evento = comEvento($this->empresa, 'rutas.alerta_cerrada', ['destinatarios' => [
            ['usuario_uuid' => $gestor->uuid, 'rol' => 'gestor'],
            ['usuario_uuid' => $gerente->uuid, 'rol' => 'gerente_sucursal'],
        ]]);

        app(NotificarAlertaRuta::class)->handle($evento);

        expect(Notificacion::query()->pluck('titulo')->unique()->values()->all())->toBe(['Alerta de ruta cerrada'])
            ->and(Notificacion::query()->count())->toBe(2);
    });

    it('ignora destinatarios de otra empresa', function () {
        Queue::fake();
        $ajeno = comInterno(comEmpresa());
        app(ContextoEmpresa::class)->establecer($this->empresa->id);
        $evento = comEvento($this->empresa, 'rutas.alerta_fuera_de_ruta', ['gestor_usuario_uuid' => $ajeno->uuid]);

        app(NotificarAlertaRuta::class)->handle($evento);

        expect(Notificacion::query()->count())->toBe(0);
    });

    it('se entrega por el relevo del outbox (job de Núcleo) con la empresa del evento', function () {
        $gestor = comInterno($this->empresa);
        $evento = comEvento($this->empresa, 'rutas.alerta_fuera_de_ruta', ['gestor_usuario_uuid' => $gestor->uuid]);
        app(ContextoEmpresa::class)->limpiar();

        // Núcleo despacha el evento por su tipo; los consumidores descubiertos reciben el EventoOutbox.
        Event::listen('rutas.alerta_fuera_de_ruta', fn (EventoOutbox $e) => app(NotificarAlertaRuta::class)->handle($e));
        (new PublicarEventoOutbox($evento))->handle(app(ContextoEmpresa::class));

        expect(enEmpresa($this->empresa, fn () => Notificacion::query()->where('usuario_id', $gestor->id)->count()))->toBe(1);
    });

    it('el listener está registrado por autodescubrimiento para EventoOutbox', function () {
        expect(Event::hasListeners(EventoOutbox::class))->toBeTrue();
        $listeners = collect(Event::getRawListeners()[EventoOutbox::class] ?? [])->map(fn ($l) => is_string($l) ? $l : '')->implode(',');
        expect($listeners)->toContain(NotificarAlertaRuta::class)->toContain(NotificarPagoAplicado::class)->toContain(NotificarBienvenidaCliente::class);
    });
});

describe('pagos.pago_aplicado', function () {
    it('envía recibo por correo, push y bandeja al cliente (transaccional, sin consentimiento)', function () {
        Queue::fake();
        [$persona, $usuario] = comCliente($this->empresa, correo: 'cliente@example.com');
        $pagoUuid = (string) Str::uuid7();
        $evento = comEvento($this->empresa, 'pagos.pago_aplicado', [
            'pago_uuid' => $pagoUuid, 'credito_uuid' => (string) Str::uuid7(), 'monto' => '1250.00', 'fecha' => '2026-12-11',
            'cliente_persona_id' => $persona->id, 'credito_folio' => 'CR-9', 'folio_recibo' => 'R-77',
        ]);

        app(NotificarPagoAplicado::class)->handle($evento);
        app(NotificarPagoAplicado::class)->handle(comEvento($this->empresa, 'pagos.pago_aplicado', ['pago_uuid' => $pagoUuid, 'monto' => '1250.00', 'cliente_persona_id' => $persona->id]));

        $n = Notificacion::query()->sole();
        expect($n->usuario_id)->toBe($usuario->id)
            ->and($n->categoria->value)->toBe('transaccional')
            ->and($n->cuerpo)->toBe('Recibimos tu pago de $1,250.00 del 11/12/2026 al crédito CR-9. Recibo: R-77.')
            ->and($n->datos['pago_uuid'])->toBe($pagoUuid)
            ->and(EnvioNotificacion::query()->orderBy('id')->pluck('canal')->map->value->all())->toBe(['email', 'push', 'in_app']);
    });

    it('envía el correo real con el monto formateado', function () {
        [$persona] = comCliente($this->empresa, correo: 'pagador@example.com');

        app(NotificarPagoAplicado::class)->handle(comEvento($this->empresa, 'pagos.pago_aplicado', [
            'pago_uuid' => (string) Str::uuid7(), 'monto' => '980.5', 'fecha' => '2026-12-10', 'cliente_persona_id' => $persona->id,
        ]));

        Mail::assertSent(CorreoNotificacion::class, fn (CorreoNotificacion $c) => $c->hasTo('pagador@example.com') && str_contains($c->render(), '$980.50'));
    });

    it('no hace nada si la persona no existe o pertenece a otra empresa', function () {
        [$ajena] = comCliente(comEmpresa());
        app(ContextoEmpresa::class)->establecer($this->empresa->id);

        app(NotificarPagoAplicado::class)->handle(comEvento($this->empresa, 'pagos.pago_aplicado', ['pago_uuid' => 'p1', 'monto' => '10.00', 'cliente_persona_id' => 999999]));
        app(NotificarPagoAplicado::class)->handle(comEvento($this->empresa, 'pagos.pago_aplicado', ['pago_uuid' => 'p2', 'monto' => '10.00', 'cliente_persona_id' => $ajena->id]));
        app(NotificarPagoAplicado::class)->handle(comEvento($this->empresa, 'pagos.pago_aplicado', ['pago_uuid' => 'p3']));

        expect(Notificacion::query()->count())->toBe(0);
        Mail::assertNothingSent();
    });
});

describe('personas.cliente_registrado_en_app', function () {
    it('da la bienvenida al cliente en bandeja, push y correo', function () {
        Queue::fake();
        [, $usuario] = comCliente($this->empresa);

        app(NotificarBienvenidaCliente::class)->handle(comEvento($this->empresa, 'personas.cliente_registrado_en_app', ['usuario_id' => $usuario->id, 'persona_uuid' => 'x', 'cliente_uuid' => 'y', 'rol' => 'cliente']));

        $n = Notificacion::query()->sole();
        expect($n->usuario_id)->toBe($usuario->id)->and($n->visible_en_bandeja)->toBeTrue()->and($n->categoria->value)->toBe('cuenta');
    });

    it('ignora tipos de evento que no le corresponden', function () {
        app(NotificarBienvenidaCliente::class)->handle(comEvento($this->empresa, 'personas.cliente_creado', ['usuario_id' => 1]));

        expect(Notificacion::query()->count())->toBe(0)->and(DB::table('eventos_procesados')->count())->toBe(0);
    });
});
