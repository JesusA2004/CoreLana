<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Geocercas (PostGIS) y dispositivos autorizados por empresa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('geocercas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('nombre', 150);
            $table->string('tipo', 10)->comment('circulo | poligono');
            $table->decimal('radio_metros', 12, 2)->nullable()->comment('Solo círculos');
            // Vínculo polimórfico por ALIAS estable (sucursal, nodo_operativo, ruta), no por nombre de clase.
            $table->string('vinculo_tipo', 30)->nullable();
            $table->unsignedBigInteger('vinculo_id')->nullable();
            $table->boolean('activa')->default(true);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'vinculo_tipo', 'vinculo_id']);
        });
        DB::statement('ALTER TABLE geocercas ADD COLUMN centro geography(Point, 4326) NULL');
        DB::statement('ALTER TABLE geocercas ADD COLUMN geometria geography(MultiPolygon, 4326) NOT NULL');
        DB::statement('CREATE INDEX geocercas_geometria_gist ON geocercas USING GIST (geometria)');
        DB::statement("ALTER TABLE geocercas ADD CONSTRAINT geocercas_tipo_chk CHECK (tipo IN ('circulo','poligono'))");
        DB::statement("ALTER TABLE geocercas ADD CONSTRAINT geocercas_circulo_chk CHECK (tipo <> 'circulo' OR (centro IS NOT NULL AND radio_metros > 0))");
        DB::statement("ALTER TABLE geocercas ADD CONSTRAINT geocercas_vinculo_chk CHECK ((vinculo_tipo IS NULL) = (vinculo_id IS NULL) AND (vinculo_tipo IS NULL OR vinculo_tipo IN ('sucursal','nodo_operativo','ruta')))");

        Schema::create('dispositivos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->char('identificador_hash', 64)->comment('HMAC-SHA256 del identificador del dispositivo; nunca el valor en claro');
            $table->string('plataforma', 15);
            $table->string('nombre', 150)->nullable();
            $table->string('modelo', 150)->nullable();
            $table->string('version_app', 40)->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('estado', 15)->default('autorizado');
            $table->timestampTz('ultima_conexion_en')->nullable();
            $table->timestampTz('revocado_en')->nullable();
            $table->foreignId('revocado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_revocacion', 300)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'identificador_hash']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'usuario_id']);
        });
        DB::statement("ALTER TABLE dispositivos ADD CONSTRAINT dispositivos_plataforma_chk CHECK (plataforma IN ('android','ios','web','otro'))");
        DB::statement("ALTER TABLE dispositivos ADD CONSTRAINT dispositivos_estado_chk CHECK (estado IN ('pendiente','autorizado','revocado','bloqueado'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('dispositivos');
        Schema::dropIfExists('geocercas');
    }
};
