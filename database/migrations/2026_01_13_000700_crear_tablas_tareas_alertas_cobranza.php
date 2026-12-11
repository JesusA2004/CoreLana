<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cobranza (3/3): tareas temporales del volante y alertas de cobranza.
 *
 *  - asignaciones_tarea_cobranza: el gerente asigna cuentas CONCRETAS a un gestor volante con vigencia
 *    [desde, hasta) (opcionalmente ligadas a una cobertura de Rutas). Cada tarea se refleja en
 *    asignaciones_cartera (Créditos) con rol volante_temporal; esta tabla aporta la vigencia exacta, quién
 *    autorizó y la revocación. vigente → revocada | vencida (trigger).
 *  - alertas_cobranza: bitácora inmutable de alertas (promesa incumplida, convenio roto, tramo de mora,
 *    gestores sin gestiones). clave_unica por empresa = una sola alerta por hecho aunque el comando corra
 *    dos veces o en varios servidores.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asignaciones_tarea_cobranza', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->foreignId('volante_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('cobertura_id')->nullable();
            $table->unsignedBigInteger('asignacion_cartera_id')->nullable()->comment('Reflejo en asignaciones_cartera (volante_temporal)');
            $table->timestampTz('desde');
            $table->timestampTz('hasta');
            $table->string('estado', 10)->default('vigente');
            $table->string('motivo', 500);
            $table->foreignId('asignada_por')->constrained('users')->restrictOnDelete()->comment('Gerente que asigna (autoriza)');
            $table->foreignId('revocada_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revocada_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'volante_id', 'estado']);
            $table->index(['empresa_id', 'credito_id']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cobertura_id'])->references(['empresa_id', 'id'])->on('coberturas_ruta')->restrictOnDelete();
            $table->foreign(['empresa_id', 'asignacion_cartera_id'])->references(['empresa_id', 'id'])->on('asignaciones_cartera')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE asignaciones_tarea_cobranza ADD CONSTRAINT asignaciones_tarea_cobranza_chk CHECK (hasta > desde
            AND estado IN ('vigente','revocada','vencida') AND volante_id <> asignada_por
            AND ((estado = 'revocada') = (revocada_en IS NOT NULL)))");
        DB::statement("CREATE UNIQUE INDEX asignaciones_tarea_cobranza_una_vigente_uq ON asignaciones_tarea_cobranza (credito_id, volante_id) WHERE estado = 'vigente'");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION cobranza_proteger_tarea() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las tareas de cobranza no se eliminan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado <> 'vigente' THEN
                    RAISE EXCEPTION 'La tarea % ya terminó', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF (to_jsonb(NEW) - 'estado' - 'revocada_por' - 'revocada_en' - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'estado' - 'revocada_por' - 'revocada_en' - 'updated_at') THEN
                    RAISE EXCEPTION 'La tarea % solo admite revocarse o vencer', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER asignaciones_tarea_cobranza_proteger BEFORE UPDATE OR DELETE ON asignaciones_tarea_cobranza FOR EACH ROW EXECUTE FUNCTION cobranza_proteger_tarea();
        SQL);

        Schema::create('alertas_cobranza', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 30);
            $table->string('clave_unica', 200);
            $table->unsignedBigInteger('credito_id')->nullable();
            $table->foreignId('gestor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedSmallInteger('umbral_dias')->nullable();
            $table->string('descripcion', 500);
            $table->jsonb('datos')->default(DB::raw("'{}'::jsonb"))->comment('Sin PII: uuids, montos como cadena');
            $table->jsonb('destinatarios')->default(DB::raw("'[]'::jsonb"))->comment('uuids de usuarios notificados');
            $table->date('fecha_negocio');
            $table->timestampTz('generada_en')->useCurrent();

            $table->unique(['empresa_id', 'clave_unica']);
            $table->index(['empresa_id', 'tipo', 'fecha_negocio']);
            $table->index(['empresa_id', 'gestor_id', 'fecha_negocio']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE alertas_cobranza ADD CONSTRAINT alertas_cobranza_chk CHECK (tipo IN ('promesa_incumplida','convenio_roto','tramo_mora','sin_gestiones'))");
        DB::unprepared('CREATE TRIGGER alertas_cobranza_inmutable BEFORE UPDATE OR DELETE ON alertas_cobranza FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();');
    }

    public function down(): void
    {
        Schema::dropIfExists('alertas_cobranza');
        Schema::dropIfExists('asignaciones_tarea_cobranza');
        DB::statement('DROP FUNCTION IF EXISTS cobranza_proteger_tarea()');
    }
};
