<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Autorización de negocio: ámbitos organizacionales, límites por monto,
 * autorización dual (maker-checker) y delegaciones temporales.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Dónde puede operar un usuario. Un nivel superior cubre los inferiores.
        // caja_id no tiene FK porque `cajas` (dominio Caja, 2026_01_11) se crea después;
        // el dominio Caja puede agregar la FK en su migración.
        Schema::create('asignaciones_organizacionales', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('role_id')->nullable()->constrained('roles')->restrictOnDelete()
                ->comment('NULL = aplica cualquier rol/permiso del usuario en la empresa');
            $table->string('nivel', 10);
            $table->unsignedBigInteger('region_id')->nullable();
            $table->unsignedBigInteger('zona_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('nodo_operativo_id')->nullable();
            $table->unsignedBigInteger('caja_id')->nullable();
            $table->timestampTz('vigente_desde')->useCurrent();
            $table->timestampTz('vigente_hasta')->nullable();
            $table->boolean('activa')->default(true);
            $table->foreignId('asignado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('revocada_en')->nullable();
            $table->foreignId('revocada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'usuario_id', 'activa']);
            $table->foreign(['empresa_id', 'region_id'])->references(['empresa_id', 'id'])->on('regiones')->restrictOnDelete();
            $table->foreign(['empresa_id', 'zona_id'])->references(['empresa_id', 'id'])->on('zonas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'nodo_operativo_id'])->references(['empresa_id', 'id'])->on('nodos_operativos')->restrictOnDelete();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE asignaciones_organizacionales ADD CONSTRAINT asignaciones_nivel_chk CHECK (
                (nivel = 'empresa'  AND region_id IS NULL AND zona_id IS NULL AND sucursal_id IS NULL AND nodo_operativo_id IS NULL AND caja_id IS NULL) OR
                (nivel = 'region'   AND region_id IS NOT NULL AND zona_id IS NULL AND sucursal_id IS NULL AND nodo_operativo_id IS NULL AND caja_id IS NULL) OR
                (nivel = 'zona'     AND zona_id IS NOT NULL AND sucursal_id IS NULL AND nodo_operativo_id IS NULL AND caja_id IS NULL) OR
                (nivel = 'sucursal' AND sucursal_id IS NOT NULL AND nodo_operativo_id IS NULL AND caja_id IS NULL) OR
                (nivel = 'nodo'     AND nodo_operativo_id IS NOT NULL AND caja_id IS NULL) OR
                (nivel = 'caja'     AND caja_id IS NOT NULL)
            )
        SQL);
        DB::statement('ALTER TABLE asignaciones_organizacionales ADD CONSTRAINT asignaciones_vigencia_chk CHECK (vigente_hasta IS NULL OR vigente_hasta > vigente_desde)');

        Schema::create('limites_autorizacion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->foreignId('role_id')->nullable()->constrained('roles')->cascadeOnDelete();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->decimal('monto_maximo', 24, 2);
            $table->char('moneda', 3);
            $table->boolean('activo')->default(true);
            $table->timestampsTz();

            $table->index(['empresa_id', 'permission_id']);
        });
        DB::statement('ALTER TABLE limites_autorizacion ADD CONSTRAINT limites_autorizacion_sujeto_chk CHECK ((role_id IS NULL) <> (usuario_id IS NULL))');
        DB::statement('ALTER TABLE limites_autorizacion ADD CONSTRAINT limites_autorizacion_monto_chk CHECK (monto_maximo >= 0)');
        DB::statement('CREATE UNIQUE INDEX limites_autorizacion_rol_unico ON limites_autorizacion (empresa_id, permission_id, role_id, moneda) WHERE role_id IS NOT NULL AND activo');
        DB::statement('CREATE UNIQUE INDEX limites_autorizacion_usuario_unico ON limites_autorizacion (empresa_id, permission_id, usuario_id, moneda) WHERE usuario_id IS NOT NULL AND activo');

        Schema::create('solicitudes_autorizacion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('permiso', 150)->comment('Permiso de la operación que se autoriza');
            $table->string('descripcion', 300)->nullable();
            $table->string('recurso_tipo', 120)->nullable();
            $table->unsignedBigInteger('recurso_id')->nullable();
            $table->char('hash_carga', 64)->comment('SHA-256 de la carga canónica: la ejecución debe presentar la misma');
            // JSONB: instantánea de los parámetros de la operación a ejecutar tras la aprobación
            // (estructura propia de cada operación). Se valida contra hash_carga.
            $table->jsonb('carga');
            $table->decimal('monto', 24, 2)->nullable();
            $table->char('moneda', 3)->nullable();
            $table->unsignedBigInteger('region_id')->nullable();
            $table->unsignedBigInteger('zona_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('nodo_operativo_id')->nullable();
            $table->unsignedBigInteger('caja_id')->nullable();
            $table->foreignId('solicitante_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('aprobaciones_requeridas')->default(1);
            $table->unsignedSmallInteger('aprobaciones_obtenidas')->default(0);
            $table->string('estado', 15)->default('pendiente');
            $table->timestampTz('expira_en');
            $table->timestampTz('resuelta_en')->nullable();
            $table->timestampTz('ejecutada_en')->nullable();
            $table->string('motivo_resolucion', 300)->nullable();
            $table->timestampsTz();

            $table->index(['empresa_id', 'estado', 'expira_en']);
            $table->index(['empresa_id', 'solicitante_id']);
        });
        DB::statement("ALTER TABLE solicitudes_autorizacion ADD CONSTRAINT solicitudes_autorizacion_estado_chk CHECK (estado IN ('pendiente','aprobada','rechazada','expirada','cancelada','ejecutada'))");
        DB::statement('ALTER TABLE solicitudes_autorizacion ADD CONSTRAINT solicitudes_autorizacion_aprobaciones_chk CHECK (aprobaciones_requeridas >= 1 AND aprobaciones_obtenidas >= 0)');

        Schema::create('aprobaciones_autorizacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('solicitud_autorizacion_id')->constrained('solicitudes_autorizacion')->restrictOnDelete();
            $table->foreignId('aprobador_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 10);
            $table->string('comentario', 500)->nullable();
            $table->foreignId('delegacion_id')->nullable()->comment('Si el aprobador actuó por delegación');
            $table->timestampTz('creado_en')->useCurrent();

            $table->unique(['solicitud_autorizacion_id', 'aprobador_id']);
        });
        DB::statement("ALTER TABLE aprobaciones_autorizacion ADD CONSTRAINT aprobaciones_autorizacion_decision_chk CHECK (decision IN ('aprobada','rechazada'))");
        DB::statement('CREATE TRIGGER aprobaciones_autorizacion_inmutable BEFORE UPDATE OR DELETE ON aprobaciones_autorizacion FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');

        Schema::create('delegaciones', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('delegante_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('delegado_id')->constrained('users')->restrictOnDelete();
            $table->string('motivo', 300);
            $table->timestampTz('vigente_desde');
            $table->timestampTz('vigente_hasta');
            $table->timestampTz('revocada_en')->nullable();
            $table->foreignId('revocada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('creada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'delegado_id', 'vigente_hasta']);
        });
        DB::statement('ALTER TABLE delegaciones ADD CONSTRAINT delegaciones_distintos_chk CHECK (delegante_id <> delegado_id)');
        DB::statement('ALTER TABLE delegaciones ADD CONSTRAINT delegaciones_vigencia_chk CHECK (vigente_hasta > vigente_desde)');

        Schema::create('delegaciones_permisos', function (Blueprint $table) {
            $table->foreignId('delegacion_id')->constrained('delegaciones')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();

            $table->primary(['delegacion_id', 'permission_id']);
        });

        Schema::table('aprobaciones_autorizacion', function (Blueprint $table) {
            $table->foreign('delegacion_id')->references('id')->on('delegaciones')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aprobaciones_autorizacion');
        Schema::dropIfExists('delegaciones_permisos');
        Schema::dropIfExists('delegaciones');
        Schema::dropIfExists('solicitudes_autorizacion');
        Schema::dropIfExists('limites_autorizacion');
        Schema::dropIfExists('asignaciones_organizacionales');
    }
};
