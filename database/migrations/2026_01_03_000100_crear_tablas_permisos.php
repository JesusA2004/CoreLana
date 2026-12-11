<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tablas de spatie/laravel-permission con equipos = empresas (empresa_id).
 *
 * - permissions: catálogo GLOBAL sincronizado desde app/Dominios/* /Permisos.php
 *   (comando corelana:permisos:sincronizar) con metadatos de negocio.
 * - roles: por empresa (empresa_id NOT NULL): cada empresa configura sus roles.
 *   El superadministrador de plataforma NO es un rol (bandera en users).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('guard_name', 30);
            $table->string('dominio', 60)->nullable();
            $table->string('descripcion', 300)->nullable();
            $table->boolean('sensible')->default(false);
            $table->boolean('por_monto')->default(false)->comment('Sujeto a limites_autorizacion');
            $table->boolean('dual')->default(false)->comment('Requiere autorización dual por defecto');
            $table->timestampsTz();

            $table->unique(['name', 'guard_name']);
        });
        DB::statement("ALTER TABLE permissions ADD CONSTRAINT permissions_nombre_chk CHECK (name ~ '^[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*\\.[a-z][a-z0-9_]*$')");

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('guard_name', 30);
            $table->string('descripcion', 300)->nullable();
            $table->boolean('es_base')->default(false)->comment('Creado por CrearRolesBaseEmpresa');
            $table->timestampsTz();

            $table->index('empresa_id', 'roles_team_foreign_key_index');
            $table->unique(['empresa_id', 'name', 'guard_name']);
        });

        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();

            $table->index(['model_id', 'model_type'], 'model_has_permissions_model_id_model_type_index');
            $table->index('empresa_id', 'model_has_permissions_team_foreign_key_index');
            $table->primary(['empresa_id', 'permission_id', 'model_id', 'model_type'], 'model_has_permissions_permission_model_type_primary');
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();

            $table->index(['model_id', 'model_type'], 'model_has_roles_model_id_model_type_index');
            $table->index('empresa_id', 'model_has_roles_team_foreign_key_index');
            $table->primary(['empresa_id', 'role_id', 'model_id', 'model_type'], 'model_has_roles_role_model_type_primary');
        });

        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();

            $table->primary(['permission_id', 'role_id'], 'role_has_permissions_permission_id_role_id_primary');
            $table->index('role_id');
        });

        // Un rol solo puede asignarse dentro de su propia empresa.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION seguridad_validar_rol_empresa() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM roles WHERE id = NEW.role_id AND empresa_id = NEW.empresa_id) THEN
                    RAISE EXCEPTION 'El rol % no pertenece a la empresa %', NEW.role_id, NEW.empresa_id
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER model_has_roles_misma_empresa
                BEFORE INSERT OR UPDATE ON model_has_roles
                FOR EACH ROW EXECUTE FUNCTION seguridad_validar_rol_empresa();
        SQL);

        app('cache')
            ->store(config('permission.cache.store') != 'default' ? config('permission.cache.store') : null)
            ->forget(config('permission.cache.key'));
    }

    public function down(): void
    {
        Schema::dropIfExists('role_has_permissions');
        Schema::dropIfExists('model_has_roles');
        Schema::dropIfExists('model_has_permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('permissions');
        DB::statement('DROP FUNCTION IF EXISTS seguridad_validar_rol_empresa()');
    }
};
