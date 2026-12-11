<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rutas: planes de rotación de gestores titulares entre rutas (traspasos, cadenas y ciclos).
 *
 * Máquina de estados: borrador → validado → ejecutando → ejecutado | fallido; borrador|validado → cancelado.
 * La cartera sigue a la RUTA (Cobranza mueve las asignaciones al consumir rutas.rotacion_ejecutada).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planes_rotacion_ruta', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 30);
            $table->string('estado', 12)->default('borrador');
            $table->timestampTz('fecha_efectiva')->comment('vigente_desde de las nuevas asignaciones');
            $table->string('motivo', 500);
            $table->boolean('permite_sin_asignar')->default(false)->comment('Permite dejar rutas sin titular explícitamente');
            $table->jsonb('resultado_validacion')->nullable()->comment('Orden calculado, cadenas, ciclos, advertencias y errores');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('procesados')->default(0);
            $table->string('error', 1000)->nullable();
            $table->foreignId('creado_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('validado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('validado_en')->nullable();
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('autorizado_en')->nullable();
            $table->foreignId('ejecutado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('ejecucion_iniciada_en')->nullable();
            $table->timestampTz('ejecutado_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado', 'fecha_efectiva']);
        });
        DB::statement("ALTER TABLE planes_rotacion_ruta ADD CONSTRAINT planes_rotacion_ruta_estado_chk CHECK (estado IN ('borrador','validado','ejecutando','ejecutado','fallido','cancelado'))");
        DB::statement('ALTER TABLE planes_rotacion_ruta ADD CONSTRAINT planes_rotacion_ruta_segregacion_chk CHECK (autorizado_por IS NULL OR autorizado_por <> creado_por)');
        DB::statement('ALTER TABLE planes_rotacion_ruta ADD CONSTRAINT planes_rotacion_ruta_progreso_chk CHECK (procesados <= total)');

        Schema::create('movimientos_plan_rotacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('plan_id');
            $table->unsignedBigInteger('ruta_id');
            $table->foreignId('gestor_saliente_id')->nullable()->constrained('users')->restrictOnDelete()->comment('Titular esperado al ejecutar (NULL = ruta sin titular)');
            $table->foreignId('gestor_entrante_id')->nullable()->constrained('users')->restrictOnDelete()->comment('NULL = ruta queda sin asignar (requiere permite_sin_asignar)');
            $table->unsignedInteger('orden')->nullable()->comment('Calculado por el validador (dependencias)');
            $table->timestampTz('ejecutado_en')->nullable();
            $table->timestampsTz();

            $table->unique(['plan_id', 'ruta_id']);
            $table->index(['empresa_id', 'ruta_id']);
            $table->index(['empresa_id', 'gestor_entrante_id']);
            $table->foreign(['empresa_id', 'plan_id'])->references(['empresa_id', 'id'])->on('planes_rotacion_ruta')->cascadeOnDelete();
            $table->foreign(['empresa_id', 'ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE movimientos_plan_rotacion ADD CONSTRAINT movimientos_plan_rotacion_cambio_chk CHECK (gestor_saliente_id IS DISTINCT FROM gestor_entrante_id)');

        // Historial: de qué plan proviene cada asignación (perfil del colaborador / auditoría).
        Schema::table('historial_asignaciones_ruta', function (Blueprint $table) {
            $table->unsignedBigInteger('plan_rotacion_id')->nullable();
            $table->foreign(['empresa_id', 'plan_rotacion_id'])->references(['empresa_id', 'id'])->on('planes_rotacion_ruta')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('historial_asignaciones_ruta', 'plan_rotacion_id')) {
            Schema::table('historial_asignaciones_ruta', function (Blueprint $table) {
                $table->dropForeign(['empresa_id', 'plan_rotacion_id']);
                $table->dropColumn('plan_rotacion_id');
            });
        }
        Schema::dropIfExists('movimientos_plan_rotacion');
        Schema::dropIfExists('planes_rotacion_ruta');
    }
};
