<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rutas: rutas de campo, historial de quién cubrió cada ruta y paradas planeadas.
 *
 * - El área permitida de una ruta es la geocerca vinculada (geocercas, dominio Organización) y/o un
 *   corredor alrededor de un trayecto planeado (LineString). El corredor se guarda también como
 *   polígono (ST_Buffer) para dibujarlo en el mapa; la evaluación de rastreo usa la distancia exacta
 *   al trayecto menos radio_corredor_metros (docs/rutas.md).
 * - Cobranza (2026_01_13_0005xx+) referencia rutas con FK compuesta (empresa_id, ruta_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rutas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40);
            $table->string('nombre', 150);
            $table->string('descripcion', 500)->nullable();
            $table->unsignedBigInteger('sucursal_id');
            $table->unsignedBigInteger('nodo_id')->nullable()->comment('Nodo operativo tipo ruta_cobranza o movil');
            $table->foreignId('gestor_titular_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('gestor_suplente_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('dias_operacion')->default(DB::raw("'[1,2,3,4,5]'::jsonb"))->comment('ISO-8601: 1 = lunes … 7 = domingo');
            $table->unsignedBigInteger('geocerca_id')->nullable()->comment('Área permitida (geocercas)');
            $table->unsignedBigInteger('caja_id')->nullable()->comment('Caja (fija o móvil) de la ruta; una caja por ruta. Encargado: cajas.responsable_usuario_id');
            $table->decimal('radio_corredor_metros', 10, 2)->nullable()->comment('Distancia máxima al trayecto planeado');
            $table->decimal('tolerancia_metros', 10, 2)->default(50)->comment('Margen adicional antes de considerar "fuera"');
            $table->decimal('radio_visita_metros', 10, 2)->default(150)->comment('Radio de validación de visitas contra el domicilio');
            $table->string('estado', 15)->default('activa');
            $table->boolean('titular_exclusivo')->default(false)->comment('Copia de rutas.gestor_una_ruta al asignar: el titular no puede serlo de otra ruta exclusiva');
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'sucursal_id', 'estado']);
            $table->index(['empresa_id', 'gestor_titular_id']);
            $table->index(['empresa_id', 'gestor_suplente_id']);
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'nodo_id'])->references(['empresa_id', 'id'])->on('nodos_operativos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'geocerca_id'])->references(['empresa_id', 'id'])->on('geocercas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'caja_id'])->references(['empresa_id', 'id'])->on('cajas')->restrictOnDelete();
        });
        // Un gestor titular de a lo más una ruta (si la política de la empresa lo exige). DIFERIBLE: las
        // rotaciones (cadenas y ciclos A→B→C→A) se ejecutan en una transacción sin titular temporal y la
        // restricción se verifica al COMMIT.
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
        DB::statement('ALTER TABLE rutas ADD CONSTRAINT rutas_titular_una_ruta
            EXCLUDE USING gist (empresa_id WITH =, gestor_titular_id WITH =)
            WHERE (titular_exclusivo AND gestor_titular_id IS NOT NULL)
            DEFERRABLE INITIALLY DEFERRED');
        // Una caja pertenece a lo más a una ruta.
        DB::statement('CREATE UNIQUE INDEX rutas_caja_unica ON rutas (empresa_id, caja_id) WHERE caja_id IS NOT NULL');
        DB::statement('ALTER TABLE rutas ADD COLUMN trayecto_planeado geography(LineString, 4326) NULL');
        DB::statement('ALTER TABLE rutas ADD COLUMN corredor geography(MultiPolygon, 4326) NULL');
        DB::statement('CREATE INDEX rutas_trayecto_gist ON rutas USING GIST (trayecto_planeado)');
        DB::statement('CREATE INDEX rutas_corredor_gist ON rutas USING GIST (corredor)');
        DB::statement("ALTER TABLE rutas ADD CONSTRAINT rutas_estado_chk CHECK (estado IN ('activa','suspendida','inactiva'))");
        DB::statement("ALTER TABLE rutas ADD CONSTRAINT rutas_dias_chk CHECK (jsonb_typeof(dias_operacion) = 'array')");
        DB::statement('ALTER TABLE rutas ADD CONSTRAINT rutas_corredor_chk CHECK ((trayecto_planeado IS NULL) = (radio_corredor_metros IS NULL) AND (trayecto_planeado IS NULL) = (corredor IS NULL))');
        DB::statement('ALTER TABLE rutas ADD CONSTRAINT rutas_metros_chk CHECK (tolerancia_metros >= 0 AND radio_visita_metros > 0 AND (radio_corredor_metros IS NULL OR radio_corredor_metros > 0))');
        DB::statement('ALTER TABLE rutas ADD CONSTRAINT rutas_gestores_chk CHECK (gestor_suplente_id IS NULL OR gestor_suplente_id IS DISTINCT FROM gestor_titular_id)');

        // Quién cubrió la ruta y cuándo. Reportes: "gestor vigente" (rol titular) y "quién operó/cobró"
        // (rol volante durante una cobertura; si no hay, el titular). Un renglón vigente por rol.
        Schema::create('historial_asignaciones_ruta', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('ruta_id');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('rol', 10)->comment('titular | suplente | volante (cobertura temporal)');
            $table->unsignedBigInteger('cobertura_id')->nullable()->comment('Solo rol volante: coberturas_ruta (FK en 2026_01_13_000110)');
            $table->timestampTz('vigente_desde');
            $table->timestampTz('vigente_hasta')->nullable();
            $table->string('motivo', 300)->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('creado_en')->useCurrent();

            $table->index(['empresa_id', 'ruta_id', 'rol', 'vigente_desde']);
            $table->index(['empresa_id', 'usuario_id', 'vigente_desde']);
            $table->foreign(['empresa_id', 'ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE historial_asignaciones_ruta ADD CONSTRAINT historial_asignaciones_ruta_rol_chk CHECK (rol IN ('titular','suplente','volante') AND ((rol = 'volante') = (cobertura_id IS NOT NULL)))");
        DB::statement('ALTER TABLE historial_asignaciones_ruta ADD CONSTRAINT historial_asignaciones_ruta_vigencia_chk CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)');
        DB::statement('CREATE UNIQUE INDEX historial_asignaciones_ruta_vigente ON historial_asignaciones_ruta (ruta_id, rol) WHERE vigente_hasta IS NULL');

        // Paradas planeadas (orden + ventana horaria). Referencias por id a cliente/domicilio (Personas).
        Schema::create('puntos_ruta', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('ruta_id');
            $table->unsignedInteger('orden');
            $table->string('nombre', 150)->nullable();
            $table->foreignId('cliente_id')->nullable()->constrained('clientes')->restrictOnDelete();
            $table->foreignId('domicilio_id')->nullable()->constrained('domicilios')->restrictOnDelete();
            $table->time('ventana_inicio')->nullable();
            $table->time('ventana_fin')->nullable();
            $table->jsonb('dias_semana')->nullable()->comment('NULL = todos los días de operación de la ruta');
            $table->string('notas', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'ruta_id', 'orden']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'cliente_id']);
            $table->foreign(['empresa_id', 'ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE puntos_ruta ADD CONSTRAINT puntos_ruta_ventana_chk CHECK (ventana_inicio IS NULL OR ventana_fin IS NULL OR ventana_fin > ventana_inicio)');

        // FK hacia atrás (patrón acordado): Originación (2026_01_08) y Créditos (2026_01_09) guardan la ruta
        // antes de que exista esta tabla; la restricción la agrega el dominio referenciado (compuesta por empresa).
        DB::statement('ALTER TABLE solicitudes_credito ADD CONSTRAINT solicitudes_credito_ruta_fk
            FOREIGN KEY (empresa_id, ruta_id) REFERENCES rutas (empresa_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE creditos ADD CONSTRAINT creditos_ruta_fk
            FOREIGN KEY (empresa_id, ruta_id) REFERENCES rutas (empresa_id, id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        Schema::dropIfExists('puntos_ruta');
        Schema::dropIfExists('historial_asignaciones_ruta');
        DB::statement('ALTER TABLE IF EXISTS solicitudes_credito DROP CONSTRAINT IF EXISTS solicitudes_credito_ruta_fk');
        DB::statement('ALTER TABLE IF EXISTS creditos DROP CONSTRAINT IF EXISTS creditos_ruta_fk');
        Schema::dropIfExists('rutas');
    }
};
