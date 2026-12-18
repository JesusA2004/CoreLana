<?php

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Creditos/Soporte/apoyo.php';

/*
 * Búsqueda global y tablero de inicio: grupos por permiso, ámbito por sucursal (Autorizador real),
 * sin ids internos ni PII cifrada. Créditos por el flujo real de Originación; los saldos esperados
 * son el monto de cada crédito (recién desembolsado, sin pagos ⇒ capital pendiente = monto).
 */
beforeEach(function () {
    $this->c = prepararCreditos($this);
    $this->sucursalA = $this->c['sucursal'];
    $this->sucursalB = Sucursal::factory()->create(['prefijo_contrato' => 'BBB']);
    $this->creditoA = creditoActivo($this->c, '2026-01-15');
    $this->creditoB = creditoActivo(['sucursal' => $this->sucursalB] + $this->c, '2026-01-15');
    Carbon::setTestNow('2026-01-16 12:00:00');
    Cache::flush();
    // A partir de aquí, Autorizador real (ámbitos y alcance por sucursal).
    app()->forgetInstance(Autorizador::class);
    // Token real ligado a la empresa (Sanctum::actingAs usa un token simulado sin empresa).
    $this->como = fn (User $usuario) => $this->withHeaders(encabezadosApi($usuario, $this->c['empresa']));
    $this->permisos = ['creditos.credito.ver', 'personas.cliente.buscar', 'caja.caja.ver', 'pagos.pago.ver', 'desembolsos.desembolso.ver'];
});

afterEach(fn () => Carbon::setTestNow());

it('busca por número de contrato (exacto/prefijo) y por uuid, solo dentro del ámbito del usuario', function () {
    $gerenteA = usuarioConPermisos($this->c['empresa'], $this->permisos, $this->sucursalA);
    $admin = usuarioConPermisos($this->c['empresa'], $this->permisos);
    $contratoA = $this->creditoA->numero_contrato;

    ($this->como)($gerenteA);
    $grupos = collect($this->getJson('/api/v1/busqueda?q='.$contratoA)->assertOk()->json('data.grupos'))->keyBy('tipo');
    expect($grupos['credito']['resultados'][0]['uuid'])->toBe($this->creditoA->uuid)
        ->and($grupos['credito']['resultados'][0]['etiqueta'])->toBe($contratoA)
        ->and($grupos['credito']['resultados'][0]['url'])->toBe('/creditos/'.$this->creditoA->uuid)
        ->and($grupos['credito']['resultados'][0])->not->toHaveKey('id');

    // Prefijo en minúsculas: encuentra el de su sucursal; el de otra sucursal no aparece.
    $prefijo = Str::lower(substr($contratoA, 0, 5));
    $uuids = collect($this->getJson('/api/v1/busqueda?q='.$prefijo)->assertOk()->json('data.grupos.0.resultados'))->pluck('uuid');
    expect($uuids)->toContain($this->creditoA->uuid)->not->toContain($this->creditoB->uuid);
    expect($this->getJson('/api/v1/busqueda?q='.$this->creditoB->numero_contrato)->json('data.grupos.0.resultados'))->toBe([])
        ->and($this->getJson('/api/v1/busqueda?q='.$this->creditoB->uuid)->json('data.grupos.0.resultados'))->toBe([]);

    ($this->como)($admin);
    expect($this->getJson('/api/v1/busqueda?q='.$this->creditoB->uuid)->assertOk()->json('data.grupos.0.resultados.0.etiqueta'))
        ->toBe($this->creditoB->numero_contrato);
});

it('busca clientes por nombre con trigram sin exponer PII y respeta la sucursal del cliente', function () {
    $nombreB = (string) DB::table('personas')->where('id', $this->creditoB->persona_id)->value('nombre_completo');
    $gerenteA = usuarioConPermisos($this->c['empresa'], $this->permisos, $this->sucursalA);
    $admin = usuarioConPermisos($this->c['empresa'], $this->permisos);

    ($this->como)($admin);
    $clientes = collect($this->getJson('/api/v1/busqueda?q='.urlencode(Str::upper($nombreB)))->assertOk()->json('data.grupos'))->firstWhere('tipo', 'cliente');
    expect($clientes['resultados'][0]['etiqueta'])->toBe($nombreB)
        ->and(array_keys($clientes['resultados'][0]))->not->toContain('curp', 'rfc', 'telefono', 'id');

    ($this->como)($gerenteA);
    $clientes = collect($this->getJson('/api/v1/busqueda?q='.urlencode($nombreB))->assertOk()->json('data.grupos'))->firstWhere('tipo', 'cliente');
    expect(collect($clientes['resultados'])->pluck('etiqueta'))->not->toContain($nombreB);
});

it('valida la consulta con mensajes claros y niega sin permisos de búsqueda', function () {
    $sinPermisos = usuarioConPermisos($this->c['empresa'], ['caja.caja.ver']);
    $soloCreditos = usuarioConPermisos($this->c['empresa'], ['creditos.credito.ver']);

    ($this->como)($soloCreditos);
    $this->getJson('/api/v1/busqueda?q=a')->assertStatus(422)->assertSee('al menos 2 letras', false);
    $grupos = $this->getJson('/api/v1/busqueda?q=ORI')->assertOk()->json('data.grupos');
    expect(array_column($grupos, 'tipo'))->toBe(['credito']);

    ($this->como)($sinPermisos);
    $this->getJson('/api/v1/busqueda?q=ORI')->assertForbidden();
});

it('tablero: cartera, colocación, cobranza y cajas por ámbito; cada sección exige su permiso', function () {
    config(['cache.default' => 'database']); // para inspeccionar las llaves de caché
    $montoA = BigDecimal::of((string) $this->creditoA->monto);
    $montoB = BigDecimal::of((string) $this->creditoB->monto);
    $admin = usuarioConPermisos($this->c['empresa'], $this->permisos);
    $gerenteA = usuarioConPermisos($this->c['empresa'], $this->permisos, $this->sucursalA);
    $soloCajas = usuarioConPermisos($this->c['empresa'], ['caja.caja.ver']);

    ($this->como)($admin);
    $todo = $this->getJson('/api/v1/reportes/tablero')->assertOk()->json('data');
    expect($todo['cartera']['contratos'])->toBe(2)
        ->and($todo['cartera']['saldo_vigente'])->toBe((string) $montoA->plus($montoB)->toScale(2))
        ->and($todo['cartera']['saldo_vencido'])->toBe('0.00')
        ->and($todo['cartera']['mora_por_tramo'][0]['tramo'])->toBe('0')
        ->and($todo['colocacion']['creditos'])->toBe(2)
        ->and($todo['colocacion']['monto'])->toBe((string) $montoA->plus($montoB)->toScale(2))
        ->and($todo['cobranza']['dia']['monto'])->toBe('0.00')
        ->and($todo['cajas']['abiertas'])->toBe(0)
        ->and($todo['periodo']['fecha'])->toBe('2026-01-16');

    ($this->como)($gerenteA);
    $suyo = $this->getJson('/api/v1/reportes/tablero')->assertOk()->json('data');
    expect($suyo['cartera']['contratos'])->toBe(1)
        ->and($suyo['cartera']['saldo_vigente'])->toBe((string) $montoA->toScale(2))
        ->and($suyo['colocacion']['monto'])->toBe((string) $montoA->toScale(2));

    ($this->como)($soloCajas);
    $cajas = $this->getJson('/api/v1/reportes/tablero')->assertOk()->json('data');
    expect($cajas)->toHaveKey('cajas')->not->toHaveKey('cartera')->not->toHaveKey('cobranza');

    ($this->como)(usuarioConPermisos($this->c['empresa'], ['personas.persona.ver']));
    $this->getJson('/api/v1/reportes/tablero')->assertForbidden();

    // La caché es por empresa + ámbito: la llave empieza por la empresa.
    expect(DB::table('cache')->where('key', 'like', '%empresas:'.$this->c['empresa']->id.':tablero:%')->count())->toBeGreaterThanOrEqual(1);
});

it('el árbol de relaciones se expone en el recurso del crédito y la regla de tasa sin id interno', function () {
    $admin = usuarioConPermisos($this->c['empresa'], ['reestructuras.relacion.ver', 'creditos.calendario.ver']);
    ($this->como)($admin);

    $this->getJson("/api/v1/creditos/{$this->creditoA->uuid}/relaciones")->assertOk()
        ->assertJsonPath('data.raiz', $this->creditoA->uuid)->assertJsonPath('data.nodos.0.credito_uuid', $this->creditoA->uuid);
    $regla = $this->getJson("/api/v1/creditos/{$this->creditoA->uuid}/calendario")->assertOk()->json('data.version_vigente.regla_tasa');
    expect($regla)->toHaveKeys(['uuid', 'clave', 'descripcion'])->not->toHaveKey('id');
    $guardada = (string) Credito::query()->join('versiones_condiciones_credito as v', 'v.id', '=', 'creditos.version_condiciones_vigente_id')
        ->where('creditos.id', $this->creditoA->id)->value('v.regla_tasa_id');
    expect(Str::isUuid($guardada) ? $regla['uuid'] : $regla['clave'])->toBe($guardada);

    ($this->como)(usuarioConPermisos($this->c['empresa'], ['creditos.credito.ver']));
    $this->getJson("/api/v1/creditos/{$this->creditoA->uuid}/relaciones")->assertForbidden();
});
