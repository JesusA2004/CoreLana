<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Revisiones (bandeja de mesa de control). Ver docs/revisiones.md.
 *
 *  - casos_revision: ÍNDICE materializado de los pendientes que cada dominio dueño deja "en revisión"
 *    (pagos en_revision, operaciones offline en_revision, diferencias de caja, gastos por autorizar…).
 *    La verdad sigue en la tabla del dueño; aquí solo hay lo necesario para listar rápido, asignar, medir
 *    y escalar. Un caso por (empresa, tipo, fuente_uuid). Se alimenta por eventos outbox de los dueños y
 *    por la conciliación periódica (corelana:revisiones:conciliar), ambas idempotentes.
 *    Estados: abierto → asignado → resuelto | descartado (con motivo). resuelto → abierto solo si el
 *    origen vuelve a quedar pendiente (reapertura registrada en el historial).
 *  - historial_casos_revision: bitácora INMUTABLE de cada cambio del caso.
 *  - politicas_sla_revision: SLA configurable por tipo de caso y empresa (horas para atender y horas
 *    adicionales antes de escalar al gerente).
 */
return new class extends Migration
{
    private const ESTADOS = "'abierto','asignado','resuelto','descartado'";

    public function up(): void
    {
        Schema::create('casos_revision', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 60)->comment('Tipo de caso = FuenteCasosRevision::tipo() (p. ej. pagos.pago_en_revision)');
            $table->uuid('fuente_uuid')->comment('uuid público del registro del dominio dueño');
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('ruta_id')->nullable()->comment('Ruta (dominio Rutas, sin FK)');
            $table->decimal('monto', 24, 2)->nullable();
            $table->smallInteger('prioridad')->default(2)->comment('1 alta, 2 normal, 3 baja');
            $table->string('motivo', 80)->comment('Código del motivo según el dueño (sin PII)');
            $table->string('resumen', 300);
            $table->foreignId('generado_por')->nullable()->constrained('users')->nullOnDelete()->comment('Quien generó la operación (no puede resolver su propio caso)');
            $table->jsonb('involucrados')->default(DB::raw("'[]'::jsonb"))->comment('Ids de usuarios que tampoco pueden resolverlo (segregación)');
            $table->timestampTz('ocurrido_en')->comment('Cuándo quedó pendiente en el origen (base de antigüedad y SLA)');
            $table->string('estado', 15)->default('abierto');
            $table->foreignId('asignado_a')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('asignado_en')->nullable();
            $table->timestampTz('vence_en')->comment('SLA: ocurrido_en + horas de la política del tipo');
            $table->smallInteger('nivel_escalamiento')->default(0)->comment('0 sin escalar, 1 supervisor, 2 gerente');
            $table->timestampTz('escalado_en')->nullable();
            $table->foreignId('resuelto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resuelto_en')->nullable();
            $table->string('accion_resolucion', 60)->nullable()->comment('Acción del dueño, resuelto_en_origen o descartado');
            $table->string('motivo_descarte', 1000)->nullable();
            $table->jsonb('referencias')->default(DB::raw("'{}'::jsonb"))->comment('uuids relacionados (crédito, pago, operación…)');
            $table->timestampTz('sincronizado_en')->comment('Última vez que se comparó con el origen');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'tipo', 'fuente_uuid']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado', 'vence_en']);
            $table->index(['empresa_id', 'sucursal_id', 'estado']);
            $table->index(['empresa_id', 'asignado_a', 'estado']);
            $table->index(['empresa_id', 'tipo', 'estado']);
            $table->index(['empresa_id', 'resuelto_por', 'resuelto_en']);
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE casos_revision ADD CONSTRAINT casos_revision_chk CHECK (
            estado IN ('.self::ESTADOS.')
            AND prioridad BETWEEN 1 AND 3
            AND nivel_escalamiento BETWEEN 0 AND 2
            AND (monto IS NULL OR monto >= 0)
            AND (estado <> \'asignado\' OR asignado_a IS NOT NULL)
            AND ((estado IN (\'resuelto\',\'descartado\')) = (resuelto_en IS NOT NULL))
            AND (estado <> \'descartado\' OR (motivo_descarte IS NOT NULL AND length(motivo_descarte) >= 10))
        )');
        // Un descartado es final.
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION corelana_casos_revision_transicion() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.empresa_id <> NEW.empresa_id OR OLD.tipo <> NEW.tipo OR OLD.fuente_uuid <> NEW.fuente_uuid THEN
                    RAISE EXCEPTION 'casos_revision: empresa, tipo y fuente son inmutables';
                END IF;
                IF OLD.estado = 'descartado' AND (NEW.estado <> 'descartado' OR NEW.resuelto_en IS DISTINCT FROM OLD.resuelto_en) THEN
                    RAISE EXCEPTION 'casos_revision: un caso descartado es final';
                END IF;
                RETURN NEW;
            END $$
        SQL);
        DB::statement('CREATE TRIGGER casos_revision_transicion BEFORE UPDATE ON casos_revision FOR EACH ROW EXECUTE FUNCTION corelana_casos_revision_transicion()');
        DB::statement('CREATE TRIGGER casos_revision_sin_borrado BEFORE DELETE ON casos_revision FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');

        Schema::create('historial_casos_revision', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('caso_id');
            $table->string('evento', 30)->comment('creado | actualizado | asignado | tomado | accion_aplicada | resuelto | resuelto_en_origen | reabierto | descartado | escalado');
            $table->string('estado_anterior', 15)->nullable();
            $table->string('estado_nuevo', 15);
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('datos')->nullable()->comment('Sin PII: acción, códigos, uuids');
            $table->timestampTz('ocurrido_en');

            $table->index(['empresa_id', 'caso_id', 'id']);
            $table->index(['empresa_id', 'usuario_id', 'ocurrido_en']);
            $table->foreign(['empresa_id', 'caso_id'])->references(['empresa_id', 'id'])->on('casos_revision')->restrictOnDelete();
        });
        DB::statement('CREATE TRIGGER historial_casos_revision_inmutable BEFORE UPDATE OR DELETE ON historial_casos_revision FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');

        Schema::create('politicas_sla_revision', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 60);
            $table->unsignedInteger('horas_atencion')->comment('Horas desde que queda pendiente hasta el vencimiento (alerta al supervisor)');
            $table->unsignedInteger('horas_escalamiento')->comment('Horas adicionales tras el vencimiento antes de escalar al gerente');
            $table->smallInteger('prioridad')->nullable()->comment('Sobrescribe la prioridad de la fuente (1 alta, 2 normal, 3 baja)');
            $table->boolean('activa')->default(true)->comment('false = el tipo no alimenta la bandeja de esta empresa');
            $table->foreignId('actualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'tipo']);
        });
        DB::statement('ALTER TABLE politicas_sla_revision ADD CONSTRAINT politicas_sla_revision_chk CHECK (horas_atencion BETWEEN 1 AND 2160 AND horas_escalamiento BETWEEN 0 AND 2160 AND (prioridad IS NULL OR prioridad BETWEEN 1 AND 3))');
    }

    public function down(): void
    {
        Schema::dropIfExists('politicas_sla_revision');
        Schema::dropIfExists('historial_casos_revision');
        Schema::dropIfExists('casos_revision');
        DB::statement('DROP FUNCTION IF EXISTS corelana_casos_revision_transicion()');
    }
};
