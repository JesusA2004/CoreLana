<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cortes y reportes (1/3): calendarios de periodos de reporte por empresa (docs/cortes.md §1).
 *
 *  - calendarios_reporte: tipo (mes_natural | mes_operativo_4_semanas | semanal | quincenal), día de
 *    inicio de semana (ISO 1=lunes), fecha ancla del año operativo (mes/día) y periodo que absorbe la
 *    semana extra en años de 53 semanas.
 *  - periodos_reporte: periodos generados (P01-2026…), sin traslapes por calendario (EXCLUDE gist),
 *    estado abierto/cerrado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendarios_reporte', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40);
            $table->string('nombre', 120);
            $table->string('tipo', 30);
            $table->unsignedSmallInteger('dia_inicio_semana')->default(1)->comment('ISO: 1 = lunes … 7 = domingo');
            $table->date('fecha_ancla')->nullable()->comment('Mes operativo: fecha (mes/día) cuyo día de inicio de semana más cercano abre el año operativo');
            $table->unsignedSmallInteger('periodo_semana_extra')->default(13)->comment('Periodo (1-13) que absorbe la semana 53');
            $table->boolean('es_principal')->default(false);
            $table->boolean('activo')->default(true);
            $table->jsonb('nombres_periodos')->nullable()->comment('Nombre manual por número de periodo {"1": "Enero operativo", ...}');
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'clave']);
        });
        DB::statement("ALTER TABLE calendarios_reporte ADD CONSTRAINT calendarios_reporte_chk CHECK (
            tipo IN ('mes_natural','mes_operativo_4_semanas','semanal','quincenal')
            AND dia_inicio_semana BETWEEN 1 AND 7 AND periodo_semana_extra BETWEEN 1 AND 13
            AND (tipo <> 'mes_operativo_4_semanas' OR fecha_ancla IS NOT NULL))");
        DB::statement('CREATE UNIQUE INDEX calendarios_reporte_principal_un ON calendarios_reporte (empresa_id) WHERE es_principal');

        Schema::create('periodos_reporte', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('calendario_id');
            $table->unsignedSmallInteger('anio');
            $table->unsignedSmallInteger('numero');
            $table->string('clave', 20)->comment('P01-2026, M03-2026, S12-2026, Q05-2026');
            $table->string('nombre', 120);
            $table->date('desde');
            $table->date('hasta')->comment('Inclusive');
            $table->unsignedSmallInteger('semanas')->nullable();
            $table->string('estado', 10)->default('abierto');
            $table->timestampTz('cerrado_en')->nullable();
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['calendario_id', 'clave']);
            $table->unique(['calendario_id', 'anio', 'numero']);
            $table->index(['empresa_id', 'calendario_id', 'desde']);
            $table->foreign(['empresa_id', 'calendario_id'])->references(['empresa_id', 'id'])->on('calendarios_reporte')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE periodos_reporte ADD CONSTRAINT periodos_reporte_chk CHECK (hasta >= desde AND estado IN ('abierto','cerrado') AND ((estado = 'cerrado') = (cerrado_en IS NOT NULL)))");
        DB::statement("ALTER TABLE periodos_reporte ADD CONSTRAINT periodos_reporte_sin_traslape EXCLUDE USING gist (calendario_id WITH =, daterange(desde, hasta, '[]') WITH &&)");
        // Un periodo cerrado no cambia (las fechas nunca se mueven una vez cerrado).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reportes_periodos_validar() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.estado = 'cerrado' THEN
                        RAISE EXCEPTION 'El periodo % está cerrado y no se elimina', OLD.clave USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                IF OLD.estado = 'cerrado' THEN
                    RAISE EXCEPTION 'El periodo % está cerrado: es inmutable', OLD.clave USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER periodos_reporte_validar BEFORE UPDATE OR DELETE ON periodos_reporte
                FOR EACH ROW EXECUTE FUNCTION reportes_periodos_validar();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('periodos_reporte');
        DB::statement('DROP FUNCTION IF EXISTS reportes_periodos_validar()');
        Schema::dropIfExists('calendarios_reporte');
    }
};
