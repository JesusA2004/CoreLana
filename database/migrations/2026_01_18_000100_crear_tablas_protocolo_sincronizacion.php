<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sincronización móvil — protocolo servidor → dispositivo (ADR 0006, docs/sincronizacion.md).
 *
 *  - dispositivos_sincronizacion: estado de sincronización por dispositivo (versiones acusadas por sección,
 *    último contacto, versión de la app, desfase de reloj, número corto para prefijos de folio).
 *  - paquetes_sincronizacion: manifiesto de cada descarga (secciones, versiones, huellas entregadas). Inmutable
 *    salvo el acuse (acusado_en de NULL a valor), reforzado por trigger.
 *  - estado_elementos_dispositivo: línea base ACUSADA por elemento (sección + clave + hash). El servidor calcula
 *    los cambios contra esta línea base: lo no acusado se reenvía en la siguiente descarga.
 *  - cambios_pendientes_entrega: avisos servidor → dispositivo que exigen acuse (cliente retirado, cuenta de
 *    depósito cambiada, plantilla nueva, resincronizar, borrar datos locales). Se reenvían hasta el acuse.
 *  - intentos_rechazados_sincronizacion: rechazos de seguridad (401/403) en la API de sincronización. Sin carga
 *    ni PII; empresa_id nullable porque un token inválido puede no revelar empresa. Inmutable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispositivos_sincronizacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('dispositivo_id')->constrained('dispositivos')->restrictOnDelete();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete()->comment('Último usuario que sincronizó');
            $table->unsignedInteger('numero_corto')->comment('Consecutivo por empresa (prefijo de folios de campo)');
            $table->string('plataforma', 15)->nullable();
            $table->string('version_app', 40)->nullable();
            $table->string('version_protocolo', 10)->nullable();
            $table->integer('desfase_reloj_segundos')->nullable()->comment('hora servidor − hora dispositivo en el último inicio');
            $table->timestampTz('reloj_dispositivo_en')->nullable();
            $table->timestampTz('ultimo_contacto_en')->nullable();
            $table->timestampTz('ultimo_inicio_en')->nullable();
            $table->timestampTz('ultimo_paquete_en')->nullable();
            $table->timestampTz('ultimo_acuse_en')->nullable();
            $table->timestampTz('ultima_subida_en')->nullable();
            // JSONB justificado: mapa pequeño {seccion: {version, cursor, acusado_en}} cuyas claves son las secciones
            // registradas dinámicamente por los dominios; se lee y escribe completo bajo lock de la fila.
            $table->jsonb('versiones_acusadas')->default('{}');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'dispositivo_id']);
            $table->unique(['empresa_id', 'numero_corto']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'usuario_id']);
        });
        DB::statement('ALTER TABLE dispositivos_sincronizacion ADD CONSTRAINT dispositivos_sincronizacion_dispositivo_fk
            FOREIGN KEY (empresa_id, dispositivo_id) REFERENCES dispositivos (empresa_id, id)');

        Schema::create('paquetes_sincronizacion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('dispositivo_id')->constrained('dispositivos')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            // JSONB justificado: manifiesto heterogéneo por sección (versiones, cursores, huellas por clave).
            $table->jsonb('secciones');
            $table->jsonb('cambios_pendientes')->default('[]')->comment('uuids de cambios_pendientes_entrega incluidos');
            $table->unsignedInteger('total_elementos')->default(0);
            $table->unsignedBigInteger('tamano_bytes')->default(0);
            $table->char('hash_contenido', 64);
            $table->timestampTz('generado_en');
            $table->timestampTz('acusado_en')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'dispositivo_id', 'generado_en']);
        });
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION corelana_paquete_sincronizacion_inmutable() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Registro inmutable en paquetes_sincronizacion' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.acusado_en IS NOT NULL
                   OR NEW.acusado_en IS NULL
                   OR (to_jsonb(NEW) - 'acusado_en') IS DISTINCT FROM (to_jsonb(OLD) - 'acusado_en') THEN
                    RAISE EXCEPTION 'paquetes_sincronizacion: solo se permite registrar el acuse una vez' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER paquetes_sincronizacion_inmutable BEFORE UPDATE OR DELETE ON paquetes_sincronizacion
                FOR EACH ROW EXECUTE FUNCTION corelana_paquete_sincronizacion_inmutable();
        SQL);

        Schema::create('estado_elementos_dispositivo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('dispositivo_id')->constrained('dispositivos')->restrictOnDelete();
            $table->string('seccion', 60);
            $table->string('clave', 150);
            $table->char('hash', 64);
            $table->foreignId('paquete_id')->nullable()->constrained('paquetes_sincronizacion')->nullOnDelete()->comment('Paquete cuyo acuse fijó este estado');
            $table->timestampTz('acusado_en');

            $table->unique(['empresa_id', 'dispositivo_id', 'seccion', 'clave']);
        });

        Schema::create('cambios_pendientes_entrega', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('dispositivo_id')->constrained('dispositivos')->restrictOnDelete();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('tipo', 60);
            $table->string('seccion', 60)->nullable();
            $table->string('clave', 150)->nullable();
            // JSONB justificado: datos del aviso según su tipo (mensaje, uuids afectados); sin PII completa.
            $table->jsonb('datos')->default('{}');
            $table->smallInteger('prioridad')->default(5);
            $table->string('origen', 60)->comment('Dominio que lo registró');
            $table->timestampTz('registrado_en');
            $table->unsignedInteger('envios')->default(0);
            $table->timestampTz('ultimo_envio_en')->nullable();
            $table->timestampTz('acusado_en')->nullable();
            $table->foreignId('paquete_acuse_id')->nullable()->constrained('paquetes_sincronizacion')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'dispositivo_id', 'acusado_en']);
        });
        DB::statement("ALTER TABLE cambios_pendientes_entrega ADD CONSTRAINT cambios_pendientes_tipo_chk CHECK (tipo ~ '^[a-z][a-z0-9_]*$')");

        Schema::create('intentos_rechazados_sincronizacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('dispositivo_id')->nullable()->constrained('dispositivos')->nullOnDelete();
            $table->unsignedBigInteger('token_id')->nullable()->comment('Sin FK: el token puede haberse borrado al revocar');
            $table->char('huella_token', 64)->nullable()->comment('SHA-256 del token presentado; nunca el valor');
            $table->smallInteger('estado_http');
            $table->string('codigo', 80)->nullable();
            $table->string('metodo', 10);
            $table->string('ruta', 200);
            $table->unsignedInteger('operaciones_en_lote')->nullable()->comment('Cuántas operaciones traía (sin su contenido)');
            $table->ipAddress('ip')->nullable();
            $table->string('agente_usuario', 300)->nullable();
            $table->string('id_correlacion', 64)->nullable();
            $table->timestampTz('ocurrido_en')->useCurrent();

            $table->index(['empresa_id', 'ocurrido_en']);
            $table->index(['dispositivo_id', 'ocurrido_en']);
        });
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER intentos_rechazados_sincronizacion_inmutable BEFORE UPDATE OR DELETE ON intentos_rechazados_sincronizacion
                FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('intentos_rechazados_sincronizacion');
        Schema::dropIfExists('cambios_pendientes_entrega');
        Schema::dropIfExists('estado_elementos_dispositivo');
        Schema::dropIfExists('paquetes_sincronizacion');
        DB::statement('DROP FUNCTION IF EXISTS corelana_paquete_sincronizacion_inmutable()');
        Schema::dropIfExists('dispositivos_sincronizacion');
    }
};
