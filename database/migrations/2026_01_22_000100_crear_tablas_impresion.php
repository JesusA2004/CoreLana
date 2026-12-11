<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Impresión (ADR 0007): plantillas de ticket diseñadas en el estudio,
 * versiones publicadas inmutables y recursos de marca rasterizados a 1 bit.
 * Ver docs/impresion.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recursos_ticket', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('nombre', 120);
            $table->string('tipo', 10)->comment('logo | fondo');
            $table->unsignedSmallInteger('ancho_papel')->comment('58 | 80 mm');
            $table->string('disco', 40);
            $table->string('ruta_original', 300);
            $table->string('ruta_raster', 300)->comment('PBM P4 (1 bit, bit 7 = izquierda)');
            $table->string('mime', 40);
            $table->unsignedInteger('tamano_bytes');
            $table->unsignedSmallInteger('ancho_original');
            $table->unsignedSmallInteger('alto_original');
            $table->unsignedSmallInteger('ancho_px');
            $table->unsignedSmallInteger('alto_px');
            $table->unsignedSmallInteger('intensidad')->default(100)->comment('% de oscuridad conservada (marca de agua < 100)');
            $table->char('sha256_original', 64);
            $table->char('sha256_raster', 64);
            $table->foreignId('subido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('eliminado_en')->nullable()->comment('Baja lógica: los archivos se conservan para las versiones publicadas');
            $table->foreignId('eliminado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'tipo', 'eliminado_en']);
        });
        DB::statement("ALTER TABLE recursos_ticket ADD CONSTRAINT recursos_ticket_tipo_chk CHECK (tipo IN ('logo','fondo'))");
        DB::statement('ALTER TABLE recursos_ticket ADD CONSTRAINT recursos_ticket_ancho_papel_chk CHECK (ancho_papel IN (58, 80))');
        DB::statement('ALTER TABLE recursos_ticket ADD CONSTRAINT recursos_ticket_intensidad_chk CHECK (intensidad BETWEEN 1 AND 100)');
        DB::statement('ALTER TABLE recursos_ticket ADD CONSTRAINT recursos_ticket_ancho_px_chk CHECK (ancho_px BETWEEN 1 AND 576 AND alto_px BETWEEN 1 AND 2000)');

        Schema::create('plantillas_ticket', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo_comprobante', 30);
            $table->unsignedBigInteger('sucursal_id')->nullable()->comment('NULL = toda la empresa; con valor = variante de la sucursal');
            $table->string('nombre', 120);
            $table->unsignedSmallInteger('ancho_papel');
            $table->string('estado', 15)->default('borrador');
            $table->unsignedInteger('version')->default(0)->comment('Última versión publicada (0 = nunca publicada)');
            $table->timestampTz('vigente_desde')->nullable()->comment('Vigencia de la última versión publicada');
            // JSONB justificado: documento declarativo de maquetación (lista ordenada de bloques
            // heterogéneos) validado por esquema en el backend y renderizado tal cual por el motor TS.
            $table->jsonb('diseno')->comment('Borrador de trabajo (especificación v1). Lo publicado vive en versiones_plantilla_ticket');
            $table->char('hash_diseno', 64)->comment('SHA-256 del diseño canónico del borrador');
            $table->foreignId('creada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('actualizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('publicada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('publicada_en')->nullable();
            $table->foreignId('archivada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('archivada_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'tipo_comprobante', 'estado']);
            $table->index(['empresa_id', 'sucursal_id']);
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE plantillas_ticket ADD CONSTRAINT plantillas_ticket_tipo_chk CHECK (tipo_comprobante IN ('pago','desembolso','entrega_efectivo','promesa_pago','convenio','visita','reimpresion'))");
        DB::statement("ALTER TABLE plantillas_ticket ADD CONSTRAINT plantillas_ticket_estado_chk CHECK (estado IN ('borrador','publicada','archivada'))");
        DB::statement('ALTER TABLE plantillas_ticket ADD CONSTRAINT plantillas_ticket_ancho_papel_chk CHECK (ancho_papel IN (58, 80))');
        DB::statement("ALTER TABLE plantillas_ticket ADD CONSTRAINT plantillas_ticket_publicada_chk CHECK (estado <> 'publicada' OR (version > 0 AND vigente_desde IS NOT NULL))");
        // Una sola plantilla publicada por (empresa, tipo, sucursal|empresa).
        DB::statement("CREATE UNIQUE INDEX plantillas_ticket_una_publicada ON plantillas_ticket (empresa_id, tipo_comprobante, COALESCE(sucursal_id, 0)) WHERE estado = 'publicada'");

        Schema::create('versiones_plantilla_ticket', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('plantilla_id');
            $table->unsignedInteger('version');
            $table->unsignedSmallInteger('ancho_papel');
            $table->jsonb('diseno')->comment('Especificación publicada (inmutable)');
            $table->char('hash_diseno', 64);
            $table->jsonb('recursos')->comment('uuid de los recursos referenciados');
            $table->timestampTz('vigente_desde');
            $table->unsignedInteger('restaurada_de')->nullable()->comment('Versión de origen cuando es una vuelta atrás');
            $table->foreignId('publicada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('publicada_en');

            $table->unique(['empresa_id', 'plantilla_id', 'version']);
            $table->index(['empresa_id', 'plantilla_id', 'vigente_desde']);
            $table->foreign(['empresa_id', 'plantilla_id'])->references(['empresa_id', 'id'])->on('plantillas_ticket')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE versiones_plantilla_ticket ADD CONSTRAINT versiones_plantilla_ticket_version_chk CHECK (version > 0)');
        DB::statement('CREATE TRIGGER versiones_plantilla_ticket_inmutable BEFORE UPDATE OR DELETE ON versiones_plantilla_ticket FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');
    }

    public function down(): void
    {
        Schema::dropIfExists('versiones_plantilla_ticket');
        Schema::dropIfExists('plantillas_ticket');
        Schema::dropIfExists('recursos_ticket');
    }
};
