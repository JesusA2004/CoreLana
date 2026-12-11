<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sincronización móvil — operaciones capturadas en el dispositivo (ADR 0006: recibir siempre, validar después,
 * nunca descartar).
 *
 *  - operaciones_offline: se persiste ANTES de cualquier validación de negocio. Idempotente por
 *    (empresa, dispositivo, uuid_cliente). La carga y los datos de captura nunca cambian (trigger); solo
 *    cambian las columnas de estado según la máquina de estados:
 *        recibida → recibida (reintento) | aplicada | aplicada_con_observacion | en_revision
 *        en_revision → en_revision | resuelta | recibida (reprocesar)
 *        aplicada | aplicada_con_observacion | resuelta → terminal
 *    Nunca DELETE.
 *  - intentos_operacion_offline: rastro inmutable de cada intento de aplicación, revisión y resolución.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operaciones_offline', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->comment('Identificador del servidor (servidor_uuid en el protocolo)');
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('dispositivo_id')->constrained('dispositivos')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('sucursal_id')->nullable()->comment('Sucursal operativa del gestor al recibir (ámbito de revisión)');
            $table->uuid('uuid_cliente')->comment('UUIDv7 generado en el dispositivo');
            $table->string('tipo', 40);
            // JSONB justificado: la carga capturada es heterogénea por tipo (pago, desembolso, visita…); se valida
            // por tipo con las reglas del manejador y su hash (hash_carga) detecta reutilización indebida del uuid.
            $table->jsonb('carga');
            $table->char('hash_carga', 64);
            $table->unsignedBigInteger('secuencia')->nullable()->comment('Consecutivo local del dispositivo');
            $table->string('agrupador', 100)->nullable()->comment('Orden por agregado, p. ej. credito:<uuid>');
            $table->uuid('lote_uuid')->nullable();
            $table->timestampTz('capturado_en')->comment('Hora del dispositivo');
            $table->timestampTz('recibido_en');
            $table->integer('desfase_reloj_segundos')->nullable()->comment('Desfase conocido del dispositivo al recibir');
            $table->string('estado', 30)->default('recibida');
            $table->jsonb('observaciones')->default('[]');
            $table->jsonb('referencias')->default('{}')->comment('uuids del servidor creados por el manejador');
            $table->unsignedInteger('intentos')->default(0);
            $table->string('ultimo_error', 500)->nullable();
            $table->timestampTz('aplicado_en')->nullable();
            $table->foreignId('resuelto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resuelto_en')->nullable();
            $table->string('motivo_resolucion', 1000)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'dispositivo_id', 'uuid_cliente']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado', 'recibido_en']);
            $table->index(['empresa_id', 'usuario_id', 'capturado_en']);
            $table->index(['empresa_id', 'sucursal_id', 'estado']);
            $table->index(['empresa_id', 'agrupador', 'secuencia']);
        });
        DB::statement('ALTER TABLE operaciones_offline ADD CONSTRAINT operaciones_offline_dispositivo_fk
            FOREIGN KEY (empresa_id, dispositivo_id) REFERENCES dispositivos (empresa_id, id)');
        DB::statement('ALTER TABLE operaciones_offline ADD CONSTRAINT operaciones_offline_sucursal_fk
            FOREIGN KEY (empresa_id, sucursal_id) REFERENCES sucursales (empresa_id, id)');
        DB::statement("ALTER TABLE operaciones_offline ADD CONSTRAINT operaciones_offline_estado_chk
            CHECK (estado IN ('recibida','aplicada','aplicada_con_observacion','en_revision','resuelta'))");
        DB::statement("ALTER TABLE operaciones_offline ADD CONSTRAINT operaciones_offline_tipo_chk CHECK (tipo ~ '^[a-z][a-z0-9_]{0,39}$')");
        DB::statement("ALTER TABLE operaciones_offline ADD CONSTRAINT operaciones_offline_resuelta_chk
            CHECK (estado <> 'resuelta' OR (resuelto_por IS NOT NULL AND resuelto_en IS NOT NULL AND motivo_resolucion IS NOT NULL))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION corelana_operacion_offline_transicion() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                mutables text[] := ARRAY['estado','observaciones','referencias','intentos','ultimo_error','aplicado_en',
                                         'resuelto_por','resuelto_en','motivo_resolucion','updated_at'];
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'operaciones_offline: una operación recibida nunca se elimina' USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF (to_jsonb(NEW) - mutables) IS DISTINCT FROM (to_jsonb(OLD) - mutables) THEN
                    RAISE EXCEPTION 'operaciones_offline: la carga y los datos de captura son inmutables' USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF NEW.intentos < OLD.intentos THEN
                    RAISE EXCEPTION 'operaciones_offline: el número de intentos no puede disminuir' USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF NOT (
                    (OLD.estado = 'recibida' AND NEW.estado IN ('recibida','aplicada','aplicada_con_observacion','en_revision'))
                    OR (OLD.estado = 'en_revision' AND NEW.estado IN ('en_revision','resuelta','recibida'))
                ) THEN
                    RAISE EXCEPTION 'operaciones_offline: transición no permitida % → %', OLD.estado, NEW.estado
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER operaciones_offline_transicion BEFORE UPDATE OR DELETE ON operaciones_offline
                FOR EACH ROW EXECUTE FUNCTION corelana_operacion_offline_transicion();
        SQL);

        Schema::create('intentos_operacion_offline', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('operacion_offline_id')->constrained('operaciones_offline')->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->string('resultado', 30)->comment('aplicada | aplicada_con_observacion | en_revision | error | resuelta | reprocesar | conflicto');
            $table->string('estado_anterior', 30);
            $table->string('estado_nuevo', 30);
            $table->jsonb('detalle')->default('{}')->comment('Observaciones o error resumido; sin PII');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('ocurrido_en')->useCurrent();

            $table->index(['empresa_id', 'operacion_offline_id']);
        });
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER intentos_operacion_offline_inmutable BEFORE UPDATE OR DELETE ON intentos_operacion_offline
                FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('intentos_operacion_offline');
        Schema::dropIfExists('operaciones_offline');
        DB::statement('DROP FUNCTION IF EXISTS corelana_operacion_offline_transicion()');
    }
};
