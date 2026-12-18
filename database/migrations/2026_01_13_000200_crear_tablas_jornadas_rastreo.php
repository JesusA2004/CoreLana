<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rutas: jornadas de campo, puntos de rastreo (particionada por mes) y alertas de geocerca.
 *
 * Privacidad: solo existen puntos dentro de una jornada (FK + validación en la API); la jornada
 * registra la versión del aviso de privacidad aceptado. Retención: corelana:rutas:particiones
 * --depurar elimina particiones vencidas (docs/rutas.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jornadas_campo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('ruta_id');
            $table->unsignedBigInteger('sucursal_id')->comment('Copiado de la ruta al iniciar (ámbito)');
            $table->unsignedBigInteger('nodo_id')->nullable()->comment('Copiado de la ruta al iniciar (ámbito)');
            $table->unsignedBigInteger('dispositivo_id')->nullable();
            $table->unsignedBigInteger('cobertura_id')->nullable()->comment('Cobertura de gestor volante bajo la que se opera la ruta');
            $table->string('estado', 10)->default('abierta');
            $table->timestampTz('inicio_en');
            $table->timestampTz('fin_en')->nullable();
            $table->decimal('precision_inicio_metros', 8, 2)->nullable();
            $table->decimal('precision_fin_metros', 8, 2)->nullable();
            $table->string('aviso_privacidad_version', 30);
            $table->timestampTz('aviso_aceptado_en');
            $table->foreignId('cerrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_cierre', 300)->nullable();
            // Resumen calculado al cerrar.
            $table->decimal('distancia_recorrida_metros', 12, 2)->nullable();
            $table->unsignedInteger('tiempo_activo_segundos')->nullable();
            $table->unsignedInteger('visitas_realizadas')->nullable();
            $table->unsignedInteger('puntos_registrados')->default(0);
            // Máquina de estado de geocerca (evita tormentas de alertas).
            $table->string('estado_geocerca', 15)->default('desconocido');
            $table->unsignedInteger('puntos_fuera_consecutivos')->default(0);
            $table->timestampTz('fuera_desde')->nullable();
            $table->timestampTz('evaluado_hasta')->nullable()->comment('capturado_en del último punto que movió la máquina de estado');
            // Última posición conocida (consulta "en vivo" sin tocar la tabla particionada).
            $table->timestampTz('ultimo_punto_en')->nullable();
            $table->decimal('ultimo_punto_precision_metros', 8, 2)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado', 'sucursal_id']);
            $table->index(['empresa_id', 'usuario_id', 'inicio_en']);
            $table->index(['empresa_id', 'ruta_id', 'inicio_en']);
            $table->foreign(['empresa_id', 'ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'nodo_id'])->references(['empresa_id', 'id'])->on('nodos_operativos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'dispositivo_id'])->references(['empresa_id', 'id'])->on('dispositivos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cobertura_id'])->references(['empresa_id', 'id'])->on('coberturas_ruta')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE jornadas_campo ADD COLUMN ubicacion_inicio geography(Point, 4326) NULL');
        DB::statement('ALTER TABLE jornadas_campo ADD COLUMN ubicacion_fin geography(Point, 4326) NULL');
        DB::statement('ALTER TABLE jornadas_campo ADD COLUMN ultimo_punto geography(Point, 4326) NULL');
        DB::statement("ALTER TABLE jornadas_campo ADD CONSTRAINT jornadas_campo_estado_chk CHECK (estado IN ('abierta','cerrada'))");
        DB::statement("ALTER TABLE jornadas_campo ADD CONSTRAINT jornadas_campo_cierre_chk CHECK ((estado = 'abierta') = (fin_en IS NULL) AND (fin_en IS NULL OR fin_en >= inicio_en))");
        DB::statement("ALTER TABLE jornadas_campo ADD CONSTRAINT jornadas_campo_geocerca_chk CHECK (estado_geocerca IN ('desconocido','dentro','fuera','sin_area'))");
        // Una sola jornada abierta por usuario (en toda la plataforma: una persona está en un solo lugar).
        DB::statement("CREATE UNIQUE INDEX jornadas_campo_una_abierta ON jornadas_campo (usuario_id) WHERE estado = 'abierta'");

        // ---- Puntos de rastreo: alto volumen, particionada por mes en capturado_en ---------------
        DB::unprepared(<<<'SQL'
            CREATE SEQUENCE puntos_rastreo_id_seq AS bigint;

            CREATE TABLE puntos_rastreo (
                id                     bigint NOT NULL DEFAULT nextval('puntos_rastreo_id_seq'),
                empresa_id             bigint NOT NULL REFERENCES empresas (id) ON DELETE RESTRICT,
                jornada_id             bigint NOT NULL,
                usuario_id             bigint NOT NULL,
                dispositivo_id         bigint NULL,
                ubicacion              geography(Point, 4326) NOT NULL,
                precision_metros       numeric(8,2) NULL,
                altitud                numeric(8,2) NULL,
                velocidad              numeric(8,2) NULL,
                rumbo                  numeric(5,2) NULL,
                origen                 varchar(10) NOT NULL DEFAULT 'gps',
                simulada               boolean NOT NULL DEFAULT false,
                capturado_en           timestamptz NOT NULL,
                recibido_en            timestamptz NOT NULL,
                bateria                smallint NULL,
                estado_app             varchar(10) NOT NULL DEFAULT 'foreground',
                fuente                 varchar(20) NULL,
                offline                boolean NOT NULL DEFAULT false,
                lote_sincronizacion    uuid NULL,
                huella                 uuid NOT NULL,  -- uuid del punto enviado por el dispositivo, o md5(lat|lng|capturado_en)
                estado_geocerca        varchar(15) NULL,
                distancia_area_metros  numeric(12,2) NULL,
                salto_imposible        boolean NOT NULL DEFAULT false,
                evaluado_en            timestamptz NULL,
                PRIMARY KEY (id, capturado_en),
                FOREIGN KEY (empresa_id, jornada_id) REFERENCES jornadas_campo (empresa_id, id) ON DELETE RESTRICT,
                CONSTRAINT puntos_rastreo_origen_chk CHECK (origen IN ('gps','red','manual')),
                CONSTRAINT puntos_rastreo_geocerca_chk CHECK (estado_geocerca IS NULL OR estado_geocerca IN ('dentro','fuera','baja_precision','sin_area')),
                CONSTRAINT puntos_rastreo_bateria_chk CHECK (bateria IS NULL OR bateria BETWEEN 0 AND 100),
                CONSTRAINT puntos_rastreo_estado_app_chk CHECK (estado_app IN ('foreground','background')),
                CONSTRAINT puntos_rastreo_fuente_chk CHECK (fuente IS NULL OR fuente ~ '^[a-z_]{1,20}$'),
                CONSTRAINT puntos_rastreo_precision_chk CHECK (precision_metros IS NULL OR precision_metros >= 0)
            ) PARTITION BY RANGE (capturado_en);

            ALTER SEQUENCE puntos_rastreo_id_seq OWNED BY puntos_rastreo.id;

            CREATE TABLE puntos_rastreo_default PARTITION OF puntos_rastreo DEFAULT;

            -- Deduplicación de reintentos/sincronización (incluye la llave de partición).
            CREATE UNIQUE INDEX puntos_rastreo_dedupe ON puntos_rastreo (jornada_id, capturado_en, huella);
            CREATE INDEX puntos_rastreo_capturado_brin ON puntos_rastreo USING BRIN (capturado_en);
            CREATE INDEX puntos_rastreo_ubicacion_gist ON puntos_rastreo USING GIST (ubicacion);
            CREATE INDEX puntos_rastreo_empresa_usuario ON puntos_rastreo (empresa_id, usuario_id, capturado_en);
            CREATE INDEX puntos_rastreo_pendientes ON puntos_rastreo (jornada_id, capturado_en) WHERE evaluado_en IS NULL;
        SQL);

        // ---- Alertas de geocerca e inconsistencias ------------------------------------------
        Schema::create('alertas_geocerca', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('jornada_id');
            $table->unsignedBigInteger('ruta_id');
            $table->unsignedBigInteger('sucursal_id');
            $table->unsignedBigInteger('nodo_id')->nullable();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete()->comment('Gestor de la jornada');
            $table->string('tipo', 25);
            $table->string('estado', 12)->default('abierta');
            $table->timestampTz('abierta_en')->comment('capturado_en del punto que la disparó');
            $table->timestampTz('cerrada_en')->nullable();
            $table->string('motivo_cierre', 30)->nullable();
            $table->decimal('precision_metros', 8, 2)->nullable();
            $table->decimal('distancia_metros', 12, 2)->nullable()->comment('Distancia fuera del área permitida al disparar');
            $table->decimal('distancia_maxima_metros', 12, 2)->nullable();
            $table->decimal('tolerancia_aplicada_metros', 10, 2)->nullable();
            $table->unsignedInteger('puntos_fuera')->default(0);
            $table->unsignedInteger('ocurrencias')->default(1);
            $table->timestampTz('ultimo_evento_en');
            $table->jsonb('destinatarios')->default(DB::raw("'{}'::jsonb"))->comment('uuids de usuario: gestor y supervisores');
            $table->jsonb('detalles')->nullable();
            $table->foreignId('atendida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('atendida_en')->nullable();
            $table->string('nota_atencion', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado', 'sucursal_id', 'abierta_en']);
            $table->index(['empresa_id', 'jornada_id']);
            $table->foreign(['empresa_id', 'jornada_id'])->references(['empresa_id', 'id'])->on('jornadas_campo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE alertas_geocerca ADD COLUMN ubicacion geography(Point, 4326) NULL');
        DB::statement('ALTER TABLE alertas_geocerca ADD COLUMN ubicacion_cierre geography(Point, 4326) NULL');
        DB::statement("ALTER TABLE alertas_geocerca ADD CONSTRAINT alertas_geocerca_tipo_chk CHECK (tipo IN ('fuera_de_ruta','velocidad_imposible','ubicacion_simulada','inactividad'))");
        DB::statement("ALTER TABLE alertas_geocerca ADD CONSTRAINT alertas_geocerca_estado_chk CHECK (estado IN ('abierta','cerrada','descartada'))");
        DB::statement("ALTER TABLE alertas_geocerca ADD CONSTRAINT alertas_geocerca_cierre_chk CHECK ((estado = 'abierta') = (cerrada_en IS NULL))");
        // Una alerta abierta por jornada y tipo: las repeticiones incrementan `ocurrencias`.
        DB::statement("CREATE UNIQUE INDEX alertas_geocerca_una_abierta ON alertas_geocerca (jornada_id, tipo) WHERE estado = 'abierta'");
        // Contadores de la jornada actualizados con cada lote de puntos: espacio para HOT updates (docs/rendimiento.md).
        DB::statement('ALTER TABLE jornadas_campo SET (fillfactor = 85)');

        // ---- Última posición conocida por gestor (una fila por usuario y empresa) --------------
        // Se actualiza con cada lote SOLO si el punto nuevo es más reciente (un respaldo offline que
        // llega tarde nunca reemplaza la posición más nueva). El mapa en vivo solo la expone mientras
        // la jornada está abierta; se depura a los rutas.retencion.dias_ultima_posicion días.
        Schema::create('ultimas_posiciones_rastreo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('jornada_id');
            $table->unsignedBigInteger('ruta_id');
            $table->unsignedBigInteger('sucursal_id');
            $table->decimal('precision_metros', 8, 2)->nullable();
            $table->decimal('rumbo', 5, 2)->nullable();
            $table->decimal('velocidad', 8, 2)->nullable()->comment('m/s');
            $table->decimal('altitud', 8, 2)->nullable()->comment('metros');
            $table->smallInteger('bateria')->nullable();
            $table->string('estado_app', 10)->default('foreground');
            $table->string('fuente', 20)->nullable();
            $table->timestampTz('capturado_en');
            $table->timestampTz('recibido_en');
            $table->timestampTz('ultima_comunicacion_en')->comment('Último lote recibido (aunque no traiga un punto más nuevo)');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'usuario_id']);
            $table->index(['empresa_id', 'sucursal_id', 'capturado_en']);
            $table->foreign(['empresa_id', 'jornada_id'])->references(['empresa_id', 'id'])->on('jornadas_campo')->cascadeOnDelete();
            $table->foreign(['empresa_id', 'ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE ultimas_posiciones_rastreo ADD COLUMN ubicacion geography(Point, 4326) NOT NULL');
        DB::statement("ALTER TABLE ultimas_posiciones_rastreo ADD CONSTRAINT ultimas_posiciones_estado_app_chk CHECK (estado_app IN ('foreground','background'))");

        // ---- Aviso de privacidad del rastreo: versiones publicadas y aceptación por usuario -------
        Schema::create('avisos_rastreo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('version', 30);
            $table->string('titulo', 150);
            $table->text('texto');
            $table->timestampTz('vigente_desde');
            $table->foreignId('publicado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'version']);
            $table->index(['empresa_id', 'vigente_desde']);
        });
        DB::statement("ALTER TABLE avisos_rastreo ADD CONSTRAINT avisos_rastreo_version_chk CHECK (version ~ '^[A-Za-z0-9._-]{1,30}$')");
        // Un aviso publicado no se edita: un cambio es una versión nueva (lo que el gestor aceptó no cambia).
        DB::statement('CREATE TRIGGER avisos_rastreo_inmutable BEFORE UPDATE OR DELETE ON avisos_rastreo FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');

        Schema::create('aceptaciones_aviso_rastreo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('aviso_id')->nullable()->comment('Null: versión de configuración o aviso del sistema');
            $table->string('version', 30);
            $table->char('huella_texto', 64)->comment('SHA-256 del texto aceptado');
            $table->timestampTz('aceptado_en');
            $table->unsignedBigInteger('dispositivo_id')->nullable();
            $table->string('origen', 10)->comment('app | jornada');
            $table->timestampTz('created_at')->nullable();

            $table->unique(['empresa_id', 'usuario_id', 'version']);
            $table->foreign(['empresa_id', 'aviso_id'])->references(['empresa_id', 'id'])->on('avisos_rastreo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'dispositivo_id'])->references(['empresa_id', 'id'])->on('dispositivos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE aceptaciones_aviso_rastreo ADD CONSTRAINT aceptaciones_aviso_origen_chk CHECK (origen IN ('app','jornada'))");
        DB::statement('CREATE TRIGGER aceptaciones_aviso_rastreo_inmutable BEFORE UPDATE OR DELETE ON aceptaciones_aviso_rastreo FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');
    }

    public function down(): void
    {
        Schema::dropIfExists('aceptaciones_aviso_rastreo');
        Schema::dropIfExists('avisos_rastreo');
        Schema::dropIfExists('ultimas_posiciones_rastreo');
        Schema::dropIfExists('alertas_geocerca');
        DB::statement('DROP TABLE IF EXISTS puntos_rastreo CASCADE');
        DB::statement('DROP SEQUENCE IF EXISTS puntos_rastreo_id_seq');
        Schema::dropIfExists('jornadas_campo');
    }
};
