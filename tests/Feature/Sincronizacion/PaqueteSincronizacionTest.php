<?php

use App\Dominios\Sincronizacion\Contratos\FuenteCarteraDispositivo;
use App\Dominios\Sincronizacion\Datos\ElementoCarteraDispositivo;
use App\Dominios\Sincronizacion\Permisos;
use App\Dominios\Sincronizacion\Servicios\ServicioCambiosPendientes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/escenario.php';

beforeEach(function () {
    $e = sinEscenario();
    [$this->empresa, $this->sucursal, $this->gestor, $this->ruta] = [$e['empresa'], $e['sucursal'], $e['gestor'], $e['ruta']];
    $this->h = sinEncabezados($this->gestor, $this->empresa);
});

/**
 * @param  array<string, string|null>  $cursores
 */
function sinPaquete($t, string $secciones, array $cursores = [])
{
    olvidarAutenticacion();
    $q = http_build_query(['secciones' => $secciones, 'cursores' => $cursores]);

    return $t->withHeaders($t->h)->getJson('/api/v1/sincronizacion/paquete?'.$q)->assertOk();
}

function sinAcusar($t, ?string $paquete, array $pendientes = [])
{
    olvidarAutenticacion();

    return $t->withHeaders($t->h)->postJson('/api/v1/sincronizacion/acuse', array_filter(['paquete_uuid' => $paquete, 'cambios_pendientes' => $pendientes]))->assertOk();
}

/** @return array<string, mixed> */
function sinSeccion($respuesta, string $seccion): array
{
    return collect($respuesta->json('data.secciones'))->firstWhere('seccion', $seccion);
}

it('el inicio informa hora del servidor, versión mínima, secciones y parámetros del protocolo', function () {
    DB::table('configuraciones')->insert(['empresa_id' => $this->empresa->id, 'clave' => 'sincronizacion.app.version_minima', 'tipo' => 'texto', 'valor' => '"2.1.0"', 'created_at' => now(), 'updated_at' => now()]);

    $r = $this->withHeaders($this->h)->postJson('/api/v1/sincronizacion/inicio', ['version_app' => '2.0.9', 'reloj_dispositivo' => now()->toIso8601String()])->assertOk();

    expect($r->json('data.actualizacion_requerida'))->toBeTrue()
        ->and($r->json('data.version_minima_app'))->toBe('2.1.0')
        ->and($r->json('data.desfase_reloj_segundos'))->toBe(0)
        ->and(array_column($r->json('data.secciones'), 'seccion'))->toContain('catalogos', 'ruta', 'productos', 'cuenta_deposito', 'cartera', 'cobros_hoy')
        ->and($r->json('data.tipos_operacion'))->toContain('visita', 'impresion_ticket')
        ->and($r->json('data.configuracion.max_lote_operaciones'))->toBe(200)
        ->and($r->json('data.configuracion.retencion_local_dias'))->toBe(7);
    expect(DB::table('dispositivos_sincronizacion')->value('version_app'))->toBe('2.0.9');
});

it('descarga incremental: completo con reinicio, vacío tras el acuse y reenvía cambios hasta que se acusan', function () {
    $p1 = sinPaquete($this, 'catalogos,ruta');
    $cat = sinSeccion($p1, 'catalogos');
    expect($cat['reinicio'])->toBeTrue()
        ->and(array_column($cat['upserts'], 'clave'))->toContain('sucursal:'.$this->sucursal->uuid, 'empresa:'.$this->empresa->uuid)
        ->and(array_column(sinSeccion($p1, 'ruta')['upserts'], 'clave'))->toBe(['ruta:'.$this->ruta->uuid]);

    // Sin acuse: el siguiente paquete vuelve a traer todo (nada se da por entregado).
    $p1b = sinPaquete($this, 'catalogos,ruta');
    expect(count(sinSeccion($p1b, 'catalogos')['upserts']))->toBe(count($cat['upserts']));

    sinAcusar($this, $p1b->json('data.paquete_uuid'))->assertJsonPath('data.secciones.0.resultado', 'aplicada');
    // El acuse del manifiesto anterior (misma versión base, ya superada) es obsoleto.
    sinAcusar($this, $p1->json('data.paquete_uuid'))->assertJsonPath('data.secciones.0.resultado', 'obsoleta');

    $cursores = ['catalogos' => sinSeccion($p1b, 'catalogos')['siguiente_cursor'], 'ruta' => sinSeccion($p1b, 'ruta')['siguiente_cursor']];
    expect($cursores['catalogos'])->toBe('v1');

    $p2 = sinPaquete($this, 'catalogos,ruta', $cursores);
    expect(sinSeccion($p2, 'catalogos')['upserts'])->toBe([])->and(sinSeccion($p2, 'catalogos')['reinicio'])->toBeFalse()
        ->and(sinSeccion($p2, 'catalogos')['siguiente_cursor'])->toBe('v1');

    // Cambia la sucursal: solo ese elemento, y se reenvía hasta el acuse.
    DB::table('sucursales')->where('id', $this->sucursal->id)->update(['nombre' => 'Sucursal Renombrada']);
    $p3 = sinPaquete($this, 'catalogos', $cursores);
    $p3b = sinPaquete($this, 'catalogos', $cursores);
    foreach ([$p3, $p3b] as $p) {
        expect(sinSeccion($p, 'catalogos')['upserts'])->toHaveCount(1)
            ->and(sinSeccion($p, 'catalogos')['upserts'][0]['datos']['nombre'])->toBe('Sucursal Renombrada');
    }
    sinAcusar($this, $p3b->json('data.paquete_uuid'));
    // Acuse repetido: idempotente.
    sinAcusar($this, $p3b->json('data.paquete_uuid'))->assertJsonPath('data.repetido', true);
    $p4 = sinPaquete($this, 'catalogos', ['catalogos' => 'v2']);
    expect(sinSeccion($p4, 'catalogos')['upserts'])->toBe([]);

    // Un cursor que no coincide (datos locales borrados / respaldo viejo) ⇒ reinicio completo.
    $p5 = sinPaquete($this, 'catalogos', ['catalogos' => 'v1']);
    expect(sinSeccion($p5, 'catalogos')['reinicio'])->toBeTrue()
        ->and(count(sinSeccion($p5, 'catalogos')['upserts']))->toBe(count($cat['upserts']));
});

it('la ruta que el gestor deja de operar sale como baja y se reenvía hasta el acuse', function () {
    $p1 = sinPaquete($this, 'ruta');
    sinAcusar($this, $p1->json('data.paquete_uuid'));

    DB::table('rutas')->where('id', $this->ruta->id)->update(['gestor_titular_id' => null]);

    foreach (range(1, 2) as $_) {
        $p = sinPaquete($this, 'ruta', ['ruta' => 'v1']);
        expect(sinSeccion($p, 'ruta')['eliminados'])->toBe(['ruta:'.$this->ruta->uuid]);
    }
    sinAcusar($this, $p->json('data.paquete_uuid'));
    expect(sinSeccion(sinPaquete($this, 'ruta', ['ruta' => 'v2']), 'ruta')['eliminados'])->toBe([]);
});

it('pagina las secciones grandes: acusar y pedir de nuevo entrega el resto', function () {
    olvidarAutenticacion();
    $r1 = $this->withHeaders($this->h)->getJson('/api/v1/sincronizacion/paquete?secciones=catalogos&limite=1')->assertOk();
    expect(sinSeccion($r1, 'catalogos')['upserts'])->toHaveCount(1)->and(sinSeccion($r1, 'catalogos')['hay_mas'])->toBeTrue()
        ->and($r1->json('data.hay_mas'))->toBeTrue();
    sinAcusar($this, $r1->json('data.paquete_uuid'));

    olvidarAutenticacion();
    $r2 = $this->withHeaders($this->h)->getJson('/api/v1/sincronizacion/paquete?secciones=catalogos&limite=10&cursores[catalogos]=v1')->assertOk();
    expect(sinSeccion($r2, 'catalogos')['reinicio'])->toBeFalse()
        ->and(sinSeccion($r2, 'catalogos')['upserts'])->not->toBe([])
        ->and(array_intersect(array_column(sinSeccion($r2, 'catalogos')['upserts'], 'clave'), array_column(sinSeccion($r1, 'catalogos')['upserts'], 'clave')))->toBe([]);
});

it('los cambios pendientes (revocaciones, avisos) se reenvían en cada descarga hasta que el dispositivo los acusa', function () {
    $uuids = enEmpresa($this->empresa, fn () => app(ServicioCambiosPendientes::class)->registrarParaUsuario(
        $this->gestor->id, 'cliente_retirado', 'creditos', ['credito_uuid' => (string) Str::uuid7(), 'mensaje' => 'Cuenta reasignada'], 'cartera', 'credito:x'
    ));
    expect($uuids)->toHaveCount(1);

    $p1 = sinPaquete($this, 'catalogos');
    $p2 = sinPaquete($this, 'catalogos');
    expect($p2->json('data.cambios_pendientes.0.uuid'))->toBe($uuids[0])
        ->and($p2->json('data.cambios_pendientes.0.tipo'))->toBe('cliente_retirado')
        ->and($p2->json('data.cambios_pendientes.0.envios'))->toBe(1);

    // Acusar solo el paquete no acusa el aviso.
    sinAcusar($this, $p1->json('data.paquete_uuid'));
    expect(sinPaquete($this, 'catalogos')->json('data.cambios_pendientes'))->toHaveCount(1);

    sinAcusar($this, null, $uuids)->assertJsonPath('data.cambios_pendientes_acusados', 1);
    expect(sinPaquete($this, 'catalogos')->json('data.cambios_pendientes'))->toBe([]);
});

it('la cartera viene de Créditos con PII mínima y un crédito retirado se revoca', function () {
    app()->bind(FuenteCarteraDispositivo::class, CarteraPrueba::class);
    $c1 = (string) Str::uuid7();
    $c2 = (string) Str::uuid7();
    $nuevo = fn (string $c) => new ElementoCarteraDispositivo(
        creditoUuid: $c, numeroContrato: 'ORI-000'.substr($c, -2), clienteUuid: (string) Str::uuid7(),
        nombreCorto: ElementoCarteraDispositivo::nombreCorto('Juan Carlos', 'Pérez'), sucursalUuid: $this->sucursal->uuid,
        estadoCredito: 'vigente', saldoTotal: '10500.5', saldoExigible: '1250', cuotaMonto: '1250.00', proximaFechaPago: '2026-12-17',
        diasAtraso: 0, datoCorteEn: '2026-12-10T06:00:00+00:00', telefonoEnmascarado: ElementoCarteraDispositivo::enmascararTelefono('55 1234 5678'),
    );
    CarteraPrueba::$elementos = [$nuevo($c1), $nuevo($c2)];

    $p1 = sinPaquete($this, 'cartera,cobros_hoy');
    $cartera = sinSeccion($p1, 'cartera');
    expect($cartera['upserts'])->toHaveCount(2);
    $datos = $cartera['upserts'][0]['datos'];
    expect($datos['nombre_corto'])->toBe('Juan P.')
        ->and($datos['telefono_enmascarado'])->toBe('******5678')
        ->and($datos['saldo_total'])->toBe('10500.50')
        ->and(array_keys($datos))->not->toContain('curp', 'rfc', 'correo', 'clabe')
        ->and(sinSeccion($p1, 'cobros_hoy')['upserts'][0]['datos']['total'])->toBe('1250.00');
    sinAcusar($this, $p1->json('data.paquete_uuid'));

    CarteraPrueba::$elementos = [$nuevo($c1)];
    $p2 = sinPaquete($this, 'cartera', ['cartera' => 'v1']);
    expect(sinSeccion($p2, 'cartera')['eliminados'])->toBe(['credito:'.$c2]);
});

it('omite secciones sin permiso y rechaza secciones desconocidas', function () {
    $soloSync = usuarioConPermisos($this->empresa, [Permisos::SINCRONIZAR_PROPIO], $this->sucursal);
    olvidarAutenticacion();
    $r = $this->withHeaders(sinEncabezados($soloSync, $this->empresa))->getJson('/api/v1/sincronizacion/paquete?secciones=catalogos,cartera')->assertOk();
    expect($r->json('data.omitidas'))->toBe([['seccion' => 'cartera', 'motivo' => 'sin_permiso']]);

    olvidarAutenticacion();
    $this->withHeaders($this->h)->getJson('/api/v1/sincronizacion/paquete?secciones=inexistente')->assertStatus(422)
        ->assertJsonPath('error.codigo', 'sincronizacion.seccion_desconocida');
});

it('el manifiesto es inmutable salvo el acuse único', function () {
    $p = sinPaquete($this, 'catalogos');
    $id = DB::table('paquetes_sincronizacion')->value('id');

    expect(fn () => DB::transaction(fn () => DB::update("UPDATE paquetes_sincronizacion SET hash_contenido = 'x' WHERE id = ?", [$id])))
        ->toThrow(QueryException::class);
    sinAcusar($this, $p->json('data.paquete_uuid'));
    expect(fn () => DB::transaction(fn () => DB::update('UPDATE paquetes_sincronizacion SET acusado_en = now() WHERE id = ?', [$id])))
        ->toThrow(QueryException::class);
});
