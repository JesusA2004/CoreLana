<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cobranza (2/3): metas y efectividad de cobranza (paridad Lendus/Reportes V12.9.4, docs/cobranza.md §5).
 *
 *  - periodos_cobranza: rango [desde, hasta] (opcionalmente ligado a periodos_reporte de Reportes, sin FK
 *    porque esa tabla es posterior). abierto → cerrado (una vez; trigger).
 *  - metas_cobranza_detalle: foto AL ABRIR por cuota (sano por cobrar de capital + interés + IVA de cuotas
 *    con vencimiento en el periodo) con el gestor titular, la ruta y la sucursal vigentes al inicio. Inmutable.
 *  - metas_cobranza: agregado por alcance (gestor | ruta | sucursal). Inmutable.
 *  - resultados_efectividad: foto AL CERRAR (cobrado S/A/V, porcentajes como fracción, mora). Inmutable:
 *    un periodo cerrado siempre reporta lo mismo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('periodos_cobranza', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40);
            $table->string('nombre', 120);
            $table->date('desde');
            $table->date('hasta');
            $table->unsignedBigInteger('periodo_reporte_id')->nullable()->comment('periodos_reporte (Reportes), sin FK');
            $table->unsignedSmallInteger('dias_tolerancia_sano')->default(0)->comment('Copia de la configuración al abrir');
            $table->string('estado', 10)->default('abierto');
            $table->foreignId('generado_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('generado_en');
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('cerrado_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
            $table->unique(['empresa_id', 'desde', 'hasta']);
            $table->unique(['empresa_id', 'id']);
        });
        DB::statement("ALTER TABLE periodos_cobranza ADD CONSTRAINT periodos_cobranza_chk CHECK (hasta >= desde AND estado IN ('abierto','cerrado')
            AND ((estado = 'cerrado') = (cerrado_en IS NOT NULL)))");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION cobranza_proteger_periodo() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Los periodos de cobranza no se eliminan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado = 'cerrado' THEN
                    RAISE EXCEPTION 'El periodo de cobranza % está cerrado', OLD.clave USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF (to_jsonb(NEW) - 'estado' - 'cerrado_por' - 'cerrado_en' - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'estado' - 'cerrado_por' - 'cerrado_en' - 'updated_at') THEN
                    RAISE EXCEPTION 'El periodo % solo admite cerrarse', OLD.clave USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER periodos_cobranza_proteger BEFORE UPDATE OR DELETE ON periodos_cobranza FOR EACH ROW EXECUTE FUNCTION cobranza_proteger_periodo();
        SQL);

        Schema::create('metas_cobranza_detalle', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('periodo_id');
            $table->unsignedBigInteger('credito_id');
            $table->unsignedBigInteger('cuota_id');
            $table->unsignedSmallInteger('numero_cuota');
            $table->date('fecha_vencimiento');
            $table->foreignId('gestor_id')->nullable()->constrained('users')->restrictOnDelete()->comment('Titular vigente al inicio del periodo');
            $table->unsignedBigInteger('ruta_id')->nullable();
            $table->unsignedBigInteger('sucursal_id');
            $table->decimal('monto_meta', 24, 2)->comment('Sano por cobrar neto de la cuota al inicio del periodo');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['periodo_id', 'cuota_id']);
            $table->index(['empresa_id', 'periodo_id', 'credito_id']);
            $table->foreign(['empresa_id', 'periodo_id'])->references(['empresa_id', 'id'])->on('periodos_cobranza')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cuota_id'])->references(['empresa_id', 'id'])->on('cuotas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE metas_cobranza_detalle ADD CONSTRAINT metas_cobranza_detalle_chk CHECK (monto_meta >= 0)');

        Schema::create('metas_cobranza', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('periodo_id');
            $table->string('alcance_tipo', 10)->comment('gestor | ruta | sucursal');
            $table->unsignedBigInteger('alcance_id');
            $table->decimal('monto_meta', 24, 2);
            $table->unsignedInteger('contratos');
            $table->unsignedInteger('cuotas');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['periodo_id', 'alcance_tipo', 'alcance_id']);
            $table->index(['empresa_id', 'periodo_id', 'alcance_tipo']);
            $table->foreign(['empresa_id', 'periodo_id'])->references(['empresa_id', 'id'])->on('periodos_cobranza')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE metas_cobranza ADD CONSTRAINT metas_cobranza_chk CHECK (alcance_tipo IN ('gestor','ruta','sucursal') AND monto_meta >= 0)");

        Schema::create('resultados_efectividad', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('periodo_id');
            $table->string('alcance_tipo', 10);
            $table->unsignedBigInteger('alcance_id');
            $table->decimal('monto_meta', 24, 2);
            $table->decimal('cobrado_sano', 24, 2);
            $table->decimal('cobrado_atraso', 24, 2);
            $table->decimal('cobrado_vencido', 24, 2);
            $table->decimal('cobrado_total', 24, 2);
            $table->decimal('porcentaje_sano', 20, 12)->nullable()->comment('Fracción; nulo sin meta');
            $table->decimal('porcentaje_atraso', 20, 12)->nullable();
            $table->decimal('porcentaje_vencido', 20, 12)->nullable();
            $table->decimal('porcentaje_efectividad', 20, 12)->nullable()->comment('Σ S+A+V ÷ meta, sin tope');
            $table->decimal('mora', 24, 2)->comment('meta − cobrado (puede ser negativa)');
            $table->unsignedInteger('contratos_meta');
            $table->unsignedInteger('contratos_cobrados');
            $table->timestampTz('calculado_en');

            $table->unique(['periodo_id', 'alcance_tipo', 'alcance_id']);
            $table->index(['empresa_id', 'periodo_id', 'alcance_tipo']);
            $table->foreign(['empresa_id', 'periodo_id'])->references(['empresa_id', 'id'])->on('periodos_cobranza')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE resultados_efectividad ADD CONSTRAINT resultados_efectividad_chk CHECK (alcance_tipo IN ('gestor','ruta','sucursal') AND monto_meta >= 0)");

        foreach (['metas_cobranza_detalle', 'metas_cobranza', 'resultados_efectividad'] as $tabla) {
            DB::unprepared("CREATE TRIGGER {$tabla}_inmutable BEFORE UPDATE OR DELETE ON {$tabla} FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('resultados_efectividad');
        Schema::dropIfExists('metas_cobranza');
        Schema::dropIfExists('metas_cobranza_detalle');
        Schema::dropIfExists('periodos_cobranza');
        DB::statement('DROP FUNCTION IF EXISTS cobranza_proteger_periodo()');
    }
};
