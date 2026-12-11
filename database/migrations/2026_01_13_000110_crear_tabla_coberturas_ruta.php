<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rutas: coberturas de ruta por GESTOR VOLANTE cuando el gestor fijo está ausente
 * (incapacidad, enfermedad, vacaciones, baja, permiso, otro).
 *
 * Restricción de exclusión (btree_gist): una ruta no puede tener dos coberturas programadas/activas
 * con vigencias traslapadas. La vigencia es [desde, hasta) con hasta NULL = indefinida.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        Schema::create('coberturas_ruta', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('ruta_id');
            $table->foreignId('gestor_titular_id')->nullable()->constrained('users')->nullOnDelete()->comment('Gestor fijo ausente (titular al crear)');
            $table->foreignId('gestor_volante_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('sucursal_volante_id')->nullable()->comment('Sucursal a la que pertenece el volante (asignación organizacional)');
            $table->boolean('entre_sucursales')->default(false)->comment('Volante de otra sucursal: exige autorización regional o superior');
            $table->string('motivo', 15);
            $table->string('detalle', 500)->nullable();
            $table->timestampTz('desde');
            $table->timestampTz('hasta')->nullable();
            $table->string('estado', 12)->default('programada');
            $table->foreignId('solicitada_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('autorizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('autorizada_en')->nullable();
            $table->foreignId('finalizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('finalizada_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'ruta_id', 'desde']);
            $table->index(['empresa_id', 'gestor_volante_id', 'desde']);
            $table->foreign(['empresa_id', 'ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_volante_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE coberturas_ruta ADD CONSTRAINT coberturas_ruta_motivo_chk CHECK (motivo IN ('incapacidad','enfermedad','vacaciones','baja','permiso','otro'))");
        DB::statement("ALTER TABLE coberturas_ruta ADD CONSTRAINT coberturas_ruta_estado_chk CHECK (estado IN ('programada','activa','finalizada','cancelada'))");
        DB::statement('ALTER TABLE coberturas_ruta ADD CONSTRAINT coberturas_ruta_vigencia_chk CHECK (hasta IS NULL OR hasta > desde)');
        DB::statement('ALTER TABLE coberturas_ruta ADD CONSTRAINT coberturas_ruta_volante_chk CHECK (gestor_volante_id IS DISTINCT FROM gestor_titular_id)');
        DB::statement(<<<'SQL'
            ALTER TABLE coberturas_ruta ADD CONSTRAINT coberturas_ruta_sin_traslape
                EXCLUDE USING gist (ruta_id WITH =, tstzrange(desde, COALESCE(hasta, 'infinity'::timestamptz), '[)') WITH &&)
                WHERE (estado IN ('programada','activa'))
        SQL);

        DB::statement('ALTER TABLE historial_asignaciones_ruta ADD CONSTRAINT historial_asignaciones_ruta_cobertura_fk
            FOREIGN KEY (empresa_id, cobertura_id) REFERENCES coberturas_ruta (empresa_id, id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE IF EXISTS historial_asignaciones_ruta DROP CONSTRAINT IF EXISTS historial_asignaciones_ruta_cobertura_fk');
        Schema::dropIfExists('coberturas_ruta');
    }
};
