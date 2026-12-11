<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cortes y reportes (3/3): motor de reportes asíncronos.
 *
 *  - vistas_reporte: diseños (columnas, encabezados, formatos, filtros, agrupación con subtotales,
 *    orden, opciones PDF) por empresa (compartidos, usuario_id NULL) o por usuario (privados).
 *    Los layouts Lendus son fijos y NO tienen vistas.
 *  - solicitudes_reporte: en_cola → procesando → completado|fallido|cancelado (→ expirado), progreso,
 *    archivo (ruta/tamaño/sha256), expiración. Dedupe en BD: un mismo usuario no puede tener dos
 *    solicitudes activas con la misma huella (tipo + parámetros + vista + formato).
 *  - historial_estados_reporte: bitácora inmutable de transiciones.
 *  - equivalencias_lendus: catálogo CoreLana → texto Lendus por empresa (estado_credito, producto…).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vistas_reporte', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo_reporte', 60);
            $table->string('nombre', 120);
            $table->string('descripcion', 500)->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->cascadeOnDelete()->comment('NULL = vista compartida de la empresa');
            $table->jsonb('configuracion');
            $table->boolean('activa')->default(true);
            $table->foreignId('creada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('actualizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'tipo_reporte', 'usuario_id']);
        });
        DB::statement('CREATE UNIQUE INDEX vistas_reporte_nombre_un ON vistas_reporte (empresa_id, tipo_reporte, usuario_id, lower(nombre)) NULLS NOT DISTINCT');

        Schema::create('solicitudes_reporte', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo_reporte', 60);
            $table->unsignedBigInteger('vista_id')->nullable();
            $table->jsonb('parametros');
            $table->jsonb('diseno')->comment('Diseño resuelto (columnas, agrupación, orden, PDF) congelado al solicitar');
            $table->char('huella', 64)->comment('sha256(tipo|parámetros|diseño|formato) para dedupe');
            $table->string('formato', 5);
            $table->string('estado', 12)->default('en_cola');
            $table->unsignedBigInteger('procesados')->default(0);
            $table->unsignedBigInteger('total')->nullable();
            $table->foreignId('solicitado_por')->constrained('users')->restrictOnDelete();
            $table->string('conexion_lectura', 30)->default('reportes');
            $table->string('disco', 30)->nullable();
            $table->string('archivo_ruta', 300)->nullable();
            $table->string('nombre_archivo', 200)->nullable();
            $table->unsignedBigInteger('archivo_tamano')->nullable();
            $table->char('archivo_sha256', 64)->nullable();
            $table->unsignedInteger('intentos')->default(0);
            $table->timestampTz('iniciado_en')->nullable();
            $table->timestampTz('latido_en')->nullable()->comment('Último progreso del trabajo (detección de huérfanos)');
            $table->timestampTz('completado_en')->nullable();
            $table->timestampTz('cancelacion_solicitada_en')->nullable();
            $table->timestampTz('cancelado_en')->nullable();
            $table->foreignId('cancelado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('expira_en')->nullable();
            $table->text('error')->nullable();
            $table->unsignedBigInteger('corte_id')->nullable()->comment('Corte cerrado del que se leyó (reproducible)');
            $table->jsonb('versiones_kpi')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado', 'id']);
            $table->index(['estado', 'id']);
            $table->index(['empresa_id', 'solicitado_por', 'created_at']);
            $table->index(['estado', 'expira_en']);
            $table->foreign(['empresa_id', 'vista_id'])->references(['empresa_id', 'id'])->on('vistas_reporte')->restrictOnDelete();
            $table->foreign(['empresa_id', 'corte_id'])->references(['empresa_id', 'id'])->on('cortes')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE solicitudes_reporte ADD CONSTRAINT solicitudes_reporte_chk CHECK (
            formato IN ('xlsx','csv','pdf')
            AND estado IN ('en_cola','procesando','completado','fallido','cancelado','expirado')
            AND (total IS NULL OR procesados <= total OR estado <> 'completado')
            AND (estado <> 'completado' OR (archivo_ruta IS NOT NULL AND archivo_sha256 IS NOT NULL AND completado_en IS NOT NULL)))");
        DB::statement("CREATE UNIQUE INDEX solicitudes_reporte_dedupe ON solicitudes_reporte (empresa_id, solicitado_por, huella) WHERE estado IN ('en_cola','procesando')");

        Schema::create('historial_estados_reporte', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_id');
            $table->string('estado_anterior', 12)->nullable();
            $table->string('estado_nuevo', 12);
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo', 500)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['empresa_id', 'solicitud_id']);
            $table->foreign(['empresa_id', 'solicitud_id'])->references(['empresa_id', 'id'])->on('solicitudes_reporte')->restrictOnDelete();
        });
        DB::statement('CREATE TRIGGER historial_estados_reporte_inmutable BEFORE UPDATE OR DELETE ON historial_estados_reporte FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');

        Schema::create('equivalencias_lendus', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('catalogo', 40);
            $table->string('valor_corelana', 120);
            $table->string('valor_lendus', 200);
            $table->boolean('activa')->default(true);
            $table->foreignId('actualizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'catalogo', 'valor_corelana']);
        });
        DB::statement("ALTER TABLE equivalencias_lendus ADD CONSTRAINT equivalencias_lendus_catalogo_chk CHECK (catalogo IN (
            'estado_credito','subestado_credito','producto','sucursal','oficina','clase_transaccion','operacion','concepto',
            'frecuencia','origen_credito','tipo_credito','tipo_cliente','estado_pago','estado_gasto','medio_desembolso','puesto'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('equivalencias_lendus');
        Schema::dropIfExists('historial_estados_reporte');
        Schema::dropIfExists('solicitudes_reporte');
        Schema::dropIfExists('vistas_reporte');
    }
};
