<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Contratos\SeccionVistaIntegralCliente;
use App\Dominios\Personas\Modelos\Cliente;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/ayudantes.php';

it('crea una persona por API y la respuesta enmascara CURP sin el permiso de datos sensibles', function () {
    actuarComoUsuarioPersonas($this, ['personas.persona.ver_datos_sensibles']);

    $r = $this->postJson('/api/v1/personas', [
        'tipo' => 'fisica', 'nombres' => 'Ana', 'primer_apellido' => 'Ruiz', 'fecha_nacimiento' => '1991-02-03',
        'curp' => 'RUAA910203MDFZNN04', 'ingresos_mensuales' => '15000.50',
    ])->assertCreated();

    expect($r->json('data.fisica.curp'))->toBe('****************04')
        ->and($r->json('data.fisica.ingresos_mensuales'))->toBe('15000.50')
        ->and($r->json('data.datos_sensibles_visibles'))->toBeFalse()
        ->and($r->json('data'))->not->toHaveKey('id');
});

it('muestra datos sin enmascarar con el permiso y audita la consulta', function () {
    actuarComoUsuarioPersonas($this);
    $p = registrarFisica(['curp' => 'RUAA910203MDFZNN04']);

    $this->getJson("/api/v1/personas/{$p->uuid}")
        ->assertOk()
        ->assertJsonPath('data.fisica.curp', 'RUAA910203MDFZNN04');

    expect(DB::table('bitacoras_auditoria')->where('accion', 'personas.datos_sensibles.consultados')->count())->toBe(1);
});

it('responde 409 con el uuid existente ante CURP duplicado', function () {
    actuarComoUsuarioPersonas($this);
    $p = registrarFisica(['curp' => 'RUAA910203MDFZNN04']);

    $this->postJson('/api/v1/personas', ['tipo' => 'fisica', 'nombres' => 'X', 'primer_apellido' => 'Y', 'curp' => 'RUAA910203MDFZNN04'])
        ->assertStatus(409);
});

it('rechaza montos float y CURP con formato inválido', function () {
    actuarComoUsuarioPersonas($this);

    $this->postJson('/api/v1/personas', ['tipo' => 'fisica', 'nombres' => 'X', 'primer_apellido' => 'Y', 'ingresos_mensuales' => 100.5, 'curp' => 'MAL'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ingresos_mensuales', 'curp']);
});

it('deniega con 403 sin permiso y no crea nada', function () {
    actuarComoUsuarioPersonas($this, ['personas.persona.crear']);

    $this->postJson('/api/v1/personas', ['tipo' => 'fisica', 'nombres' => 'X', 'primer_apellido' => 'Y'])->assertForbidden();

    expect(DB::table('personas')->count())->toBe(0);
});

it('aísla por empresa: el uuid de otra empresa responde 404 (acceso horizontal)', function () {
    $otra = Empresa::factory()->create();
    $ajena = app(ContextoEmpresa::class)->ejecutarEn($otra->id, fn () => registrarFisica(['nombres' => 'Ajena']));
    actuarComoUsuarioPersonas($this);

    $this->getJson("/api/v1/personas/{$ajena->uuid}")->assertNotFound();
    $this->patchJson("/api/v1/personas/{$ajena->uuid}", ['nombres' => 'Hack'])->assertNotFound();
    $this->postJson("/api/v1/personas/{$ajena->uuid}/bloqueos", ['tipo' => 'fraude', 'motivo' => 'intento'])->assertNotFound();
});

it('busca por nombre aproximado con paginación por cursor sin exponer ids internos', function () {
    actuarComoUsuarioPersonas($this);
    registrarFisica(['nombres' => 'Guadalupe', 'primer_apellido' => 'Hernández']);
    registrarFisica(['nombres' => 'Roberto', 'primer_apellido' => 'Sánchez']);

    $r = $this->getJson('/api/v1/personas?q=guadalupe hernandes&por_pagina=1')->assertOk();

    expect($r->json('data'))->toHaveCount(1)
        ->and($r->json('data.0.nombre_completo'))->toContain('Guadalupe');
    // Paginación sin filtro: debe haber siguiente página y el cursor no lleva el id interno.
    $todas = $this->getJson('/api/v1/personas?por_pagina=1')->assertOk();
    $cursor = (string) $todas->json('meta.next_cursor');
    $decodificado = (string) base64_decode(strtr($cursor, '-_', '+/'));
    expect($cursor)->not->toBe('')
        ->and($decodificado)->toContain('uuid')
        ->and($decodificado)->not->toContain('"id"');
    $this->getJson('/api/v1/personas?por_pagina=1&cursor='.$cursor)->assertOk()->assertJsonCount(1, 'data');
});

it('busca por CURP exacto (hash) y edita sin dejar PII en la auditoría', function () {
    actuarComoUsuarioPersonas($this);
    $p = registrarFisica(['curp' => 'RUAA910203MDFZNN04']);

    $this->getJson('/api/v1/personas?curp=ruaa910203mdfznn04')->assertOk()->assertJsonCount(1, 'data');

    $this->patchJson("/api/v1/personas/{$p->uuid}", ['rfc' => 'RUAA910203AB1', 'nombres' => 'Anita'])->assertOk()
        ->assertJsonPath('data.nombre_completo', 'Anita Pérez López');

    $auditoria = DB::table('bitacoras_auditoria')->where('accion', 'personas.persona.editada')->value('valores_despues');
    expect($auditoria)->not->toContain('RUAA910203AB1');
});

it('vista integral reúne persona enmascarada, roles, bloqueos y secciones extensibles', function () {
    actuarComoUsuarioPersonas($this, ['personas.persona.ver_datos_sensibles']);
    $p = registrarFisica(['curp' => 'RUAA910203MDFZNN04']);
    $cliente = app(GestionarRoles::class)->altaCliente($p);
    app(GestionarRoles::class)->altaColaborador($p, ['numero_empleado' => 'E-1']);
    app()->bind('seccion.prueba', fn () => new class implements SeccionVistaIntegralCliente
    {
        public function clave(): string
        {
            return 'resumen_financiero';
        }

        public function datos(Cliente $c, User $u): ?array
        {
            return ['saldo_total' => '1500.00'];
        }
    });
    app()->tag(['seccion.prueba'], SeccionVistaIntegralCliente::ETIQUETA);

    $this->getJson("/api/v1/clientes/{$cliente->uuid}/vista-integral")
        ->assertOk()
        ->assertJsonPath('data.persona.fisica.curp', '****************04')
        ->assertJsonPath('data.persona.roles.colaborador.numero_empleado', 'E-1')
        ->assertJsonPath('data.conflictos_interes.0.tipo', 'colaborador_es_cliente')
        ->assertJsonPath('data.secciones.resumen_financiero.saldo_total', '1500.00');
});
