<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sincronización móvil — folios de tickets en campo y bitácora de impresión (ADR 0007).
 *
 *  - bloques_folio_dispositivo: rango [desde, hasta] reservado de secuencias_folios (Núcleo) para un dispositivo,
 *    serie y jornada. Los rangos de una misma serie/ámbito nunca se traslapan (EXCLUDE gist) y el contador de
 *    secuencias_folios solo avanza: un folio liberado/anulado jamás se vuelve a entregar.
 *  - usos_folio_dispositivo: folios usados reportados por el dispositivo (únicos por bloque y número). Inmutable.
 *  - bitacora_impresiones: cada impresión/reimpresión (folio, tipo de comprobante, número de reimpresión, hora,
 *    usuario). Idempotente por (empresa, dispositivo, uuid_cliente). Inmutable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        Schema::create('bloques_folio_dispositivo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('dispositivo_id')->constrained('dispositivos')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('jornada_id')->nullable()->constrained('jornadas_campo')->nullOnDelete();
            $table->string('serie', 40);
            $table->string('ambito', 60)->comment('Ámbito en secuencias_folios (por dispositivo)');
            $table->string('prefijo', 40);
            $table->unsignedSmallInteger('relleno');
            $table->unsignedBigInteger('desde');
            $table->unsignedBigInteger('hasta');
            $table->unsignedInteger('usados')->default(0);
            $table->unsignedInteger('anulados')->default(0);
            $table->string('estado', 15)->default('activo');
            $table->timestampTz('reservado_en');
            $table->timestampTz('cerrado_en')->nullable();
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_cierre', 300)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'dispositivo_id', 'serie', 'estado']);
        });
        DB::statement('ALTER TABLE bloques_folio_dispositivo ADD CONSTRAINT bloques_folio_rango_chk CHECK (desde >= 1 AND hasta >= desde)');
        DB::statement('ALTER TABLE bloques_folio_dispositivo ADD CONSTRAINT bloques_folio_conteo_chk CHECK (usados + anulados <= hasta - desde + 1)');
        DB::statement("ALTER TABLE bloques_folio_dispositivo ADD CONSTRAINT bloques_folio_estado_chk CHECK (estado IN ('activo','cerrado'))");
        DB::statement("ALTER TABLE bloques_folio_dispositivo ADD CONSTRAINT bloques_folio_sin_traslape
            EXCLUDE USING gist (empresa_id WITH =, serie WITH =, ambito WITH =, int8range(desde::bigint, hasta::bigint, '[]') WITH &&)");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION corelana_bloque_folio_transicion() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                mutables text[] := ARRAY['usados','anulados','estado','cerrado_en','cerrado_por','motivo_cierre','updated_at'];
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'bloques_folio_dispositivo: los bloques no se eliminan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF (to_jsonb(NEW) - mutables) IS DISTINCT FROM (to_jsonb(OLD) - mutables) THEN
                    RAISE EXCEPTION 'bloques_folio_dispositivo: el rango reservado es inmutable' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado = 'cerrado' AND NEW.estado <> 'cerrado' THEN
                    RAISE EXCEPTION 'bloques_folio_dispositivo: un bloque cerrado no se reabre' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.usados < OLD.usados THEN
                    RAISE EXCEPTION 'bloques_folio_dispositivo: los usos no disminuyen' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER bloques_folio_dispositivo_transicion BEFORE UPDATE OR DELETE ON bloques_folio_dispositivo
                FOR EACH ROW EXECUTE FUNCTION corelana_bloque_folio_transicion();
        SQL);

        Schema::create('usos_folio_dispositivo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('bloque_id')->constrained('bloques_folio_dispositivo')->restrictOnDelete();
            $table->unsignedBigInteger('numero');
            $table->string('folio', 80);
            $table->string('tipo_comprobante', 40)->nullable();
            $table->uuid('operacion_uuid_cliente')->nullable();
            $table->timestampTz('usado_en')->nullable()->comment('Hora del dispositivo');
            $table->boolean('posterior_al_cierre')->default(false)->comment('Reportado después de cerrar el bloque');
            $table->timestampTz('reportado_en');

            $table->unique(['empresa_id', 'bloque_id', 'numero']);
            $table->index(['empresa_id', 'folio']);
        });
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER usos_folio_dispositivo_inmutable BEFORE UPDATE OR DELETE ON usos_folio_dispositivo
                FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();
        SQL);

        Schema::create('bitacora_impresiones', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('dispositivo_id')->constrained('dispositivos')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->uuid('uuid_cliente');
            $table->string('folio', 80)->nullable();
            $table->string('tipo_comprobante', 40);
            $table->unsignedSmallInteger('numero_reimpresion')->default(0)->comment('0 = impresión original');
            $table->string('resultado', 20)->default('impreso');
            $table->uuid('operacion_uuid_cliente')->nullable();
            $table->string('impresora', 100)->nullable();
            $table->timestampTz('impreso_en')->comment('Hora del dispositivo');
            $table->timestampTz('recibido_en');

            $table->unique(['empresa_id', 'dispositivo_id', 'uuid_cliente']);
            $table->index(['empresa_id', 'folio']);
            $table->index(['empresa_id', 'usuario_id', 'impreso_en']);
        });
        DB::statement("ALTER TABLE bitacora_impresiones ADD CONSTRAINT bitacora_impresiones_resultado_chk
            CHECK (resultado IN ('impreso','fallido','enviado_digital'))");
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER bitacora_impresiones_inmutable BEFORE UPDATE OR DELETE ON bitacora_impresiones
                FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('bitacora_impresiones');
        Schema::dropIfExists('usos_folio_dispositivo');
        Schema::dropIfExists('bloques_folio_dispositivo');
        DB::statement('DROP FUNCTION IF EXISTS corelana_bloque_folio_transicion()');
    }
};
