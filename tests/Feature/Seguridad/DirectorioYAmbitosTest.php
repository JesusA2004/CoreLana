<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Directorio de usuarios (seguridad.usuario.ver) y listado de traspasos de cartera filtrados por el
 * ámbito del usuario. Autorizador real, tokens reales.
 */
beforeEach(function () {
    $this->empresa = Empresa::factory()->create();
    $this->a = enEmpresa($this->empresa, fn () => Sucursal::factory()->create());
    $this->b = enEmpresa($this->empresa, fn () => Sucursal::factory()->create());
});

it('directorio: solo usuarios dentro del ámbito, filtros por nombre, permiso y sucursal; sin correo ni id', function () {
    $gerenteA = usuarioConPermisos($this->empresa, ['seguridad.usuario.ver'], $this->a, User::factory()->create(['name' => 'Gerardo Gerente']));
    $gestorA = usuarioConPermisos($this->empresa, ['cobranza.gestion.registrar'], $this->a, User::factory()->create(['name' => 'Gabriela Gestora']));
    $cajeroA = usuarioConPermisos($this->empresa, ['caja.sesion.abrir'], $this->a, User::factory()->create(['name' => 'Camilo Cajero']));
    $gestorB = usuarioConPermisos($this->empresa, ['cobranza.gestion.registrar'], $this->b, User::factory()->create(['name' => 'Bruno Gestor']));
    $admin = usuarioConPermisos($this->empresa, ['seguridad.usuario.ver'], null, User::factory()->create(['name' => 'Adela Admin']));
    $otraEmpresa = usuarioConPermisos(Empresa::factory()->create(), ['caja.sesion.abrir'], null, User::factory()->create(['name' => 'Otto Otra']));

    $r = $this->withHeaders(encabezadosApi($gerenteA, $this->empresa))->getJson('/api/v1/seguridad/usuarios')->assertOk();
    expect(collect($r->json('data'))->pluck('nombre')->all())->toBe(['Camilo Cajero', 'Gabriela Gestora', 'Gerardo Gerente'])
        ->and($r->json('data.0'))->not->toHaveKey('email')->not->toHaveKey('id')
        ->and($r->json('data.0.sucursales.0.uuid'))->toBe($this->a->uuid)
        ->and($r->json('meta.hay_mas'))->toBeFalse();

    $porPermiso = $this->withHeaders(encabezadosApi($gerenteA, $this->empresa))->getJson('/api/v1/seguridad/usuarios?permiso=cobranza.gestion.registrar')->assertOk();
    expect(collect($porPermiso->json('data'))->pluck('uuid')->all())->toBe([$gestorA->uuid]);

    $admin2 = $this->withHeaders(encabezadosApi($admin, $this->empresa));
    expect(collect($admin2->getJson('/api/v1/seguridad/usuarios?q=gest')->json('data'))->pluck('nombre')->all())->toBe(['Bruno Gestor', 'Gabriela Gestora'])
        ->and(collect($admin2->getJson('/api/v1/seguridad/usuarios?sucursal='.$this->b->uuid)->json('data'))->pluck('nombre')->all())->toBe(['Adela Admin', 'Bruno Gestor'])
        ->and(collect($admin2->getJson('/api/v1/seguridad/usuarios')->json('data'))->pluck('nombre'))->not->toContain('Otto Otra');

    $this->withHeaders(encabezadosApi($cajeroA, $this->empresa))->getJson('/api/v1/seguridad/usuarios')->assertForbidden();
});

it('traspasos de cartera: el listado y el detalle respetan el ámbito por sucursal', function () {
    $gerenteA = usuarioConPermisos($this->empresa, ['creditos.traspaso.ver'], $this->a);
    $admin = usuarioConPermisos($this->empresa, ['creditos.traspaso.ver']);
    $creador = User::factory()->create();
    $destino = User::factory()->create();
    $traspaso = fn (Sucursal $s, string $folio) => (string) DB::table('traspasos_cartera')->insertGetId([
        'uuid' => $u = (string) Str::uuid7(), 'empresa_id' => $this->empresa->id, 'folio' => $folio, 'origen_usuario_id' => $creador->id,
        'destino_usuario_id' => $destino->id, 'sucursal_id' => $s->id, 'criterio' => 'todos', 'motivo' => 'Prueba de ámbito',
        'creado_por' => $creador->id, 'created_at' => now(), 'updated_at' => now(),
    ]) ? $u : '';
    $enA = $traspaso($this->a, 'TRC-1');
    $enB = $traspaso($this->b, 'TRC-2');

    $suyos = $this->withHeaders(encabezadosApi($gerenteA, $this->empresa))->getJson('/api/v1/creditos/traspasos')->assertOk();
    expect(collect($suyos->json('data'))->pluck('uuid')->all())->toBe([$enA]);
    $this->withHeaders(encabezadosApi($gerenteA, $this->empresa))->getJson("/api/v1/creditos/traspasos/{$enB}")->assertForbidden();
    $this->withHeaders(encabezadosApi($gerenteA, $this->empresa))->getJson("/api/v1/creditos/traspasos/{$enA}")->assertOk();

    $todos = $this->withHeaders(encabezadosApi($admin, $this->empresa))->getJson('/api/v1/creditos/traspasos')->assertOk();
    expect(collect($todos->json('data'))->pluck('uuid')->sort()->values()->all())->toBe(collect([$enA, $enB])->sort()->values()->all());
});
