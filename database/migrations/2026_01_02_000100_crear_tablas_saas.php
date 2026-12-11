<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SaaS: planes de plataforma, suscripciones por empresa, módulos activables,
 * límites configurables y configuraciones tipadas por empresa.
 *
 * Propietario: Organización + SaaS (ver CLAUDE.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Catálogo de plataforma (no pertenece a una empresa).
        Schema::create('planes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('clave', 40)->unique();
            $table->string('nombre', 120);
            $table->text('descripcion')->nullable();
            $table->decimal('precio_mensual', 24, 2)->default(0);
            $table->char('moneda', 3)->default('MXN');
            $table->boolean('activo')->default(true);
            $table->timestampsTz();
        });

        Schema::create('modulos_plan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('planes')->cascadeOnDelete();
            $table->string('modulo', 60)->comment('Clave del módulo, p. ej. cobranza, caja, reportes');
            $table->timestampsTz();

            $table->unique(['plan_id', 'modulo']);
        });

        Schema::create('limites_plan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('planes')->cascadeOnDelete();
            $table->string('recurso', 60)->comment('sucursales, nodos_operativos, dispositivos, usuarios, ...');
            $table->unsignedInteger('maximo');
            $table->timestampsTz();

            $table->unique(['plan_id', 'recurso']);
        });

        Schema::create('suscripciones', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('plan_id')->constrained('planes')->restrictOnDelete();
            $table->string('estado', 20)->default('activa');
            $table->timestampTz('vigente_desde');
            $table->timestampTz('vigente_hasta')->nullable()->comment('NULL = indefinida');
            $table->timestampsTz();

            $table->index(['empresa_id', 'estado', 'vigente_desde']);
        });
        DB::statement("ALTER TABLE suscripciones ADD CONSTRAINT suscripciones_estado_chk CHECK (estado IN ('prueba','activa','suspendida','cancelada','vencida'))");
        DB::statement('ALTER TABLE suscripciones ADD CONSTRAINT suscripciones_vigencia_chk CHECK (vigente_hasta IS NULL OR vigente_hasta > vigente_desde)');

        Schema::create('modulos_empresa', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('modulo', 60);
            $table->boolean('activo')->default(true);
            $table->timestampTz('activado_en')->nullable();
            $table->timestampTz('desactivado_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'modulo']);
        });

        // Configuraciones por empresa. Se usa JSONB en `valor` porque la tabla es un
        // almacén clave/valor TIPADO (texto, entero, decimal, booleano, lista, objeto):
        // la columna `tipo` declara y valida el tipo; nunca se guardan montos como número
        // JSON (los decimales se guardan como cadena).
        Schema::create('configuraciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 120)->comment('p. ej. seguridad.token.dias_vigencia, saas.limite.sucursales');
            $table->string('tipo', 15);
            $table->jsonb('valor');
            $table->text('descripcion')->nullable();
            $table->foreignId('actualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
        });
        DB::statement("ALTER TABLE configuraciones ADD CONSTRAINT configuraciones_tipo_chk CHECK (tipo IN ('texto','entero','decimal','booleano','lista','objeto'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('configuraciones');
        Schema::dropIfExists('modulos_empresa');
        Schema::dropIfExists('suscripciones');
        Schema::dropIfExists('limites_plan');
        Schema::dropIfExists('modulos_plan');
        Schema::dropIfExists('planes');
    }
};
