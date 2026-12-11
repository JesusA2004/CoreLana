<?php

use App\Dominios\Cobranza\Datos\DatosPromesa;
use App\Dominios\Cobranza\Manejadores\ManejadorGestionOffline;
use App\Dominios\Cobranza\Manejadores\ManejadorPromesaOffline;
use App\Dominios\Cobranza\Modelos\GestionCobranza;
use App\Dominios\Cobranza\Modelos\PromesaPago;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Cobranza\Proveedores\ProveedorCobranzaHoy;
use App\Dominios\Cobranza\Reportes\EfectividadCobranzaReporte;
use App\Dominios\Cobranza\Servicios\ServicioGestiones;
use App\Dominios\Cobranza\Servicios\ServicioPromesas;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Reportes\Servicios\RegistroReportes;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Dominios\Sincronizacion\Servicios\RegistroSincronizacion;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/escenario.php';

beforeEach(function () {
    $this->c = cobEscenario($this);
});

/** Operación offline en memoria (como la entrega el procesador de Sincronización al manejador). */
function cobOperacion(User $usuario, string $tipo, array $carga, ?string $uuidCliente = null, string $capturado = '2026-02-10 17:30:00'): OperacionOffline
{
    $op = new OperacionOffline;
    $op->forceFill([
        'id' => null, 'empresa_id' => app(ContextoEmpresa::class)->idRequerido(), 'uuid' => (string) Str::uuid7(),
        'uuid_cliente' => $uuidCliente ?? (string) Str::uuid7(), 'tipo' => $tipo, 'carga' => $carga,
        'capturado_en' => CarbonImmutable::parse($capturado, 'UTC'), 'desfase_reloj_segundos' => 0, 'lote_uuid' => (string) Str::uuid7(),
    ]);
    $op->setRelation('usuario', $usuario);

    return $op;
}

it('registra los manejadores offline, la sección cobranza_hoy y el reporte de efectividad', function () {
    $registro = app(RegistroSincronizacion::class);
    expect($registro->manejador('gestion'))->toBeInstanceOf(ManejadorGestionOffline::class)
        ->and($registro->manejador('promesa_pago'))->toBeInstanceOf(ManejadorPromesaOffline::class)
        ->and($registro->proveedor('cobranza_hoy'))->toBeInstanceOf(ProveedorCobranzaHoy::class)
        ->and(app(RegistroReportes::class)->obtener('efectividad_cobranza'))->toBeInstanceOf(EfectividadCobranzaReporte::class);
});

it('gestión offline con promesa: idempotente por uuid_cliente y nunca se descarta', function () {
    $c = $this->c;
    $x = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    cobHoy('2026-02-10');
    $manejador = app(ManejadorGestionOffline::class);
    $uuid = (string) Str::uuid7();
    $carga = ['credito_uuid' => $x->uuid, 'canal' => 'visita', 'resultado' => 'promesa', 'comentario' => 'Paga el lunes',
        'latitud' => 19.4326, 'longitud' => -99.1332, 'precision_metros' => 12.5,
        'promesa' => ['monto' => '450.00', 'fecha_compromiso' => '2026-02-16']];
    expect(Validator::make($carga, $manejador->reglas())->fails())->toBeFalse();

    $r1 = $manejador->aplicar(cobOperacion($c['gestor_a'], 'gestion', $carga, $uuid));
    $r2 = $manejador->aplicar(cobOperacion($c['gestor_a'], 'gestion', $carga, $uuid));

    expect($r1->estado->value)->toBe('aplicada')
        ->and($r2->estado->value)->toBe('aplicada_con_observacion')
        ->and($r2->observaciones[0]['codigo'])->toBe('gestion_ya_registrada')
        ->and($r2->referencias['gestion_uuid'])->toBe($r1->referencias['gestion_uuid'])
        ->and($r2->referencias['promesa_uuid'])->toBe($r1->referencias['promesa_uuid'])
        ->and(GestionCobranza::query()->count())->toBe(1)
        ->and(PromesaPago::query()->count())->toBe(1);

    $g = GestionCobranza::query()->firstOrFail();
    $p = PromesaPago::query()->firstOrFail();
    expect($g->offline)->toBeTrue()
        ->and($g->fecha_gestion->toIso8601String())->toBe('2026-02-10T17:30:00+00:00') // capturado_en, no la llegada
        ->and(ServicioGestiones::coordenadas($g))->toBe(['latitud' => 19.4326, 'longitud' => -99.1332])
        ->and((string) $p->monto)->toBe('450.00')
        ->and($p->gestion_id)->toBe($g->id)
        ->and($p->offline)->toBeTrue()
        ->and($p->fecha_registro->toDateString())->toBe('2026-02-10');

    // Resultado desconocido: se guarda "sin clasificar" con observación.
    $r3 = $manejador->aplicar(cobOperacion($c['gestor_a'], 'gestion', ['credito_uuid' => $x->uuid, 'canal' => 'llamada', 'resultado' => 'inventado']));
    expect($r3->estado->value)->toBe('aplicada_con_observacion')
        ->and($r3->observaciones[0]['codigo'])->toBe('resultado_desconocido')
        ->and(GestionCobranza::query()->where('uuid', $r3->referencias['gestion_uuid'])->value('resultado_clave'))->toBe('otro');

    // Promesa con fecha anterior a la captura: la gestión se guarda y la promesa queda observada.
    $r4 = $manejador->aplicar(cobOperacion($c['gestor_a'], 'gestion', ['credito_uuid' => $x->uuid, 'canal' => 'visita', 'resultado' => 'contactado',
        'promesa' => ['monto' => '100.00', 'fecha_compromiso' => '2026-02-01']]));
    expect($r4->estado->value)->toBe('aplicada_con_observacion')
        ->and($r4->observaciones[0]['codigo'])->toBe('promesa_invalida')
        ->and(GestionCobranza::query()->count())->toBe(3);

    // Crédito inexistente → en revisión (la operación se conserva para el supervisor).
    $r5 = $manejador->aplicar(cobOperacion($c['gestor_a'], 'gestion', ['credito_uuid' => (string) Str::uuid7(), 'canal' => 'visita', 'resultado' => 'contactado']));
    expect($r5->estado->value)->toBe('en_revision');

    // El monto float se rechaza en las reglas (la operación queda en revisión, no se pierde).
    expect(Validator::make(['credito_uuid' => $x->uuid, 'monto' => 150.5, 'fecha_compromiso' => '2026-02-20'], app(ManejadorPromesaOffline::class)->reglas())->fails())->toBeTrue();
    $r6 = app(ManejadorPromesaOffline::class)->aplicar(cobOperacion($c['gestor_a'], 'promesa_pago', ['credito_uuid' => $x->uuid, 'monto' => '150.505', 'fecha_compromiso' => '2026-02-20']));
    expect($r6->estado->value)->toBe('en_revision');
    $r7 = app(ManejadorPromesaOffline::class)->aplicar(cobOperacion($c['gestor_a'], 'promesa_pago', ['credito_uuid' => $x->uuid, 'monto' => '150.50', 'fecha_compromiso' => '2026-02-20']));
    expect($r7->estado->value)->toBe('aplicada_con_observacion')
        ->and($r7->observaciones[0]['codigo'])->toBe('promesa_reemplazada');
});

it('rechaza montos float y con más de 2 decimales en la API y en los datos', function () {
    $c = $this->c;
    $x = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    cobHoy('2026-02-10');
    $this->postJson('/api/v1/cobranza/promesas', ['credito_uuid' => $x->uuid, 'monto' => 150.5, 'fecha_compromiso' => '2026-02-15'])->assertStatus(422);
    $this->postJson('/api/v1/cobranza/promesas', ['credito_uuid' => $x->uuid, 'monto' => '150.505', 'fecha_compromiso' => '2026-02-15'])->assertStatus(422);
    $this->postJson('/api/v1/cobranza/convenios', ['credito_uuid' => $x->uuid, 'motivo' => 'x1x', 'pagos' => [['fecha' => '2026-02-20', 'monto' => 100.25]]])->assertStatus(422);
    $this->putJson('/api/v1/cobranza/configuracion', ['valores' => ['cobranza.cola.peso_dias_atraso' => 1.5]])->assertStatus(422);
    $this->postJson('/api/v1/cobranza/promesas', ['credito_uuid' => $x->uuid, 'monto' => '150.50', 'fecha_compromiso' => '2026-02-15'])->assertCreated()->assertJsonPath('data.monto', '150.50');
    expect(fn () => new DatosPromesa('1.234', '2026-02-15'))->toThrow(InvalidArgumentException::class);
});

it('aísla por empresa: otra empresa no ve gestiones, promesas ni convenios', function () {
    $c = $this->c;
    $x = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    cobHoy('2026-02-10');
    [$p] = app(ServicioPromesas::class)->registrar($c['gestor_a'], $x, new DatosPromesa('100.00', '2026-02-15'), 'visita');

    $otra = Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($otra->id);
    expect(PromesaPago::query()->count())->toBe(0)
        ->and(GestionCobranza::query()->count())->toBe(0);
    $this->postJson("/api/v1/cobranza/promesas/{$p->uuid}/cancelar", ['motivo' => 'intento cruzado'])->assertNotFound();

    app(ContextoEmpresa::class)->establecer($c['empresa']->id);
    expect(PromesaPago::query()->count())->toBe(1);
    // Sin contexto falla cerrado.
    app(ContextoEmpresa::class)->limpiar();
    expect(fn () => PromesaPago::query()->count())->toThrow(Throwable::class);
});

it('exige permiso por acción con el autorizador real', function () {
    $c = $this->c;
    app()->instance(Autorizador::class, app(AutorizadorCoreLana::class));
    asegurarPermisos(array_keys(Permisos::definiciones()));
    $sinPermiso = usuarioConPermisos($c['empresa'], [], $c['sucursal']);
    $gestor = usuarioConPermisos($c['empresa'], [Permisos::COLA_VER_PROPIA, Permisos::GESTION_VER], $c['sucursal']);

    $h = encabezadosApi($sinPermiso, $c['empresa']);
    $this->getJson('/api/v1/cobranza/cola', $h)->assertForbidden();
    $this->getJson('/api/v1/cobranza/alertas', $h)->assertForbidden();
    $this->getJson('/api/v1/cobranza/configuracion', $h)->assertForbidden();

    $h = encabezadosApi($gestor, $c['empresa']);
    $this->getJson('/api/v1/cobranza/cola', $h)->assertOk();
    $this->getJson('/api/v1/cobranza/gestiones', $h)->assertOk();
    $this->getJson('/api/v1/cobranza/periodos', $h)->assertForbidden();
    // Permiso de sucursal no basta para la configuración de toda la empresa.
    $editor = usuarioConPermisos($c['empresa'], [Permisos::CONFIGURACION_EDITAR], $c['sucursal']);
    $this->putJson('/api/v1/cobranza/configuracion', ['valores' => ['cobranza.promesas.dias_tolerancia' => 2]], encabezadosApi($editor, $c['empresa']))->assertForbidden();

    // Catálogo: toda acción tiene permiso con el formato cobranza.<recurso>.<accion>.
    foreach (array_keys(Permisos::definiciones()) as $permiso) {
        expect($permiso)->toMatch('/^cobranza\.[a-z_]+\.[a-z_]+$/');
    }
    expect(count(Permisos::definiciones()))->toBe(27);
});

it('registra una gestión en línea con promesa y la consulta por crédito', function () {
    $c = $this->c;
    $x = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    cobHoy('2026-02-10');
    $uuid = (string) Str::uuid7();
    $cuerpo = ['credito_uuid' => $x->uuid, 'canal' => 'whatsapp_manual', 'resultado' => 'promesa', 'uuid_cliente' => $uuid,
        'siguiente_accion' => 'Llamar para confirmar', 'siguiente_accion_fecha' => '2026-02-14',
        'promesa' => ['monto' => '320.00', 'fecha_compromiso' => '2026-02-14']];
    $this->postJson('/api/v1/cobranza/gestiones', $cuerpo)->assertCreated()
        ->assertJsonPath('data.resultado', 'promesa')
        ->assertJsonPath('data.ruta_uuid', $c['ruta_1']->uuid)
        ->assertJsonPath('data.promesa.monto', '320.00')
        ->assertJsonPath('data.promesa.fecha_limite', '2026-02-15');
    $this->postJson('/api/v1/cobranza/gestiones', $cuerpo)->assertOk(); // mismo uuid_cliente: devuelve la original
    $this->postJson('/api/v1/cobranza/gestiones', ['credito_uuid' => $x->uuid, 'canal' => 'visita', 'resultado' => 'inexistente'])->assertStatus(422);
    $this->getJson('/api/v1/cobranza/gestiones?credito_uuid='.$x->uuid)->assertOk()->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/cobranza/resultados-gestion')->assertOk()->assertJsonPath('data.0.clave', 'contactado');
    expect(DB::table('eventos_outbox')->where('tipo', 'cobranza.gestion_registrada')->count())->toBe(1)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'cobranza.gestion.registrada')->count())->toBe(1);
});
