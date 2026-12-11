<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Núcleo — Retención de datos (docs/retencion-datos.md).
 *
 * registros_retencion: una fila por tabla y política en cada ejecución (simulación o real) de la
 * depuración por lotes (App\Nucleo\Retencion) o del archivo de particiones de auditoría. Es el
 * "registro de lo depurado por tabla": inmutable (solo INSERT) y global de plataforma (las
 * políticas de retención son globales; no lleva empresa_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registros_retencion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('tabla', 120);
            $table->string('politica', 120);
            $table->string('accion', 30)->comment('eliminacion_lotes | archivo_particion');
            $table->string('modo', 15)->comment('simulacion | ejecucion');
            $table->string('resultado', 15)->comment('exito | parcial | rechazada | error');
            $table->unsignedBigInteger('filas_candidatas')->default(0);
            $table->unsignedBigInteger('filas_eliminadas')->default(0);
            $table->unsignedBigInteger('filas_archivadas')->default(0);
            $table->unsignedInteger('lotes')->default(0);
            $table->timestampTz('desde')->nullable()->comment('Fecha más antigua afectada');
            $table->timestampTz('hasta')->nullable()->comment('Límite de la política: se depura lo anterior a esta fecha');
            $table->unsignedInteger('duracion_ms')->default(0);
            $table->string('archivo', 300)->nullable()->comment('Ruta del archivo comprimido (archivo de particiones)');
            $table->char('hash_sha256', 64)->nullable();
            $table->text('error')->nullable();
            $table->jsonb('metadatos')->nullable();
            $table->foreignId('ejecutado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('ejecutado_en')->useCurrent();

            $table->index(['tabla', 'ejecutado_en']);
            $table->index('ejecutado_en');
        });

        DB::statement("ALTER TABLE registros_retencion ADD CONSTRAINT registros_retencion_modo_chk CHECK (modo IN ('simulacion','ejecucion'))");
        DB::statement("ALTER TABLE registros_retencion ADD CONSTRAINT registros_retencion_resultado_chk CHECK (resultado IN ('exito','parcial','rechazada','error'))");
        DB::statement("ALTER TABLE registros_retencion ADD CONSTRAINT registros_retencion_accion_chk CHECK (accion IN ('eliminacion_lotes','archivo_particion'))");
        DB::statement('CREATE TRIGGER registros_retencion_inmutable BEFORE UPDATE OR DELETE ON registros_retencion FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');
    }

    public function down(): void
    {
        Schema::dropIfExists('registros_retencion');
    }
};
