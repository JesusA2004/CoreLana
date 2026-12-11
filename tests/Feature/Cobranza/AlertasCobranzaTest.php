<?php

use App\Dominios\Cobranza\Datos\DatosGestion;
use App\Dominios\Cobranza\Enums\CanalGestion;
use App\Dominios\Cobranza\Escuchas\NotificarCobranza;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Cobranza\Servicios\ServicioAlertasCobranza;
use App\Dominios\Cobranza\Servicios\ServicioGestiones;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/escenario.php';

/*
 * Alertas: tramos de mora (>30/60/90 días desde la cuota impaga más antigua, 2026-02-15) y resumen al
 * supervisor de gestores sin gestiones hoy. Destinatarios: gestor titular + supervisores con
 * cobranza.alerta.recibir en la sucursal.
 */

beforeEach(function () {
    $this->c = cobEscenario($this);
    asegurarPermisos([Permisos::ALERTA_RECIBIR]);
    $this->supervisor = usuarioConPermisos($this->c['empresa'], [Permisos::ALERTA_RECIBIR], $this->c['sucursal']);
});

it('alerta la entrada a tramos de mora una sola vez por umbral y avisa al gestor y al supervisor', function () {
    $c = $this->c;
    $x = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    $y = cobCredito($c, $c['gestor_b'], $c['ruta_2']);
    $servicio = app(ServicioAlertasCobranza::class);

    // 2026-03-17: 30 días exactos (no supera 30) → nada.
    cobHoy('2026-03-17');
    expect($servicio->alertarTramosMora())->toBe(0);
    // 2026-03-20: 33 días → una alerta >30 por crédito; repetir no duplica.
    cobHoy('2026-03-20');
    expect($servicio->alertarTramosMora())->toBe(2)
        ->and($servicio->alertarTramosMora())->toBe(0);
    $alerta = DB::table('alertas_cobranza')->where('credito_id', $x->id)->where('umbral_dias', 30)->first();
    expect(json_decode((string) $alerta->destinatarios, true))->toBe([$c['gestor_a']->uuid, $this->supervisor->uuid])
        ->and(json_decode((string) $alerta->datos, true)['dias_vencido'])->toBe(33);

    // Y paga 2,000.00: cubre cuotas 1 y 2 con sus moratorios (el resto adelanta la 3, que vence 04-15 y al
    // 04-20 lleva 5 días); X llega a 64 días → solo alerta >60. (Con 1,776.98 la cuota 2 quedaría impaga
    // por el moratorio y abriría un episodio nuevo >30.)
    cobPagar($y, '2000.00', '2026-03-20', $c['gestor_b']);
    cobHoy('2026-04-20');
    expect($servicio->alertarTramosMora())->toBe(1)
        ->and(DB::table('alertas_cobranza')->where('credito_id', $x->id)->orderBy('umbral_dias')->pluck('umbral_dias')->all())->toBe([30, 60]);

    // Entrega por Comunicaciones (push + bandeja) a cada destinatario, una vez por evento.
    cobEntregar(app(NotificarCobranza::class), ['cobranza.alerta_generada']);
    cobEntregar(app(NotificarCobranza::class), ['cobranza.alerta_generada']);
    expect(DB::table('notificaciones')->where('usuario_id', $this->supervisor->id)->where('categoria', 'alerta_operativa')->count())->toBe(3)
        ->and(DB::table('notificaciones')->where('usuario_id', $c['gestor_a']->id)->count())->toBe(2);
});

it('un crédito que salta varios umbrales registra todos pero notifica solo el mayor', function () {
    $c = $this->c;
    $x = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    cobHoy('2026-05-20'); // 94 días
    expect(app(ServicioAlertasCobranza::class)->alertarTramosMora())->toBe(1)
        ->and(DB::table('alertas_cobranza')->where('credito_id', $x->id)->orderBy('umbral_dias')->pluck('umbral_dias')->all())->toBe([30, 60, 90])
        ->and(DB::table('eventos_outbox')->where('tipo', 'cobranza.alerta_generada')->count())->toBe(1);
});

it('resume al supervisor los gestores con cartera exigible y sin gestiones hoy (comando programable)', function () {
    $c = $this->c;
    cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    $y = cobCredito($c, $c['gestor_b'], $c['ruta_2']);
    cobHoy('2026-02-16');
    app(ServicioGestiones::class)->registrar($c['gestor_b'], new DatosGestion($y->id, CanalGestion::Llamada, 'recado', CarbonImmutable::now()));

    $codigo = Artisan::call('corelana:cobranza:resumen-supervisores', ['empresa' => $c['empresa']->uuid]);
    expect($codigo)->toBe(0);
    $alerta = DB::table('alertas_cobranza')->where('tipo', 'sin_gestiones')->first();
    expect($alerta)->not->toBeNull()
        ->and($alerta->descripcion)->toBe('1 gestor(es) sin gestiones hoy: Ana Gestora')
        ->and(json_decode((string) $alerta->destinatarios, true))->toBe([$this->supervisor->uuid]);
    Artisan::call('corelana:cobranza:resumen-supervisores', ['empresa' => $c['empresa']->uuid]);
    expect(DB::table('alertas_cobranza')->where('tipo', 'sin_gestiones')->count())->toBe(1);
});
