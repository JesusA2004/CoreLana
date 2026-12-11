<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Créditos (5/5): asignación de cartera a gestores con vigencia y traspasos de cartera.
 * (Tabla asignaciones_cartera listada en CLAUDE.md para Cobranza: la crea Créditos porque es a
 * nivel crédito; Cobranza la reutiliza.)
 *
 *  - asignaciones_cartera: historial completo (nunca se borra; se cierra con vigente_hasta).
 *    Un solo TITULAR vigente por crédito (índice único parcial). Los KPI históricos se quedan con
 *    quien los generó porque cada movimiento guarda operado_por / ruta / cobertura.
 *  - traspasos_cartera: borrador → validado → autorizado → ejecutando → ejecutado | fallido |
 *    cancelado. Quien autoriza ≠ quien crea (CHECK). filtro (jsonb): copia auditable de los
 *    criterios usados (nombre, número de contrato, estado, días de atraso, sucursal); NO se consulta
 *    por su contenido: la selección real queda materializada en detalle_traspaso_cartera.
 *  - detalle_traspaso_cartera: un crédito a lo más una vez por traspaso y en a lo más un traspaso
 *    pendiente a la vez (índice único parcial): un crédito pasa de exactamente un titular a un destino.
 * ruta_id sin FK (rutas: 2026_01_13, posterior).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('traspasos_cartera', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 30);
            $table->foreignId('origen_usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('origen_ruta_id')->nullable();
            $table->foreignId('destino_usuario_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('destino_ruta_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable()->comment('Ámbito de autorización');
            $table->string('criterio', 15)->comment('seleccion | todos | filtro');
            $table->jsonb('filtro')->nullable();
            $table->jsonb('seleccion')->nullable()->comment('uuid de créditos elegidos (criterio seleccion)');
            $table->string('tipo_motivo', 20)->default('operativo')->comment('operativo, baja_colaborador, rotacion, ausencia, otro');
            $table->string('motivo', 500);
            $table->string('estado', 15)->default('borrador');
            $table->unsignedInteger('total_creditos')->default(0);
            $table->unsignedInteger('procesados')->default(0);
            $table->unsignedInteger('omitidos')->default(0);
            $table->foreignId('creado_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('validado_en')->nullable();
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('autorizado_en')->nullable();
            $table->timestampTz('iniciado_en')->nullable();
            $table->timestampTz('ejecutado_en')->nullable();
            $table->string('error', 1000)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado']);
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE traspasos_cartera ADD CONSTRAINT traspasos_cartera_chk CHECK (
            criterio IN ('seleccion','todos','filtro')
            AND estado IN ('borrador','validado','autorizado','ejecutando','ejecutado','fallido','cancelado')
            AND tipo_motivo IN ('operativo','baja_colaborador','rotacion','ausencia','otro')
            AND (autorizado_por IS NULL OR autorizado_por <> creado_por)
            AND (estado NOT IN ('autorizado','ejecutando','ejecutado') OR autorizado_por IS NOT NULL)
            AND (criterio <> 'seleccion' OR seleccion IS NOT NULL)
            AND (criterio <> 'filtro' OR filtro IS NOT NULL)
            AND (criterio <> 'todos' OR origen_usuario_id IS NOT NULL OR origen_ruta_id IS NOT NULL)
            AND procesados + omitidos <= total_creditos
            AND (origen_usuario_id IS NULL OR origen_usuario_id <> destino_usuario_id OR origen_ruta_id IS DISTINCT FROM destino_ruta_id))");

        Schema::create('asignaciones_cartera', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('ruta_id')->nullable()->comment('FK lógica a rutas (posterior)');
            $table->string('rol', 20)->comment('titular | volante_temporal | promotor | coordinador');
            $table->timestampTz('vigente_desde');
            $table->timestampTz('vigente_hasta')->nullable();
            $table->string('motivo', 500);
            $table->unsignedBigInteger('traspaso_id')->nullable();
            $table->unsignedBigInteger('cobertura_id')->nullable()->comment('Cobertura de ruta (volante), sin FK');
            $table->foreignId('asignado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('pendiente_traspaso_desde')->nullable()->comment('Marcada por baja del colaborador: la UI exige traspasarla');
            $table->string('motivo_pendiente', 200)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'credito_id', 'rol']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'traspaso_id'])->references(['empresa_id', 'id'])->on('traspasos_cartera')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE asignaciones_cartera ADD CONSTRAINT asignaciones_cartera_chk CHECK (rol IN ('titular','volante_temporal','promotor','coordinador')
            AND (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)
            AND (pendiente_traspaso_desde IS NULL OR vigente_hasta IS NULL OR vigente_hasta >= pendiente_traspaso_desde))");
        DB::statement("CREATE UNIQUE INDEX asignaciones_cartera_titular_uq ON asignaciones_cartera (credito_id) WHERE rol = 'titular' AND vigente_hasta IS NULL");
        DB::statement('CREATE INDEX asignaciones_cartera_usuario_vigente_idx ON asignaciones_cartera (empresa_id, usuario_id, rol) WHERE vigente_hasta IS NULL');
        DB::statement('CREATE INDEX asignaciones_cartera_ruta_vigente_idx ON asignaciones_cartera (empresa_id, ruta_id) WHERE vigente_hasta IS NULL');
        DB::statement('CREATE INDEX asignaciones_cartera_pendientes_idx ON asignaciones_cartera (empresa_id, usuario_id) WHERE pendiente_traspaso_desde IS NOT NULL AND vigente_hasta IS NULL');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION creditos_proteger_asignacion() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las asignaciones de cartera no se eliminan: se cierran (historial)' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.vigente_hasta IS NOT NULL THEN
                    RAISE EXCEPTION 'La asignación % ya está cerrada', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF (to_jsonb(NEW) - 'vigente_hasta' - 'pendiente_traspaso_desde' - 'motivo_pendiente' - 'updated_at')
                   IS DISTINCT FROM (to_jsonb(OLD) - 'vigente_hasta' - 'pendiente_traspaso_desde' - 'motivo_pendiente' - 'updated_at') THEN
                    RAISE EXCEPTION 'La asignación % solo admite cerrarse o marcarse pendiente de traspaso', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER asignaciones_cartera_proteger BEFORE UPDATE OR DELETE ON asignaciones_cartera FOR EACH ROW EXECUTE FUNCTION creditos_proteger_asignacion();
        SQL);

        Schema::create('detalle_traspaso_cartera', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('traspaso_id');
            $table->unsignedBigInteger('credito_id');
            $table->unsignedBigInteger('asignacion_origen_id')->nullable();
            $table->unsignedBigInteger('asignacion_destino_id')->nullable();
            $table->foreignId('titular_origen_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('estado', 12)->default('pendiente')->comment('pendiente | procesado | omitido');
            $table->string('motivo_omision', 200)->nullable();
            $table->timestampTz('procesado_en')->nullable();

            $table->unique(['traspaso_id', 'credito_id']);
            $table->index(['empresa_id', 'traspaso_id', 'estado']);
            $table->foreign(['empresa_id', 'traspaso_id'])->references(['empresa_id', 'id'])->on('traspasos_cartera')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'asignacion_origen_id'])->references(['empresa_id', 'id'])->on('asignaciones_cartera')->restrictOnDelete();
            $table->foreign(['empresa_id', 'asignacion_destino_id'])->references(['empresa_id', 'id'])->on('asignaciones_cartera')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE detalle_traspaso_cartera ADD CONSTRAINT detalle_traspaso_cartera_chk CHECK (estado IN ('pendiente','procesado','omitido')
            AND ((estado = 'procesado') = (asignacion_destino_id IS NOT NULL)))");
        DB::statement("CREATE UNIQUE INDEX detalle_traspaso_un_pendiente_uq ON detalle_traspaso_cartera (credito_id) WHERE estado = 'pendiente'");
    }

    public function down(): void
    {
        Schema::dropIfExists('detalle_traspaso_cartera');
        Schema::dropIfExists('asignaciones_cartera');
        Schema::dropIfExists('traspasos_cartera');
        DB::statement('DROP FUNCTION IF EXISTS creditos_proteger_asignacion()');
    }
};
