<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Créditos (2/5): versiones de condiciones (inmutables), calendarios de pago versionados,
 * cuotas y conceptos por cuota.
 *
 *  - versiones_condiciones_credito y calendarios_pago son INMUTABLES: un abono a capital con
 *    recálculo, una renovación o una reestructura crean una versión/calendario NUEVO; el crédito
 *    apunta al vigente (creditos.version_condiciones_vigente_id / calendario_vigente_id).
 *  - cuotas: el plan (número, fechas, saldos de capital) es inmutable; solo cambian estado,
 *    pagada_en, moratorio_calculado_hasta y vigente (al reemplazarse por un calendario nuevo).
 *  - conceptos_cuota: monto_programado inmutable; exigible/pagado/condonado/ajustado los mueve
 *    ÚNICAMENTE el libro (LibroCredito) dentro de la transacción con el crédito bloqueado.
 *    saldo = exigible − pagado − condonado + ajustado (columna generada) y nunca es negativo.
 */
return new class extends Migration
{
    public const CATEGORIAS = [
        'capital', 'interes_ordinario', 'iva_interes_ordinario', 'interes_moratorio', 'iva_interes_moratorio',
        'cargo_inicial', 'iva_cargo_inicial', 'cargo_calendario', 'iva_cargo_calendario',
        'cargo_vencimiento', 'iva_cargo_vencimiento', 'cargo_evento', 'iva_cargo_evento', 'seguro', 'iva_seguro',
    ];

    public function up(): void
    {
        Schema::create('versiones_condiciones_credito', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->unsignedSmallInteger('numero');
            $table->string('motivo', 30)->comment('activacion, abono_capital_reduce_plazo, abono_capital_reduce_cuota, renovacion, reestructura');
            $table->date('fecha_inicio');
            $table->decimal('monto_principal', 24, 2);
            $table->decimal('saldo_capital_inicial', 24, 2);
            $table->decimal('tasa_anual', 20, 12);
            $table->decimal('tasa_moratoria_anual', 20, 12);
            $table->string('regla_tasa_id', 60)->comment('uuid de reglas_tasa o "base"');
            $table->string('regla_tasa_descripcion', 300);
            $table->string('frecuencia', 20);
            $table->unsignedSmallInteger('numero_cuotas');
            $table->decimal('plazo_meses', 10, 4)->comment('numero_cuotas × 12 / periodos por año');
            $table->string('metodo_amortizacion', 30);
            $table->string('convencion_dias', 20);
            $table->string('base_moratorio', 30);
            $table->decimal('iva_tasa', 20, 12);
            $table->boolean('iva_sobre_interes');
            $table->boolean('iva_sobre_moratorios');
            $table->decimal('cuota', 24, 2)->nullable()->comment('Cuota ordinaria (capital + interés + IVA) de la primera cuota regular');
            $table->decimal('cuota_cargos_calendario', 24, 2)->default(0);
            $table->decimal('cuota_total', 24, 2)->nullable();
            $table->decimal('cuota_nivelada', 24, 2)->nullable()->comment('Cuota nivelada del motor (base del recálculo por reducción de plazo)');
            $table->decimal('capital_por_periodo', 24, 2)->nullable();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['credito_id', 'numero']);
            $table->unique(['empresa_id', 'id']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE versiones_condiciones_credito ADD CONSTRAINT versiones_condiciones_credito_chk CHECK (numero >= 1 AND numero_cuotas >= 1 AND monto_principal > 0 AND saldo_capital_inicial > 0 AND tasa_anual >= 0)');

        Schema::create('calendarios_pago', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->unsignedBigInteger('version_condiciones_id');
            $table->unsignedSmallInteger('numero_version');
            $table->unsignedSmallInteger('desde_cuota')->comment('Primera cuota que define (las anteriores siguen siendo las del calendario previo)');
            $table->string('motivo', 30);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['credito_id', 'numero_version']);
            $table->unique(['empresa_id', 'id']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'version_condiciones_id'])->references(['empresa_id', 'id'])->on('versiones_condiciones_credito')->restrictOnDelete();
        });

        Schema::create('cuotas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->unsignedBigInteger('calendario_pago_id');
            $table->unsignedSmallInteger('numero');
            $table->date('fecha_inicio');
            $table->date('fecha_vencimiento');
            $table->date('fecha_limite')->comment('fecha_vencimiento + días de tolerancia del producto');
            $table->unsignedSmallInteger('dias');
            $table->decimal('saldo_capital_inicial', 24, 2);
            $table->decimal('saldo_capital_final', 24, 2);
            $table->decimal('monto_programado', 24, 2)->comment('Total programado de la cuota (plan)');
            $table->boolean('es_gracia')->default(false);
            $table->string('estado', 15)->default('pendiente');
            $table->boolean('vigente')->default(true)->comment('false = reemplazada por un calendario posterior');
            $table->date('pagada_en')->nullable()->comment('Fecha valor del pago que la liquidó');
            $table->date('moratorio_calculado_hasta')->nullable();
            $table->timestampsTz();

            $table->unique(['calendario_pago_id', 'numero']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'credito_id', 'vigente', 'fecha_vencimiento']);
            $table->index(['empresa_id', 'fecha_vencimiento', 'estado']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'calendario_pago_id'])->references(['empresa_id', 'id'])->on('calendarios_pago')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE cuotas ADD CONSTRAINT cuotas_chk CHECK (numero >= 1 AND fecha_vencimiento > fecha_inicio AND fecha_limite >= fecha_vencimiento
            AND estado IN ('pendiente','parcial','pagada','vencida','condonada','reemplazada') AND (estado <> 'pagada' OR pagada_en IS NOT NULL)
            AND ((estado = 'reemplazada') = (NOT vigente)) AND saldo_capital_inicial >= 0 AND saldo_capital_final >= 0)");
        // Una sola cuota vigente con el mismo número por crédito.
        DB::statement('CREATE UNIQUE INDEX cuotas_vigente_numero_uq ON cuotas (credito_id, numero) WHERE vigente');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION creditos_proteger_cuota() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las cuotas no se eliminan: se reemplazan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF (to_jsonb(NEW) - 'estado' - 'vigente' - 'pagada_en' - 'moratorio_calculado_hasta' - 'updated_at')
                   IS DISTINCT FROM (to_jsonb(OLD) - 'estado' - 'vigente' - 'pagada_en' - 'moratorio_calculado_hasta' - 'updated_at') THEN
                    RAISE EXCEPTION 'El plan de la cuota % es inmutable', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                -- Solo el reverso de un recálculo reactiva cuotas reemplazadas (bandera local de la transacción).
                IF NOT OLD.vigente AND NEW.vigente AND COALESCE(current_setting('corelana.creditos_reactivar_cuotas', true), '') <> 'on' THEN
                    RAISE EXCEPTION 'Una cuota reemplazada no vuelve a estar vigente' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER cuotas_proteger BEFORE UPDATE OR DELETE ON cuotas FOR EACH ROW EXECUTE FUNCTION creditos_proteger_cuota();
        SQL);

        Schema::create('conceptos_cuota', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->unsignedBigInteger('cuota_id');
            $table->string('categoria', 30)->comment('Categoría de reporte (paridad Lendus): capital, interes_ordinario, cargo_calendario...');
            $table->string('tipo_concepto', 30)->comment('TipoConcepto del motor (prelación)');
            $table->string('codigo', 60)->comment('Clave del concepto de producto o la categoría');
            $table->decimal('monto_programado', 24, 2)->default(0);
            $table->decimal('exigible', 24, 2)->default(0);
            $table->decimal('pagado', 24, 2)->default(0);
            $table->decimal('condonado', 24, 2)->default(0);
            $table->decimal('ajustado', 24, 2)->default(0)->comment('Con signo: + aumenta el adeudo, − lo reduce');
            $table->decimal('devengado', 30, 12)->default(0)->comment('Interés ordinario devengado (contable)');
            // Parámetros del devengo lineal (ObjetivoDevengo): objetivo(d) = monto × (d − inicio)/(fin − inicio).
            $table->date('devengo_inicio')->nullable()->comment('NULL = fecha_inicio de la cuota; fecha efectiva si hereda devengo de una cuota reemplazada');
            $table->date('devengo_fin')->nullable()->comment('NULL = fecha_vencimiento; fecha efectiva al congelar (reemplazo/liquidación)');
            $table->decimal('devengo_base', 30, 12)->default(0)->comment('Devengo heredado de la cuota reemplazada (no se vuelve a devengar)');
            $table->decimal('devengo_monto', 30, 12)->nullable()->comment('Monto congelado a devengar; NULL = exigible + ajustado − devengo_base');
            $table->decimal('saldo', 24, 2)->storedAs('exigible - pagado - condonado + ajustado');
            $table->timestampsTz();

            $table->unique(['cuota_id', 'codigo']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'credito_id', 'categoria']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cuota_id'])->references(['empresa_id', 'id'])->on('cuotas')->restrictOnDelete();
        });
        $categorias = "'".implode("','", self::CATEGORIAS)."'";
        DB::statement("ALTER TABLE conceptos_cuota ADD CONSTRAINT conceptos_cuota_chk CHECK (categoria IN ({$categorias}) AND exigible >= 0 AND pagado >= 0 AND condonado >= 0 AND monto_programado >= 0 AND exigible - pagado - condonado + ajustado >= 0)");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION creditos_proteger_concepto_cuota() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Los conceptos de cuota no se eliminan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.monto_programado IS DISTINCT FROM OLD.monto_programado OR NEW.categoria IS DISTINCT FROM OLD.categoria
                   OR NEW.codigo IS DISTINCT FROM OLD.codigo OR NEW.cuota_id IS DISTINCT FROM OLD.cuota_id OR NEW.credito_id IS DISTINCT FROM OLD.credito_id THEN
                    RAISE EXCEPTION 'El plan del concepto de cuota % es inmutable', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER conceptos_cuota_proteger BEFORE UPDATE OR DELETE ON conceptos_cuota FOR EACH ROW EXECUTE FUNCTION creditos_proteger_concepto_cuota();
        SQL);

        foreach (['versiones_condiciones_credito', 'calendarios_pago'] as $tabla) {
            DB::unprepared("CREATE TRIGGER {$tabla}_inmutable BEFORE UPDATE OR DELETE ON {$tabla} FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();");
        }

        DB::statement('ALTER TABLE creditos ADD CONSTRAINT creditos_version_condiciones_fk FOREIGN KEY (empresa_id, version_condiciones_vigente_id) REFERENCES versiones_condiciones_credito (empresa_id, id)');
        DB::statement('ALTER TABLE creditos ADD CONSTRAINT creditos_calendario_vigente_fk FOREIGN KEY (empresa_id, calendario_vigente_id) REFERENCES calendarios_pago (empresa_id, id)');
        // UPDATE frecuente de la misma fila (aplicación de pagos, devengo): espacio para HOT updates (docs/rendimiento.md).
        DB::statement('ALTER TABLE cuotas SET (fillfactor = 85)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE creditos DROP CONSTRAINT IF EXISTS creditos_version_condiciones_fk');
        DB::statement('ALTER TABLE creditos DROP CONSTRAINT IF EXISTS creditos_calendario_vigente_fk');
        Schema::dropIfExists('conceptos_cuota');
        Schema::dropIfExists('cuotas');
        Schema::dropIfExists('calendarios_pago');
        Schema::dropIfExists('versiones_condiciones_credito');
        DB::statement('DROP FUNCTION IF EXISTS creditos_proteger_cuota()');
        DB::statement('DROP FUNCTION IF EXISTS creditos_proteger_concepto_cuota()');
    }
};
