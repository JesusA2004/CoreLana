<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Jerarquía organizacional: Empresa → Región → Zona → Sucursal → Nodo operativo.
 * Región y zona son opcionales (una sucursal puede colgar directo de la empresa).
 * Las cajas (dominio Caja) referencian nodos_operativos/sucursales.
 *
 * Geoespacial: geography(Point,4326) en metros, índices GiST (docs/geolocalizacion.md).
 * latitud/longitud son columnas GENERADAS a partir de `ubicacion` (solo lectura).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regiones', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40);
            $table->string('nombre', 150);
            $table->foreignId('responsable_usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('estado', 15)->default('activa');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
            $table->unique(['empresa_id', 'id']);
        });

        Schema::create('zonas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('region_id')->nullable();
            $table->string('clave', 40);
            $table->string('nombre', 150);
            $table->foreignId('responsable_usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('estado', 15)->default('activa');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'region_id']);
            // FK compuesta: la región debe ser de la MISMA empresa.
            $table->foreign(['empresa_id', 'region_id'])->references(['empresa_id', 'id'])->on('regiones')->restrictOnDelete();
        });

        Schema::create('sucursales', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('region_id')->nullable()->comment('Desnormalizado desde la zona para resolver ámbitos');
            $table->unsignedBigInteger('zona_id')->nullable();
            $table->string('codigo', 40);
            $table->string('nombre', 150);
            $table->string('prefijo_contrato', 3)->nullable()->comment('3 letras para el número de contrato, p. ej. ORI (Orizaba) → ORI26S0001');
            $table->string('calle', 200)->nullable();
            $table->string('numero_exterior', 30)->nullable();
            $table->string('numero_interior', 30)->nullable();
            $table->string('colonia', 150)->nullable();
            $table->string('municipio', 150)->nullable();
            $table->string('estado_geografico', 100)->nullable();
            $table->string('codigo_postal', 10)->nullable();
            $table->char('pais', 2)->default('MX');
            $table->string('telefono', 30)->nullable();
            $table->foreignId('responsable_usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('zona_horaria', 64)->nullable()->comment('NULL = la de la empresa');
            $table->decimal('limite_efectivo', 24, 2)->nullable()->comment('Efectivo máximo en la sucursal');
            $table->decimal('limite_desembolso_diario', 24, 2)->nullable();
            $table->string('estado', 15)->default('activa');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'codigo']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'region_id']);
            $table->index(['empresa_id', 'zona_id']);
            $table->foreign(['empresa_id', 'region_id'])->references(['empresa_id', 'id'])->on('regiones')->restrictOnDelete();
            $table->foreign(['empresa_id', 'zona_id'])->references(['empresa_id', 'id'])->on('zonas')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE sucursales ADD CONSTRAINT sucursales_prefijo_contrato_chk CHECK (prefijo_contrato IS NULL OR prefijo_contrato ~ '^[A-Z]{3}$')");
        DB::statement('CREATE UNIQUE INDEX sucursales_prefijo_contrato_unico ON sucursales (empresa_id, prefijo_contrato) WHERE prefijo_contrato IS NOT NULL');
        DB::statement('ALTER TABLE sucursales ADD COLUMN ubicacion geography(Point, 4326) NULL');
        DB::statement('ALTER TABLE sucursales ADD COLUMN latitud double precision GENERATED ALWAYS AS (ST_Y(ubicacion::geometry)) STORED');
        DB::statement('ALTER TABLE sucursales ADD COLUMN longitud double precision GENERATED ALWAYS AS (ST_X(ubicacion::geometry)) STORED');
        DB::statement('CREATE INDEX sucursales_ubicacion_gist ON sucursales USING GIST (ubicacion)');
        DB::statement('ALTER TABLE sucursales ADD CONSTRAINT sucursales_limites_chk CHECK ((limite_efectivo IS NULL OR limite_efectivo >= 0) AND (limite_desembolso_diario IS NULL OR limite_desembolso_diario >= 0))');

        Schema::create('tipos_nodo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40);
            $table->string('nombre', 120);
            $table->string('tipo_base', 30);
            $table->boolean('es_movil')->default(false);
            $table->boolean('requiere_geocerca')->default(false);
            $table->boolean('activo')->default(true);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
            $table->unique(['empresa_id', 'id']);
        });
        DB::statement("ALTER TABLE tipos_nodo ADD CONSTRAINT tipos_nodo_tipo_base_chk CHECK (tipo_base IN ('fijo','movil','ruta_cobranza','punto_atencion','punto_pago','modulo_temporal','oficina_auxiliar'))");

        Schema::create('nodos_operativos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('sucursal_id');
            $table->unsignedBigInteger('tipo_nodo_id');
            $table->string('codigo', 40);
            $table->string('nombre', 150);
            $table->foreignId('responsable_usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('limite_efectivo', 24, 2)->nullable();
            $table->string('estado_operativo', 15)->default('activo');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'codigo']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'sucursal_id']);
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'tipo_nodo_id'])->references(['empresa_id', 'id'])->on('tipos_nodo')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE nodos_operativos ADD COLUMN ubicacion geography(Point, 4326) NULL');
        DB::statement('ALTER TABLE nodos_operativos ADD COLUMN latitud double precision GENERATED ALWAYS AS (ST_Y(ubicacion::geometry)) STORED');
        DB::statement('ALTER TABLE nodos_operativos ADD COLUMN longitud double precision GENERATED ALWAYS AS (ST_X(ubicacion::geometry)) STORED');
        DB::statement('ALTER TABLE nodos_operativos ADD COLUMN cobertura geography(MultiPolygon, 4326) NULL');
        DB::statement('CREATE INDEX nodos_operativos_ubicacion_gist ON nodos_operativos USING GIST (ubicacion)');
        DB::statement('CREATE INDEX nodos_operativos_cobertura_gist ON nodos_operativos USING GIST (cobertura)');
        DB::statement("ALTER TABLE nodos_operativos ADD CONSTRAINT nodos_operativos_estado_chk CHECK (estado_operativo IN ('activo','suspendido','inactivo','cerrado'))");
        DB::statement('ALTER TABLE nodos_operativos ADD CONSTRAINT nodos_operativos_limite_chk CHECK (limite_efectivo IS NULL OR limite_efectivo >= 0)');

        // Historial de responsable/estado del nodo: cada cambio cierra el renglón vigente y abre otro.
        Schema::create('historial_asignaciones_nodo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('nodo_operativo_id');
            $table->foreignId('responsable_usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('estado_operativo', 15);
            $table->timestampTz('vigente_desde');
            $table->timestampTz('vigente_hasta')->nullable();
            $table->string('motivo', 300)->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('creado_en')->useCurrent();

            $table->index(['empresa_id', 'nodo_operativo_id', 'vigente_desde']);
            $table->foreign(['empresa_id', 'nodo_operativo_id'])->references(['empresa_id', 'id'])->on('nodos_operativos')->restrictOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX historial_asignaciones_nodo_vigente ON historial_asignaciones_nodo (nodo_operativo_id) WHERE vigente_hasta IS NULL');

        Schema::create('horarios_operacion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('nodo_operativo_id')->nullable();
            $table->unsignedSmallInteger('dia_semana')->comment('ISO-8601: 1 = lunes … 7 = domingo');
            $table->time('apertura');
            $table->time('cierre');
            $table->string('zona_horaria', 64);
            $table->boolean('activo')->default(true);
            $table->timestampsTz();

            $table->index(['empresa_id', 'sucursal_id', 'dia_semana']);
            $table->index(['empresa_id', 'nodo_operativo_id', 'dia_semana']);
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'nodo_operativo_id'])->references(['empresa_id', 'id'])->on('nodos_operativos')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE horarios_operacion ADD CONSTRAINT horarios_operacion_destino_chk CHECK ((sucursal_id IS NULL) <> (nodo_operativo_id IS NULL))');
        DB::statement('ALTER TABLE horarios_operacion ADD CONSTRAINT horarios_operacion_dia_chk CHECK (dia_semana BETWEEN 1 AND 7)');
        DB::statement('ALTER TABLE horarios_operacion ADD CONSTRAINT horarios_operacion_rango_chk CHECK (cierre > apertura)');

        foreach (['regiones', 'zonas', 'sucursales'] as $tabla) {
            DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_estado_chk CHECK (estado IN ('activa','inactiva'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('horarios_operacion');
        Schema::dropIfExists('historial_asignaciones_nodo');
        Schema::dropIfExists('nodos_operativos');
        Schema::dropIfExists('tipos_nodo');
        Schema::dropIfExists('sucursales');
        Schema::dropIfExists('zonas');
        Schema::dropIfExists('regiones');
    }
};
