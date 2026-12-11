<?php

use App\Dominios\Reportes\Permisos;
use Tests\Feature\Reportes\Soporte\EscenarioReportes as R;

beforeEach(function () {
    $this->empresa = R::empresa();
});

it('configura un calendario operativo, muestra la vista previa y genera periodos (idempotente)', function () {
    $u = usuarioConPermisos($this->empresa, [Permisos::CALENDARIO_VER, Permisos::CALENDARIO_GESTIONAR, Permisos::PERIODO_CERRAR]);
    $h = encabezadosApi($u, $this->empresa);

    $this->postJson('/api/v1/reportes/calendarios/vista-previa', ['tipo' => 'mes_operativo_4_semanas', 'fecha_ancla' => '2000-01-05', 'dia_inicio_semana' => 1, 'anio' => 2028], $h)
        ->assertOk()->assertJsonCount(13, 'data')->assertJsonPath('data.12.hasta', '2029-01-07')->assertJsonPath('data.12.semanas', 5);

    $c = $this->postJson('/api/v1/reportes/calendarios', ['clave' => 'operativo', 'nombre' => 'Mes operativo', 'tipo' => 'mes_operativo_4_semanas', 'fecha_ancla' => '2000-01-05', 'es_principal' => true], $h)->assertCreated();
    $uuid = $c->json('data.uuid');
    $this->postJson("/api/v1/reportes/calendarios/{$uuid}/generar", ['anio' => 2026], $h)->assertCreated()->assertJsonCount(13, 'data')->assertJsonPath('data.0.clave', 'P01-2026');
    $this->postJson("/api/v1/reportes/calendarios/{$uuid}/generar", ['anio' => 2026], $h)->assertCreated()->assertJsonCount(13, 'data');
    $this->postJson("/api/v1/reportes/calendarios/{$uuid}/periodos/P01-2026/cerrar", [], $h)->assertOk()->assertJsonPath('data.estado', 'cerrado');
    // Ya hay periodos: las reglas de fechas no cambian.
    $this->patchJson("/api/v1/reportes/calendarios/{$uuid}", ['fecha_ancla' => '2000-01-01'], $h)->assertStatus(409);
});

it('exige permiso para configurar calendarios', function () {
    $u = usuarioConPermisos($this->empresa, [Permisos::CALENDARIO_VER]);
    $this->postJson('/api/v1/reportes/calendarios', ['clave' => 'x', 'nombre' => 'X', 'tipo' => 'mes_natural'], encabezadosApi($u, $this->empresa))->assertForbidden();
});
