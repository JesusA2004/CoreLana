<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Roles de la persona: clientes, colaboradores (+ catálogo de puestos).
 *
 * Una persona puede ser cliente Y colaborador a la vez sin duplicarse (ambos apuntan
 * al mismo persona_id). sucursal_id / nodo_id referencian tablas del dominio
 * Organización (2026_01_02_*): si existen al migrar se declara FK; si no, quedan como
 * bigint indexado y la FK se agrega cuando Organización publique sus tablas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('puestos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40);
            $table->string('nombre', 150);
            $table->string('descripcion', 500)->nullable();
            $table->string('rol_sugerido', 60)->nullable()->comment('Rol base sugerido (gestor, cajero...); Seguridad decide');
            $table->unsignedBigInteger('people_id')->nullable()->comment('Id del puesto en People');
            $table->boolean('activo')->default(true);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
        });
        DB::statement('CREATE UNIQUE INDEX puestos_people_unico ON puestos (empresa_id, people_id) WHERE people_id IS NOT NULL');

        Schema::create('clientes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->string('numero_cliente', 40)->comment('Folio serie cliente');
            $table->unsignedBigInteger('sucursal_id')->nullable()->comment('FK sucursales (Organización)');
            $table->unsignedBigInteger('nodo_id')->nullable()->comment('FK nodos_operativos (Organización)');
            $table->foreignId('gestor_usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('segmento', 40)->nullable();
            $table->string('clasificacion', 40)->nullable();
            $table->unsignedInteger('ciclo')->default(0)->comment('Créditos liquidados; lo mantiene el dominio Créditos');
            $table->string('estado', 20)->default('prospecto');
            $table->timestampTz('alta_en')->nullable();
            $table->timestampTz('baja_en')->nullable();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'persona_id']);
            $table->unique(['empresa_id', 'numero_cliente']);
            $table->index(['empresa_id', 'sucursal_id', 'estado']);
            $table->index(['empresa_id', 'nodo_id']);
            $table->index(['empresa_id', 'gestor_usuario_id']);
            $table->index(['empresa_id', 'uuid']); // listados por cursor ordenados por uuid (docs/rendimiento.md)
        });
        DB::statement("ALTER TABLE clientes ADD CONSTRAINT clientes_estado_chk CHECK (estado IN ('prospecto','activo','inactivo','bloqueado','baja'))");

        Schema::create('colaboradores', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->string('numero_empleado', 40);
            $table->foreignId('puesto_id')->nullable()->constrained('puestos')->restrictOnDelete();
            $table->unsignedBigInteger('sucursal_id')->nullable()->comment('FK sucursales (Organización)');
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('fecha_alta');
            $table->date('fecha_baja')->nullable();
            $table->string('motivo_baja', 300)->nullable();
            $table->string('estado', 20)->default('activo');
            $table->string('origen', 10)->default('manual')->comment('manual | people');
            $table->unsignedBigInteger('people_id')->nullable()->comment('Id del colaborador en People');
            $table->timestampTz('sincronizado_en')->nullable();
            $table->char('huella_people', 64)->nullable()->comment('SHA-256 del último payload aplicado (detecta cambios)');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'persona_id']);
            $table->unique(['empresa_id', 'numero_empleado']);
            $table->index(['empresa_id', 'sucursal_id', 'estado']);
            $table->index(['empresa_id', 'usuario_id']);
        });
        DB::statement('CREATE UNIQUE INDEX colaboradores_people_unico ON colaboradores (empresa_id, people_id) WHERE people_id IS NOT NULL');
        DB::statement("ALTER TABLE colaboradores ADD CONSTRAINT colaboradores_estado_chk CHECK (estado IN ('activo','suspendido','baja'))");
        DB::statement("ALTER TABLE colaboradores ADD CONSTRAINT colaboradores_origen_chk CHECK (origen IN ('manual','people'))");
        DB::statement("ALTER TABLE colaboradores ADD CONSTRAINT colaboradores_baja_chk CHECK ((estado = 'baja') = (fecha_baja IS NOT NULL))");

        // FKs hacia Organización solo si sus tablas ya existen (migraciones 2026_01_02_*).
        if (Schema::hasTable('sucursales')) {
            DB::statement('ALTER TABLE clientes ADD CONSTRAINT clientes_sucursal_fk FOREIGN KEY (sucursal_id) REFERENCES sucursales (id) ON DELETE RESTRICT');
            DB::statement('ALTER TABLE colaboradores ADD CONSTRAINT colaboradores_sucursal_fk FOREIGN KEY (sucursal_id) REFERENCES sucursales (id) ON DELETE RESTRICT');
        }
        if (Schema::hasTable('nodos_operativos')) {
            DB::statement('ALTER TABLE clientes ADD CONSTRAINT clientes_nodo_fk FOREIGN KEY (nodo_id) REFERENCES nodos_operativos (id) ON DELETE RESTRICT');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('colaboradores');
        Schema::dropIfExists('clientes');
        Schema::dropIfExists('puestos');
    }
};
