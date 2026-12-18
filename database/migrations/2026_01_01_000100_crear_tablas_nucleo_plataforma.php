<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Núcleo de plataforma: anclas multiempresa + infraestructura transaccional compartida.
 *
 * Propietario: núcleo (ver CLAUDE.md). El dominio Organización puede AMPLIAR
 * corporativos/empresas editando este archivo mientras no exista despliegue persistente.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS postgis');
        DB::statement('CREATE EXTENSION IF NOT EXISTS citext');
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        // Función genérica de inmutabilidad reutilizable por cualquier dominio:
        //   CREATE TRIGGER ... BEFORE UPDATE OR DELETE ON <tabla>
        //   FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION corelana_prohibir_modificacion() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Registro inmutable en %: las correcciones se hacen con operaciones compensatorias', TG_TABLE_NAME
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$;
        SQL);

        // Variante para tablas de movimientos inmutables que reciben corte_id (ADR 0005, docs/cortes.md §3):
        // el UPDATE solo se permite cuando la ÚNICA columna que cambia es corte_id y pasa de NULL a un
        // valor (asignación al cerrar el corte). Cualquier otro UPDATE y todo DELETE se rechazan.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION corelana_prohibir_modificacion_salvo_corte() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.corte_id IS NULL AND NEW.corte_id IS NOT NULL
                   AND (to_jsonb(NEW) - 'corte_id') = (to_jsonb(OLD) - 'corte_id') THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'Registro inmutable en %: solo se permite asignar corte_id una vez', TG_TABLE_NAME
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$;
        SQL);

        Schema::create('corporativos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('nombre', 200);
            $table->string('clave', 40)->unique();
            $table->boolean('activo')->default(true);
            $table->timestampsTz();
        });

        Schema::create('empresas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('corporativo_id')->nullable()->constrained('corporativos')->restrictOnDelete();
            $table->string('clave', 40)->unique()->comment('Identificador corto, estable y legible');
            $table->string('razon_social', 250);
            $table->string('nombre_comercial', 200);
            $table->string('rfc', 20)->nullable()->comment('Identificación fiscal (RFC u homólogo)');
            $table->char('moneda_base', 3)->default('MXN');
            $table->string('zona_horaria', 64)->default('America/Mexico_City');
            $table->string('estado', 20)->default('activa');
            $table->timestampsTz();

            $table->index('corporativo_id');
        });
        DB::statement("ALTER TABLE empresas ADD CONSTRAINT empresas_estado_chk CHECK (estado IN ('activa','suspendida','baja'))");

        // ---- Idempotencia -------------------------------------------------------------
        Schema::create('claves_idempotencia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->restrictOnDelete();
            $table->string('alcance', 100)->comment('Operación protegida, p. ej. pagos.aplicar');
            $table->string('clave', 200)->comment('Idempotency-Key enviada por el cliente');
            $table->char('hash_solicitud', 64)->comment('SHA-256 del contenido canónico de la solicitud');
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('estado', 20)->default('completada');
            $table->jsonb('respuesta')->nullable()->comment('Respuesta original para reproducirla en reintentos');
            $table->string('recurso_tipo', 100)->nullable();
            $table->unsignedBigInteger('recurso_id')->nullable();
            $table->timestampTz('expira_en');
            $table->timestampsTz();

            $table->index('expira_en');
        });
        DB::statement('CREATE UNIQUE INDEX claves_idempotencia_unica ON claves_idempotencia (empresa_id, alcance, clave) NULLS NOT DISTINCT');

        // ---- Folios (secuencias de negocio sin MAX(id)+1) -------------------------------
        Schema::create('secuencias_folios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('serie', 60)->comment('p. ej. credito, recibo, poliza, desembolso');
            $table->string('ambito', 60)->default('')->comment('Subdivisión opcional, p. ej. clave de sucursal o año');
            $table->string('prefijo', 30)->default('');
            $table->unsignedSmallInteger('relleno')->default(8);
            $table->unsignedBigInteger('ultimo_valor')->default(0);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'serie', 'ambito']);
        });

        // ---- Bitácora de auditoría: particionada por mes, inmutable ---------------------
        DB::unprepared(<<<'SQL'
            CREATE TABLE bitacoras_auditoria (
                id              bigint GENERATED ALWAYS AS IDENTITY,
                creado_en       timestamptz NOT NULL DEFAULT now(),
                empresa_id      bigint NULL,
                usuario_id      bigint NULL,
                accion          varchar(120) NOT NULL,
                recurso_tipo    varchar(120) NULL,
                recurso_id      bigint NULL,
                recurso_uuid    uuid NULL,
                valores_antes   jsonb NULL,
                valores_despues jsonb NULL,
                metadatos       jsonb NULL,
                ip              inet NULL,
                agente_usuario  varchar(400) NULL,
                id_correlacion  varchar(64) NULL,
                PRIMARY KEY (id, creado_en)
            ) PARTITION BY RANGE (creado_en);

            CREATE TABLE bitacoras_auditoria_default PARTITION OF bitacoras_auditoria DEFAULT;

            -- Índices de la consulta de auditoría (docs/auditoria.md). Todos empiezan por empresa_id y
            -- terminan en creado_en para recorrer por cursor (creado_en, id) dentro de cada partición.
            CREATE INDEX bitacoras_auditoria_empresa_fecha ON bitacoras_auditoria (empresa_id, creado_en DESC, id DESC);
            CREATE INDEX bitacoras_auditoria_empresa_entidad ON bitacoras_auditoria (empresa_id, recurso_uuid, creado_en DESC) WHERE recurso_uuid IS NOT NULL;
            CREATE INDEX bitacoras_auditoria_empresa_usuario ON bitacoras_auditoria (empresa_id, usuario_id, creado_en DESC);
            -- Sin índice por prefijo de acción: medido, el planificador prefiere recorrer (empresa_id, creado_en) con LIMIT.

            CREATE TRIGGER bitacoras_auditoria_inmutable
                BEFORE UPDATE OR DELETE ON bitacoras_auditoria
                FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();
        SQL);

        // ---- Transactional Outbox ------------------------------------------------------
        Schema::create('eventos_outbox', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 150)->comment('Nombre del evento de dominio, p. ej. pagos.pago_aplicado');
            $table->string('agregado_tipo', 100);
            $table->unsignedBigInteger('agregado_id');
            $table->jsonb('carga');
            $table->string('id_correlacion', 64)->nullable();
            $table->timestampTz('ocurrido_en')->useCurrent();
            $table->timestampTz('publicado_en')->nullable();
            $table->unsignedInteger('intentos')->default(0);
            $table->text('ultimo_error')->nullable();
            $table->timestampTz('reintentar_despues_de')->nullable();

            $table->index(['agregado_tipo', 'agregado_id']);
        });
        DB::statement('CREATE INDEX eventos_outbox_pendientes ON eventos_outbox (id) WHERE publicado_en IS NULL');
        // Retención (config/retencion.php): purga por lotes de lo publicado hace más de N días.
        DB::statement('CREATE INDEX eventos_outbox_publicados ON eventos_outbox (publicado_en) WHERE publicado_en IS NOT NULL');

        Schema::create('eventos_procesados', function (Blueprint $table) {
            $table->string('consumidor', 150);
            $table->uuid('evento_uuid');
            $table->timestampTz('procesado_en')->useCurrent();

            $table->primary(['consumidor', 'evento_uuid']);
            $table->index('procesado_en');
        });
        // Autovacuum/fillfactor (docs/rendimiento.md): tablas de UPDATE/DELETE intensivo. fillfactor < 100
        // deja espacio por página para actualizaciones HOT (sin tocar índices); scale_factor bajo = vacuum temprano.
        DB::statement('ALTER TABLE secuencias_folios SET (fillfactor = 70, autovacuum_vacuum_scale_factor = 0.0, autovacuum_vacuum_threshold = 1000)');
        DB::statement('ALTER TABLE eventos_outbox SET (fillfactor = 90, autovacuum_vacuum_scale_factor = 0.02)');
        DB::statement('ALTER TABLE claves_idempotencia SET (autovacuum_vacuum_scale_factor = 0.01, autovacuum_vacuum_threshold = 1000)');
    }

    public function down(): void
    {
        Schema::dropIfExists('eventos_procesados');
        Schema::dropIfExists('eventos_outbox');
        DB::statement('DROP TABLE IF EXISTS bitacoras_auditoria CASCADE');
        Schema::dropIfExists('secuencias_folios');
        Schema::dropIfExists('claves_idempotencia');
        Schema::dropIfExists('empresas');
        Schema::dropIfExists('corporativos');
        DB::statement('DROP FUNCTION IF EXISTS corelana_prohibir_modificacion_salvo_corte()');
        DB::statement('DROP FUNCTION IF EXISTS corelana_prohibir_modificacion()');
    }
};
