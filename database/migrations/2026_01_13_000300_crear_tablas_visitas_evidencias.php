<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rutas: visitas de campo (planeadas o realizadas) y evidencias (fotos/documentos).
 *
 * La ubicación de una visita es EVIDENCIA con banderas (precisión, distancia al domicilio, simulada,
 * offline), nunca prueba infalible. Cobranza (`visitas_cobranza`, `gestiones_cobranza`) referencia
 * `visitas_campo` con FK compuesta (empresa_id, visita_campo_id); `referencia_tipo/referencia_id`
 * permite ligar la visita a otra entidad por alias estable sin FK (p. ej. credito, solicitud_credito).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('visitas_campo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->comment('Puede generarlo el cliente móvil (idempotencia offline)');
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete()->comment('Gestor que visita');
            $table->unsignedBigInteger('jornada_id')->nullable();
            $table->unsignedBigInteger('ruta_id')->nullable();
            $table->unsignedBigInteger('punto_ruta_id')->nullable();
            $table->unsignedBigInteger('sucursal_id');
            $table->foreignId('cliente_id')->nullable()->constrained('clientes')->restrictOnDelete();
            $table->foreignId('domicilio_id')->nullable()->constrained('domicilios')->restrictOnDelete();
            $table->string('tipo', 20)->default('cobranza');
            $table->string('estado', 15);
            $table->string('referencia_tipo', 40)->nullable();
            $table->unsignedBigInteger('referencia_id')->nullable();
            $table->date('programada_para')->nullable();
            $table->time('ventana_inicio')->nullable();
            $table->time('ventana_fin')->nullable();
            $table->string('resultado', 30)->nullable();
            $table->text('notas')->nullable();
            $table->decimal('precision_metros', 8, 2)->nullable();
            $table->decimal('distancia_domicilio_metros', 12, 2)->nullable();
            $table->decimal('radio_validacion_metros', 10, 2)->nullable();
            $table->string('validacion_ubicacion', 20)->nullable();
            $table->boolean('simulada')->default(false);
            $table->boolean('offline')->default(false);
            $table->uuid('lote_sincronizacion')->nullable();
            $table->timestampTz('capturado_en')->nullable()->comment('Hora del dispositivo');
            $table->timestampTz('recibido_en')->nullable()->comment('Hora del servidor');
            $table->foreignId('planeada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'usuario_id', 'capturado_en']);
            $table->index(['empresa_id', 'sucursal_id', 'estado', 'programada_para']);
            $table->index(['empresa_id', 'jornada_id']);
            $table->index(['empresa_id', 'ruta_id', 'capturado_en']);
            $table->index(['empresa_id', 'cliente_id']);
            $table->index(['empresa_id', 'referencia_tipo', 'referencia_id']);
            $table->foreign(['empresa_id', 'jornada_id'])->references(['empresa_id', 'id'])->on('jornadas_campo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'punto_ruta_id'])->references(['empresa_id', 'id'])->on('puntos_ruta')->nullOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE visitas_campo ADD COLUMN ubicacion geography(Point, 4326) NULL');
        DB::statement('CREATE INDEX visitas_campo_ubicacion_gist ON visitas_campo USING GIST (ubicacion)');
        DB::statement("ALTER TABLE visitas_campo ADD CONSTRAINT visitas_campo_estado_chk CHECK (estado IN ('planeada','realizada','no_realizada','cancelada'))");
        DB::statement("ALTER TABLE visitas_campo ADD CONSTRAINT visitas_campo_tipo_chk CHECK (tipo IN ('cobranza','verificacion','promocion','seguimiento','entrega','otro'))");
        DB::statement("ALTER TABLE visitas_campo ADD CONSTRAINT visitas_campo_validacion_chk CHECK (validacion_ubicacion IS NULL OR validacion_ubicacion IN ('dentro_radio','fuera_radio','sin_referencia','sin_ubicacion'))");
        DB::statement("ALTER TABLE visitas_campo ADD CONSTRAINT visitas_campo_realizada_chk CHECK (estado NOT IN ('realizada','no_realizada') OR (capturado_en IS NOT NULL AND resultado IS NOT NULL))");
        DB::statement('ALTER TABLE visitas_campo ADD CONSTRAINT visitas_campo_referencia_chk CHECK ((referencia_tipo IS NULL) = (referencia_id IS NULL))');

        Schema::create('evidencias', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('visita_campo_id')->nullable();
            $table->string('vinculo_tipo', 40)->nullable()->comment('Alias estable para otros dominios (p. ej. gestion_cobranza)');
            $table->unsignedBigInteger('vinculo_id')->nullable();
            $table->string('tipo', 15)->default('foto');
            $table->string('disco', 40);
            $table->string('ruta', 400);
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano_bytes');
            $table->char('hash_sha256', 64);
            $table->decimal('precision_metros', 8, 2)->nullable();
            $table->timestampTz('capturado_en')->nullable();
            $table->boolean('offline')->default(false);
            $table->foreignId('subido_por')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'vinculo_tipo', 'vinculo_id']);
            $table->foreign(['empresa_id', 'visita_campo_id'])->references(['empresa_id', 'id'])->on('visitas_campo')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE evidencias ADD COLUMN ubicacion geography(Point, 4326) NULL');
        DB::statement("ALTER TABLE evidencias ADD CONSTRAINT evidencias_tipo_chk CHECK (tipo IN ('foto','firma','documento'))");
        DB::statement('ALTER TABLE evidencias ADD CONSTRAINT evidencias_vinculo_chk CHECK ((vinculo_tipo IS NULL) = (vinculo_id IS NULL) AND (visita_campo_id IS NOT NULL OR vinculo_tipo IS NOT NULL))');
        // Reintentos de subida del mismo archivo para la misma visita: idempotentes por hash.
        DB::statement('CREATE UNIQUE INDEX evidencias_visita_hash ON evidencias (empresa_id, visita_campo_id, hash_sha256) WHERE visita_campo_id IS NOT NULL');
        DB::statement('CREATE TRIGGER evidencias_inmutable BEFORE UPDATE OR DELETE ON evidencias FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');
    }

    public function down(): void
    {
        Schema::dropIfExists('evidencias');
        Schema::dropIfExists('visitas_campo');
    }
};
