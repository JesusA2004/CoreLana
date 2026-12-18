<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bloqueos de personas, invitaciones de registro por QR e integración con People.
 *
 * - bloqueos_personas: nunca se borran; se levantan (levantado_en/por/motivo).
 *   Alcance corporativo: se guarda hash_corporativo (HMAC con sal del corporativo)
 *   para que otras empresas del mismo corporativo lo detecten SIN compartir PII.
 * - invitaciones_registro: el token solo se guarda como SHA-256.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bloqueos_personas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->string('tipo', 20)->comment('impago, castigo, fraude, pld, decision_comite, otro');
            $table->string('motivo', 500);
            $table->string('alcance', 15)->default('empresa')->comment('empresa | corporativo');
            $table->foreignId('corporativo_id')->nullable()->constrained('corporativos')->restrictOnDelete();
            $table->char('hash_corporativo', 64)->nullable()->comment('HMAC de CURP/RFC con sal del corporativo; sin PII');
            $table->jsonb('operaciones')->nullable()->comment('null = todas; p. ej. ["originacion","desembolso"]');
            $table->timestampTz('vigente_desde');
            $table->timestampTz('vigente_hasta')->nullable();
            $table->string('origen', 15)->default('manual')->comment('manual | automatico');
            $table->string('referencia_tipo', 60)->nullable()->comment('p. ej. credito');
            $table->uuid('referencia_uuid')->nullable();
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('levantado_en')->nullable();
            $table->foreignId('levantado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_levantamiento', 500)->nullable();
            $table->timestampsTz();

            $table->index(['empresa_id', 'persona_id']);
        });
        DB::statement("ALTER TABLE bloqueos_personas ADD CONSTRAINT bloqueos_tipo_chk CHECK (tipo IN ('impago','castigo','fraude','pld','decision_comite','otro'))");
        DB::statement("ALTER TABLE bloqueos_personas ADD CONSTRAINT bloqueos_alcance_chk CHECK (alcance IN ('empresa','corporativo'))");
        DB::statement("ALTER TABLE bloqueos_personas ADD CONSTRAINT bloqueos_origen_chk CHECK (origen IN ('manual','automatico'))");
        DB::statement("ALTER TABLE bloqueos_personas ADD CONSTRAINT bloqueos_corporativo_chk CHECK (alcance = 'empresa' OR (corporativo_id IS NOT NULL AND hash_corporativo IS NOT NULL))");
        DB::statement('ALTER TABLE bloqueos_personas ADD CONSTRAINT bloqueos_vigencia_chk CHECK (vigente_hasta IS NULL OR vigente_hasta > vigente_desde)');
        DB::statement('ALTER TABLE bloqueos_personas ADD CONSTRAINT bloqueos_levantamiento_chk CHECK ((levantado_en IS NULL) = (motivo_levantamiento IS NULL))');
        DB::statement("CREATE INDEX bloqueos_corporativo_hash ON bloqueos_personas (corporativo_id, hash_corporativo) WHERE alcance = 'corporativo' AND levantado_en IS NULL");
        // Nunca se borran.
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER bloqueos_personas_sin_borrado
                BEFORE DELETE ON bloqueos_personas
                FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();
        SQL);

        Schema::create('invitaciones_registro', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->char('token_hash', 64)->unique()->comment('SHA-256 del token; el token en claro nunca se guarda');
            $table->string('codigo_corto', 12)->comment('Código legible para captura manual (se valida junto con el token)');
            $table->foreignId('emitido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('expira_en');
            $table->timestampTz('usado_en')->nullable();
            $table->foreignId('usuario_creado_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('revocado_en')->nullable();
            $table->foreignId('revocado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_revocacion', 300)->nullable();
            $table->unsignedSmallInteger('intentos_fallidos')->default(0);
            $table->jsonb('dispositivo')->nullable()->comment('Dispositivo que la usó: id, plataforma, modelo');
            $table->timestampsTz();

            $table->index(['empresa_id', 'cliente_id']);
        });
        DB::statement('CREATE UNIQUE INDEX invitaciones_registro_codigo ON invitaciones_registro (empresa_id, codigo_corto)');
        DB::statement('ALTER TABLE invitaciones_registro ADD CONSTRAINT invitaciones_uso_chk CHECK (usado_en IS NULL OR revocado_en IS NULL)');

        Schema::create('integraciones_people', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->unique()->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('people_empresa_id')->comment('Id de la empresa en People (filtro empresa_id)');
            $table->boolean('activa')->default(true);
            $table->timestampTz('ultimo_server_time')->nullable()->comment('meta.server_time de la última corrida (actualizado_desde)');
            $table->timestampTz('ultima_sincronizacion_en')->nullable();
            $table->jsonb('ultimo_resumen')->nullable();
            $table->text('ultimo_error')->nullable();
            // ETag por consulta no sensible (catálogos, movimientos): If-None-Match ⇒ 304 sin cuerpo.
            $table->jsonb('etags')->default(DB::raw("'{}'::jsonb"));
            // meta.server_time de la primera página de cada catálogo (actualizado_desde de la siguiente corrida).
            $table->jsonb('marcas_catalogos')->default(DB::raw("'{}'::jsonb"));
            $table->date('movimientos_hasta')->nullable()->comment('Último día revisado en /movimientos/altas|bajas');
            $table->timestampsTz();
        });

        // ---- Catálogos espejo de People y mapeo de sucursales (revisado a mano, nunca adivinado) ----
        Schema::create('sucursales_people', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('people_id')->comment('Id estable de la sucursal en People');
            $table->unsignedBigInteger('people_empresa_id')->nullable();
            $table->string('clave', 40)->nullable();
            $table->string('nombre', 200);
            $table->string('nombre_normalizado', 200)->nullable();
            $table->boolean('activa')->default(true);
            $table->boolean('eliminada')->default(false);
            $table->timestampTz('actualizado_en_people')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable()->comment('Sucursal de CoreLana emparejada (configurable)');
            $table->foreignId('mapeada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('mapeada_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'people_id']);
            $table->index(['empresa_id', 'sucursal_id']);
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });

        Schema::create('departamentos_people', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('people_id');
            $table->string('nombre', 200);
            $table->boolean('activo')->default(true);
            $table->boolean('eliminado')->default(false);
            $table->timestampTz('actualizado_en_people')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'people_id']);
        });

        // Datos laborales de People por colaborador (lo que no es del modelo party): empresa, sucursal,
        // departamento, clave NOI, tipo de contratación y, en bajas, forma de salida y causal.
        Schema::create('colaboradores_people', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('colaborador_id')->constrained('colaboradores')->cascadeOnDelete();
            $table->unsignedBigInteger('people_id');
            $table->string('clave_noi', 40)->nullable();
            $table->string('tipo_contratacion', 40)->nullable();
            $table->string('tipo_contratacion_etiqueta', 120)->nullable();
            $table->unsignedBigInteger('people_empresa_id')->nullable();
            $table->string('people_empresa_nombre', 200)->nullable();
            $table->unsignedBigInteger('people_sucursal_id')->nullable();
            $table->unsignedBigInteger('people_departamento_id')->nullable();
            $table->string('departamento_nombre', 200)->nullable();
            $table->string('forma_salida', 10)->nullable()->comment('RV, NR, RE, OT (People)');
            $table->string('clasificacion_salida', 30)->nullable();
            $table->string('causal', 200)->nullable();
            $table->timestampTz('actualizado_en_people')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'colaborador_id']);
            $table->unique(['empresa_id', 'people_id']);
            $table->index(['empresa_id', 'people_sucursal_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('colaboradores_people');
        Schema::dropIfExists('departamentos_people');
        Schema::dropIfExists('sucursales_people');
        Schema::dropIfExists('integraciones_people');
        Schema::dropIfExists('invitaciones_registro');
        Schema::dropIfExists('bloqueos_personas');
    }
};
