<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Grupos — grupos solidarios (crédito grupal).
 *
 *  - politicas_integrantes_grupo: mínimo/máximo de integrantes por tipo de producto (y opcionalmente
 *    por producto) de la empresa; sin política se usa config('grupos.limites') o el valor por omisión.
 *  - grupos_solidarios: clave/folio, sucursal/nodo, promotor y coordinador, día y hora de reunión,
 *    lugar (domicilio + punto geográfico opcional), ciclo actual, estado (máquina de estados) y
 *    banderas de garantía solidaria / cruzada.
 *  - integrantes_grupo: membresías con alta/baja; UNA membresía activa por persona en el mismo grupo y
 *    un solo titular por cargo directivo activo (índices únicos parciales).
 *  - ciclos_grupo + participaciones_ciclo: historial de ciclos; `credito_grupal_id` / `credito_id` con FK
 *    compuesta (empresa_id, …) → creditos (2026_01_09_*, anterior a esta migración).
 *  - historial_estado_grupo: transiciones inmutables.
 *
 * Los conteos hombres/mujeres NO se almacenan: se derivan de personas_fisicas.sexo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('politicas_integrantes_grupo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo_producto', 20)->default('grupal');
            $table->foreignId('producto_crediticio_id')->nullable()->constrained('productos_crediticios')->restrictOnDelete()
                ->comment('NULL = aplica a todo el tipo de producto');
            $table->unsignedSmallInteger('minimo_integrantes');
            $table->unsignedSmallInteger('maximo_integrantes');
            $table->boolean('permite_multiples_grupos')->default(false)->comment('Si una persona puede estar activa en varios grupos');
            $table->timestampsTz();

            $table->index(['empresa_id', 'tipo_producto']);
        });
        DB::statement('ALTER TABLE politicas_integrantes_grupo ADD CONSTRAINT politicas_integrantes_rango_chk CHECK (minimo_integrantes >= 1 AND maximo_integrantes >= minimo_integrantes)');
        DB::statement('CREATE UNIQUE INDEX politicas_integrantes_unica ON politicas_integrantes_grupo (empresa_id, tipo_producto, coalesce(producto_crediticio_id, 0))');

        Schema::create('grupos_solidarios', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40)->comment('Folio serie grupo_solidario');
            $table->string('nombre', 150);
            $table->unsignedBigInteger('sucursal_id');
            $table->unsignedBigInteger('nodo_id')->nullable();
            $table->foreignId('producto_crediticio_id')->nullable()->constrained('productos_crediticios')->restrictOnDelete()
                ->comment('Producto con el que opera el grupo (define límites de integrantes)');
            $table->foreignId('promotor_usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('coordinador_usuario_id')->nullable()->constrained('users')->nullOnDelete()
                ->comment('Coordinador (colaborador) del grupo; Lendus columna «Coordinador»');
            $table->unsignedSmallInteger('dia_reunion')->nullable()->comment('ISO-8601: 1 = lunes … 7 = domingo');
            $table->time('hora_reunion')->nullable();
            $table->string('lugar_reunion', 500)->nullable()->comment('Domicilio de reunión (texto libre)');
            $table->foreignId('domicilio_reunion_id')->nullable()->constrained('domicilios')->nullOnDelete()
                ->comment('Domicilio registrado (p. ej. de la presidenta) si aplica');
            $table->geography('ubicacion_reunion', 'point', 4326)->nullable();
            $table->unsignedInteger('ciclo_actual')->default(0);
            $table->string('estado', 12)->default('formacion')->comment('formacion | activo | suspendido | disuelto');
            $table->date('fecha_formacion');
            $table->date('fecha_disolucion')->nullable();
            $table->boolean('garantia_solidaria')->default(true)->comment('Las integrantes responden solidariamente');
            $table->boolean('garantia_cruzada')->default(false)->comment('Avales cruzados entre integrantes');
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'sucursal_id', 'estado']);
            $table->index(['empresa_id', 'nodo_id']);
            $table->index(['empresa_id', 'promotor_usuario_id']);
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'nodo_id'])->references(['empresa_id', 'id'])->on('nodos_operativos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE grupos_solidarios ADD CONSTRAINT grupos_estado_chk CHECK (estado IN ('formacion','activo','suspendido','disuelto'))");
        DB::statement("ALTER TABLE grupos_solidarios ADD CONSTRAINT grupos_disolucion_chk CHECK ((estado = 'disuelto') = (fecha_disolucion IS NOT NULL))");
        DB::statement('ALTER TABLE grupos_solidarios ADD CONSTRAINT grupos_dia_chk CHECK (dia_reunion IS NULL OR dia_reunion BETWEEN 1 AND 7)');
        DB::statement('CREATE INDEX grupos_ubicacion_gist ON grupos_solidarios USING gist (ubicacion_reunion)');
        DB::statement('CREATE INDEX grupos_nombre_trgm ON grupos_solidarios USING gin (lower(nombre) gin_trgm_ops)');

        Schema::create('integrantes_grupo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('grupo_solidario_id');
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->foreignId('cliente_id')->nullable()->constrained('clientes')->restrictOnDelete();
            $table->string('cargo', 12)->default('integrante')->comment('presidenta | tesorera | secretaria | integrante');
            $table->date('fecha_alta');
            $table->date('fecha_baja')->nullable();
            $table->string('motivo_baja', 300)->nullable();
            $table->unsignedInteger('ciclo_ingreso');
            $table->unsignedInteger('ciclo_baja')->nullable();
            $table->boolean('garante_solidario')->default(true);
            $table->foreignId('alta_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('baja_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'persona_id']);
            $table->index(['empresa_id', 'grupo_solidario_id', 'fecha_baja']);
            $table->foreign(['empresa_id', 'grupo_solidario_id'])->references(['empresa_id', 'id'])->on('grupos_solidarios')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE integrantes_grupo ADD CONSTRAINT integrantes_cargo_chk CHECK (cargo IN ('presidenta','tesorera','secretaria','integrante'))");
        DB::statement('ALTER TABLE integrantes_grupo ADD CONSTRAINT integrantes_baja_chk CHECK ((fecha_baja IS NULL) = (motivo_baja IS NULL) AND (fecha_baja IS NULL OR fecha_baja >= fecha_alta))');
        DB::statement('CREATE UNIQUE INDEX integrantes_persona_activa ON integrantes_grupo (grupo_solidario_id, persona_id) WHERE fecha_baja IS NULL');
        DB::statement("CREATE UNIQUE INDEX integrantes_cargo_activo ON integrantes_grupo (grupo_solidario_id, cargo) WHERE fecha_baja IS NULL AND cargo <> 'integrante'");

        Schema::create('ciclos_grupo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('grupo_solidario_id');
            $table->unsignedInteger('numero');
            $table->date('fecha_inicio');
            $table->date('fecha_fin')->nullable();
            $table->string('estado', 10)->default('abierto')->comment('abierto | cerrado | cancelado');
            $table->foreignId('producto_crediticio_id')->nullable()->constrained('productos_crediticios')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id')->nullable()->comment('FK a solicitudes_credito (Originación) cuando se integre');
            $table->unsignedBigInteger('credito_grupal_id')->nullable()->comment('Crédito grupal (FK compuesta por empresa a creditos)');
            $table->unsignedSmallInteger('integrantes_al_inicio');
            $table->string('motivo_cierre', 300)->nullable();
            $table->foreignId('abierto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['grupo_solidario_id', 'numero']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado']);
            $table->foreign(['empresa_id', 'grupo_solidario_id'])->references(['empresa_id', 'id'])->on('grupos_solidarios')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_grupal_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE ciclos_grupo ADD CONSTRAINT ciclos_estado_chk CHECK (estado IN ('abierto','cerrado','cancelado') AND (estado = 'abierto') = (fecha_fin IS NULL))");
        DB::statement('ALTER TABLE ciclos_grupo ADD CONSTRAINT ciclos_fechas_chk CHECK (numero >= 1 AND (fecha_fin IS NULL OR fecha_fin >= fecha_inicio))');
        DB::statement("CREATE UNIQUE INDEX ciclos_grupo_abierto_unico ON ciclos_grupo (grupo_solidario_id) WHERE estado = 'abierto'");

        Schema::create('participaciones_ciclo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('ciclo_grupo_id');
            $table->foreignId('integrante_grupo_id')->constrained('integrantes_grupo')->restrictOnDelete();
            $table->string('cargo', 12)->comment('Cargo al iniciar el ciclo (instantánea)');
            $table->unsignedBigInteger('credito_id')->nullable()->comment('Crédito individual del integrante (FK compuesta por empresa a creditos)');
            $table->decimal('monto_solicitado', 24, 2)->nullable();
            $table->timestampsTz();

            $table->unique(['ciclo_grupo_id', 'integrante_grupo_id']);
            $table->index(['empresa_id', 'credito_id']);
            $table->foreign(['empresa_id', 'ciclo_grupo_id'])->references(['empresa_id', 'id'])->on('ciclos_grupo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE participaciones_ciclo ADD CONSTRAINT participaciones_monto_chk CHECK (monto_solicitado IS NULL OR monto_solicitado > 0)');

        Schema::create('historial_estado_grupo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('grupo_solidario_id');
            $table->string('estado_anterior', 12)->nullable();
            $table->string('estado_nuevo', 12);
            $table->string('motivo', 500)->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['empresa_id', 'grupo_solidario_id']);
            $table->foreign(['empresa_id', 'grupo_solidario_id'])->references(['empresa_id', 'id'])->on('grupos_solidarios')->restrictOnDelete();
        });
        DB::statement('CREATE TRIGGER historial_estado_grupo_inmutable BEFORE UPDATE OR DELETE ON historial_estado_grupo FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');

        // FK hacia atrás (patrón acordado): Originación (2026_01_08) y Créditos (2026_01_09) guardan el grupo
        // antes de que exista esta tabla; la restricción la agrega el dominio referenciado (compuesta por empresa).
        DB::statement('ALTER TABLE solicitudes_credito ADD CONSTRAINT solicitudes_credito_grupo_fk
            FOREIGN KEY (empresa_id, grupo_id) REFERENCES grupos_solidarios (empresa_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE condiciones_aprobadas ADD CONSTRAINT condiciones_aprobadas_grupo_fk
            FOREIGN KEY (empresa_id, grupo_id) REFERENCES grupos_solidarios (empresa_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE creditos ADD CONSTRAINT creditos_grupo_fk
            FOREIGN KEY (empresa_id, grupo_id) REFERENCES grupos_solidarios (empresa_id, id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        Schema::dropIfExists('historial_estado_grupo');
        Schema::dropIfExists('participaciones_ciclo');
        Schema::dropIfExists('ciclos_grupo');
        Schema::dropIfExists('integrantes_grupo');
        DB::statement('ALTER TABLE IF EXISTS solicitudes_credito DROP CONSTRAINT IF EXISTS solicitudes_credito_grupo_fk');
        DB::statement('ALTER TABLE IF EXISTS condiciones_aprobadas DROP CONSTRAINT IF EXISTS condiciones_aprobadas_grupo_fk');
        DB::statement('ALTER TABLE IF EXISTS creditos DROP CONSTRAINT IF EXISTS creditos_grupo_fk');
        Schema::dropIfExists('grupos_solidarios');
        Schema::dropIfExists('politicas_integrantes_grupo');
    }
};
