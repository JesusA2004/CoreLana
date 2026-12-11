<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Riesgos — políticas de riesgo versionadas, evaluaciones (inmutables), alertas de riesgo,
 * listas de control PLD (internas, PEP, OFAC/UIF importadas) y coincidencias con revisión humana.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('politicas_riesgo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 60);
            $table->unsignedInteger('version');
            $table->string('nombre', 150);
            $table->string('descripcion', 1000)->nullable();
            $table->foreignId('producto_crediticio_id')->nullable()->constrained('productos_crediticios')->restrictOnDelete()
                ->comment('NULL = política general de la empresa');
            $table->string('estado', 12)->default('borrador')->comment('borrador | publicada | retirada');
            $table->string('resultado_dato_faltante', 10)->default('revisar')->comment('Resultado si falta una variable: revisar | rechazar');
            $table->timestampTz('publicada_en')->nullable();
            $table->foreignId('publicada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('retirada_en')->nullable();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave', 'version']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado', 'producto_crediticio_id']);
        });
        DB::statement("ALTER TABLE politicas_riesgo ADD CONSTRAINT politicas_riesgo_estado_chk CHECK (estado IN ('borrador','publicada','retirada'))");
        DB::statement("ALTER TABLE politicas_riesgo ADD CONSTRAINT politicas_riesgo_faltante_chk CHECK (resultado_dato_faltante IN ('revisar','rechazar'))");
        DB::statement("ALTER TABLE politicas_riesgo ADD CONSTRAINT politicas_riesgo_publicada_chk CHECK (estado = 'borrador' OR publicada_en IS NOT NULL)");
        // Una sola versión publicada por clave.
        DB::statement("CREATE UNIQUE INDEX politicas_riesgo_publicada_unica ON politicas_riesgo (empresa_id, clave) WHERE estado = 'publicada'");

        Schema::create('reglas_politica_riesgo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('politica_riesgo_id')->constrained('politicas_riesgo')->restrictOnDelete();
            $table->unsignedSmallInteger('orden');
            $table->string('clave', 60);
            $table->string('variable', 40);
            $table->string('operador', 3)->comment('>=, <=, >, <, =, !=');
            $table->decimal('valor', 30, 12)->comment('Umbral; booleanos como 0/1');
            $table->string('resultado_incumplimiento', 10)->comment('revisar | rechazar');
            $table->string('explicacion', 500)->comment('Texto mostrado al analista cuando no se cumple');
            $table->timestampsTz();

            $table->unique(['politica_riesgo_id', 'clave']);
            $table->index(['empresa_id', 'politica_riesgo_id', 'orden']);
        });
        DB::statement("ALTER TABLE reglas_politica_riesgo ADD CONSTRAINT reglas_riesgo_operador_chk CHECK (operador IN ('>=','<=','>','<','=','!='))");
        DB::statement("ALTER TABLE reglas_politica_riesgo ADD CONSTRAINT reglas_riesgo_resultado_chk CHECK (resultado_incumplimiento IN ('revisar','rechazar'))");
        // Reglas solo editables mientras la política está en borrador.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION riesgos_reglas_solo_borrador() RETURNS trigger AS $$
            DECLARE v_estado text;
            BEGIN
                SELECT estado INTO v_estado FROM politicas_riesgo WHERE id = COALESCE(NEW.politica_riesgo_id, OLD.politica_riesgo_id);
                IF v_estado IS DISTINCT FROM 'borrador' THEN
                    RAISE EXCEPTION 'Las reglas de una política % no se pueden modificar', v_estado USING ERRCODE = 'check_violation';
                END IF;
                RETURN COALESCE(NEW, OLD);
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER reglas_politica_riesgo_borrador BEFORE INSERT OR UPDATE OR DELETE ON reglas_politica_riesgo
                FOR EACH ROW EXECUTE FUNCTION riesgos_reglas_solo_borrador();
        SQL);

        Schema::create('evaluaciones_riesgo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->foreignId('solicitud_credito_id')->nullable()->constrained('solicitudes_credito')->restrictOnDelete();
            $table->foreignId('politica_riesgo_id')->constrained('politicas_riesgo')->restrictOnDelete();
            $table->foreignId('consulta_buro_id')->nullable()->constrained('consultas_buro')->restrictOnDelete();
            $table->string('resultado', 10)->comment('aprobar | revisar | rechazar');
            $table->jsonb('motivos')->comment('Reglas incumplidas: clave, variable, operador, umbral, observado, resultado, explicacion');
            $table->jsonb('variables')->comment('Valores observados (números/booleanos; sin PII)');
            $table->foreignId('evaluado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('evaluado_en');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'persona_id', 'evaluado_en']);
            $table->index(['empresa_id', 'solicitud_credito_id']);
        });
        DB::statement("ALTER TABLE evaluaciones_riesgo ADD CONSTRAINT evaluaciones_riesgo_resultado_chk CHECK (resultado IN ('aprobar','revisar','rechazar'))");
        DB::statement('CREATE TRIGGER evaluaciones_riesgo_inmutable BEFORE UPDATE OR DELETE ON evaluaciones_riesgo FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');
        // FK hacia atrás (patrón acordado): evaluaciones_crediticias (Originación, 2026_01_08) guarda la
        // evaluación de riesgo y la política aplicada; compuestas por empresa.
        DB::statement('ALTER TABLE evaluaciones_crediticias ADD CONSTRAINT evaluaciones_crediticias_evaluacion_riesgo_fk
            FOREIGN KEY (empresa_id, evaluacion_riesgo_id) REFERENCES evaluaciones_riesgo (empresa_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE evaluaciones_crediticias ADD CONSTRAINT evaluaciones_crediticias_politica_riesgo_fk
            FOREIGN KEY (empresa_id, politica_riesgo_id) REFERENCES politicas_riesgo (empresa_id, id) ON DELETE RESTRICT');

        Schema::create('alertas_riesgo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 30)->comment('concentracion | atraso_creciente | multiples_creditos | garantia_cruzada');
            $table->string('severidad', 6)->comment('baja | media | alta');
            $table->foreignId('persona_id')->nullable()->constrained('personas')->restrictOnDelete();
            $table->string('huella', 64)->comment('SHA-256 de tipo + sujeto: evita duplicar alertas abiertas');
            $table->string('descripcion', 500);
            $table->jsonb('datos')->nullable()->comment('Métricas que dispararon la alerta (sin PII)');
            $table->string('estado', 12)->default('abierta')->comment('abierta | atendida | descartada');
            $table->timestampTz('detectada_en');
            $table->timestampTz('atendida_en')->nullable();
            $table->foreignId('atendida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('comentario_atencion', 1000)->nullable();
            $table->timestampsTz();

            $table->index(['empresa_id', 'estado', 'tipo']);
            $table->index(['empresa_id', 'persona_id']);
        });
        DB::statement("ALTER TABLE alertas_riesgo ADD CONSTRAINT alertas_riesgo_tipo_chk CHECK (tipo IN ('concentracion','atraso_creciente','multiples_creditos','garantia_cruzada'))");
        DB::statement("ALTER TABLE alertas_riesgo ADD CONSTRAINT alertas_riesgo_severidad_chk CHECK (severidad IN ('baja','media','alta'))");
        DB::statement("ALTER TABLE alertas_riesgo ADD CONSTRAINT alertas_riesgo_estado_chk CHECK (estado IN ('abierta','atendida','descartada'))");
        DB::statement("ALTER TABLE alertas_riesgo ADD CONSTRAINT alertas_riesgo_atencion_chk CHECK ((estado = 'abierta') = (atendida_en IS NULL))");
        DB::statement("CREATE UNIQUE INDEX alertas_riesgo_abierta_unica ON alertas_riesgo (empresa_id, huella) WHERE estado = 'abierta'");

        Schema::create('listas_control', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 20)->comment('interna | lista_negra | pep | ofac | uif | otra');
            $table->string('nombre', 150);
            $table->string('fuente', 300)->nullable()->comment('Origen declarado del archivo (p. ej. SDN OFAC publicada el ...)');
            $table->string('archivo_nombre', 255)->nullable();
            $table->char('archivo_sha256', 64)->nullable();
            $table->unsignedInteger('total_registros')->default(0);
            $table->unsignedInteger('registros_rechazados')->default(0);
            $table->boolean('activa')->default(true);
            $table->foreignId('importada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('importada_en');
            $table->timestampsTz();

            $table->index(['empresa_id', 'tipo', 'activa']);
        });
        DB::statement("ALTER TABLE listas_control ADD CONSTRAINT listas_control_tipo_chk CHECK (tipo IN ('interna','lista_negra','pep','ofac','uif','otra'))");

        Schema::create('registros_lista_control', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('lista_control_id')->constrained('listas_control')->restrictOnDelete();
            $table->string('nombre', 400)->comment('Nombre tal como viene en la lista (listas públicas)');
            $table->string('nombre_normalizado', 400)->comment('Minúsculas, sin acentos, espacios simples (pg_trgm)');
            $table->date('fecha_nacimiento')->nullable();
            $table->char('curp_hash', 64)->nullable()->comment('HMAC por empresa (mismo esquema que personas_fisicas)');
            $table->char('rfc_hash', 64)->nullable();
            $table->string('referencia_externa', 120)->nullable()->comment('Id del registro en la lista de origen');
            $table->jsonb('datos')->nullable()->comment('Programa, país, alias; nunca CURP/RFC en claro');
            $table->timestampTz('created_at')->nullable();

            $table->index(['empresa_id', 'lista_control_id']);
            $table->index(['empresa_id', 'curp_hash']);
            $table->index(['empresa_id', 'rfc_hash']);
        });
        DB::statement('CREATE INDEX registros_lista_nombre_trgm ON registros_lista_control USING gin (nombre_normalizado gin_trgm_ops)');

        Schema::create('coincidencias_lista', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->foreignId('lista_control_id')->constrained('listas_control')->restrictOnDelete();
            $table->foreignId('registro_lista_control_id')->constrained('registros_lista_control')->restrictOnDelete();
            $table->decimal('similitud', 6, 4)->comment('similarity() de pg_trgm; 1 = coincidencia por documento');
            $table->jsonb('criterios')->comment('curp | rfc | nombre | fecha_nacimiento');
            $table->string('estado', 12)->default('pendiente')->comment('pendiente | descartada | confirmada');
            $table->timestampTz('detectada_en');
            $table->foreignId('revisada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('revisada_en')->nullable();
            $table->string('comentario_revision', 1000)->nullable();
            $table->unsignedBigInteger('bloqueo_persona_id')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'persona_id', 'registro_lista_control_id']);
            $table->index(['empresa_id', 'estado']);
            $table->foreign('bloqueo_persona_id')->references('id')->on('bloqueos_personas')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE coincidencias_lista ADD CONSTRAINT coincidencias_estado_chk CHECK (estado IN ('pendiente','descartada','confirmada'))");
        DB::statement("ALTER TABLE coincidencias_lista ADD CONSTRAINT coincidencias_revision_chk CHECK ((estado = 'pendiente') = (revisada_en IS NULL))");
        DB::statement("ALTER TABLE coincidencias_lista ADD CONSTRAINT coincidencias_bloqueo_chk CHECK (estado = 'confirmada' OR bloqueo_persona_id IS NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('coincidencias_lista');
        Schema::dropIfExists('registros_lista_control');
        Schema::dropIfExists('listas_control');
        Schema::dropIfExists('alertas_riesgo');
        DB::statement('ALTER TABLE IF EXISTS evaluaciones_crediticias DROP CONSTRAINT IF EXISTS evaluaciones_crediticias_evaluacion_riesgo_fk');
        DB::statement('ALTER TABLE IF EXISTS evaluaciones_crediticias DROP CONSTRAINT IF EXISTS evaluaciones_crediticias_politica_riesgo_fk');
        Schema::dropIfExists('evaluaciones_riesgo');
        DB::unprepared('DROP TRIGGER IF EXISTS reglas_politica_riesgo_borrador ON reglas_politica_riesgo');
        Schema::dropIfExists('reglas_politica_riesgo');
        DB::unprepared('DROP FUNCTION IF EXISTS riesgos_reglas_solo_borrador()');
        Schema::dropIfExists('politicas_riesgo');
    }
};
