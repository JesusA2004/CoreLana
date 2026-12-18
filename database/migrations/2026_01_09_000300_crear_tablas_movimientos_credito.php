<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Créditos (3/5): libro de movimientos del crédito (INMUTABLE) y devengos diarios.
 *
 *  - movimientos_credito: todo cambio de saldo es un movimiento (desembolso, cargo, moratorio,
 *    pago, condonación, ajuste, recálculo, traspaso a vencida, castigo, reverso). Distingue
 *    fecha_valor (date, a qué día corresponde) de registrado_en (timestamptz) y corte_id (ADR 0005).
 *    Idempotencia: UNIQUE (empresa_id, tipo, origen_tipo, origen_uuid). Un reverso referencia al
 *    original (movimiento_reversado_id único: un original se reversa a lo más una vez).
 *  - detalles_movimiento_credito: renglón por cuota × concepto con importe CON SIGNO (los reversos
 *    llevan el importe negado). Σ detalles por concepto y efecto = proyección en conceptos_cuota.
 *  - devengos: interés ordinario devengado por crédito, cuota y día (escala 12). origen «diario»:
 *    una fila por cuota y día (UNIQUE parcial); origen «ajuste»: compensación (con signo) que lleva el
 *    devengado al objetivo tras un reemplazo de calendario, una liquidación o un movimiento con fecha
 *    valor anterior a lo ya devengado (ConciliadorDevengo). Nunca se actualiza ni se borra.
 * Libro inmutable: detalles y devengos con corelana_prohibir_modificacion; movimientos_credito con
 * corelana_prohibir_modificacion_salvo_corte (solo asignar corte_id una vez). La FK de corte_id la
 * agrega Reportes (2026_01_17_000200), dueño de cortes.
 */
return new class extends Migration
{
    public const TIPOS = ['desembolso', 'cargo', 'moratorio', 'pago', 'condonacion', 'ajuste', 'recalculo', 'traspaso_vencida', 'traspaso_vigente', 'castigo', 'liquidacion', 'aplicacion_saldo', 'reverso', 'saldo_inicial_migracion'];

    public function up(): void
    {
        Schema::create('movimientos_credito', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->string('tipo', 30);
            $table->string('clase_transaccion', 15)->nullable()->comment('PAGO, DESCUENTO, CONDONACION, AJUSTE, BONIFICACION, CASTIGO, REVERSO, SALDO_FAVOR (aplicación de saldo a favor), MIGRACION (saldo inicial de un crédito migrado)');
            $table->string('operacion', 30)->nullable()->comment('pago_contrato, comision_apertura, acuerdo_cliente, unificacion, seguros, reestructura, gastos_cobranza, refinanciamiento, castigo, ajuste...');
            $table->decimal('monto', 24, 2)->comment('Importe del hecho (pago recibido, cargo, condonación...)');
            $table->decimal('monto_aplicado', 24, 2)->default(0)->comment('Parte aplicada a conceptos de cuotas');
            $table->decimal('excedente', 24, 2)->default(0)->comment('Sobrante (saldo a favor) del pago');
            $table->string('estrategia_excedente', 30)->nullable();
            $table->date('fecha_valor');
            $table->timestampTz('registrado_en')->useCurrent();
            $table->unsignedBigInteger('corte_id')->nullable()->comment('Corte en que se reporta (dominio Cortes; sin FK hasta que exista)');
            $table->foreignId('operado_por')->nullable()->constrained('users')->restrictOnDelete()->comment('Quién operó (KPI por persona)');
            $table->unsignedBigInteger('caja_id')->nullable()->comment('Caja de quien cobró (cajas)');
            $table->unsignedBigInteger('sesion_caja_id')->nullable();
            $table->unsignedBigInteger('ruta_id')->nullable()->comment('Ruta a la que se atribuye (rutas, sin FK)');
            $table->unsignedBigInteger('cobertura_id')->nullable()->comment('Cobertura de gestor volante (coberturas_ruta, sin FK)');
            $table->string('origen_tipo', 40)->comment('pago, desembolso, condonacion, devengo, proceso...');
            $table->uuid('origen_uuid')->comment('uuid estable del hecho de origen (idempotencia)');
            $table->unsignedBigInteger('movimiento_reversado_id')->nullable();
            $table->string('motivo', 500)->nullable();
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('dias_atraso_contrato')->nullable()->comment('Foto de días de atraso al registrar');
            $table->jsonb('metadatos')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['empresa_id', 'tipo', 'origen_tipo', 'origen_uuid']);
            $table->unique('movimiento_reversado_id');
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'credito_id', 'fecha_valor']);
            $table->index(['empresa_id', 'corte_id']);
            $table->index(['empresa_id', 'origen_uuid']);
            $table->index(['empresa_id', 'operado_por', 'fecha_valor']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'movimiento_reversado_id'])->references(['empresa_id', 'id'])->on('movimientos_credito')->restrictOnDelete();
        });
        $tipos = "'".implode("','", self::TIPOS)."'";
        DB::statement("ALTER TABLE movimientos_credito ADD CONSTRAINT movimientos_credito_chk CHECK (tipo IN ({$tipos})
            AND (clase_transaccion IS NULL OR clase_transaccion IN ('PAGO','DESCUENTO','CONDONACION','AJUSTE','BONIFICACION','CASTIGO','REVERSO','SALDO_FAVOR','MIGRACION'))
            AND monto >= 0 AND monto_aplicado >= 0 AND excedente >= 0
            AND ((tipo = 'reverso') = (movimiento_reversado_id IS NOT NULL)))");
        DB::statement('CREATE INDEX movimientos_credito_registrado_brin ON movimientos_credito USING brin (registrado_en)');

        Schema::create('detalles_movimiento_credito', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('movimiento_id');
            $table->unsignedBigInteger('credito_id');
            $table->unsignedBigInteger('cuota_id')->nullable()->comment('NULL = sin cuota (saldo a favor)');
            $table->unsignedBigInteger('concepto_cuota_id')->nullable();
            $table->string('categoria', 30);
            $table->string('tipo_concepto', 30)->nullable();
            $table->string('efecto', 20)->comment('cargo (exigible), pago, condonacion, ajuste, saldo_a_favor');
            $table->decimal('monto', 24, 2)->comment('Con signo (reversos negativos)');
            $table->boolean('es_pago_adelantado')->default(false)->comment('Aplicado a cuota con vencimiento > fecha_valor');
            $table->integer('dias_vencido_cuota')->nullable()->comment('max(0, fecha_valor − vencimiento de la cuota)');
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['empresa_id', 'movimiento_id']);
            $table->index(['empresa_id', 'credito_id', 'categoria']);
            $table->index(['empresa_id', 'cuota_id']);
            $table->foreign(['empresa_id', 'movimiento_id'])->references(['empresa_id', 'id'])->on('movimientos_credito')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cuota_id'])->references(['empresa_id', 'id'])->on('cuotas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'concepto_cuota_id'])->references(['empresa_id', 'id'])->on('conceptos_cuota')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE detalles_movimiento_credito ADD CONSTRAINT detalles_movimiento_credito_chk CHECK (efecto IN ('cargo','pago','condonacion','ajuste','saldo_a_favor')
            AND monto <> 0 AND ((efecto = 'saldo_a_favor') = (concepto_cuota_id IS NULL)))");

        Schema::create('devengos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->unsignedBigInteger('cuota_id');
            $table->date('fecha');
            $table->string('tipo', 20)->default('interes')->comment('interes (ordinario)');
            $table->decimal('monto', 30, 12)->comment('Devengo del día');
            $table->decimal('acumulado_cuota', 30, 12)->comment('Acumulado de la cuota al día');
            $table->decimal('monto_contable', 24, 2)->comment('round2(acumulado) − round2(acumulado anterior): Σ cuadra con la tabla');
            $table->decimal('iva_contable', 24, 2)->default(0);
            $table->boolean('cartera_vencida')->default(false)->comment('true = se registró en cuentas de orden');
            $table->string('origen', 10)->default('diario')->comment('diario | ajuste (compensación con signo)');
            $table->uuid('movimiento_uuid')->nullable()->comment('Ajuste: movimiento del crédito que lo provocó (si lo hay)');
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['empresa_id', 'fecha']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cuota_id'])->references(['empresa_id', 'id'])->on('cuotas')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE devengos ADD CONSTRAINT devengos_origen_chk CHECK (origen IN ('diario','ajuste') AND (origen = 'ajuste' OR movimiento_uuid IS NULL))");
        DB::statement("CREATE UNIQUE INDEX devengos_diario_uq ON devengos (credito_id, cuota_id, fecha, tipo) WHERE origen = 'diario'");
        DB::statement('CREATE INDEX devengos_credito_idx ON devengos (empresa_id, credito_id, cuota_id)');

        // movimientos_credito: inmutable salvo la asignación única de corte_id (NULL → valor) al cerrar un corte (ADR 0005).
        DB::unprepared('CREATE TRIGGER movimientos_credito_inmutable BEFORE UPDATE OR DELETE ON movimientos_credito FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion_salvo_corte();');
        foreach (['detalles_movimiento_credito', 'devengos'] as $tabla) {
            DB::unprepared("CREATE TRIGGER {$tabla}_inmutable BEFORE UPDATE OR DELETE ON {$tabla} FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();");
        }
        // Solo inserción (docs/rendimiento.md): vacuum por inserción temprano mantiene el visibility map.
        DB::statement('ALTER TABLE movimientos_credito SET (autovacuum_vacuum_insert_scale_factor = 0.05)');
    }

    public function down(): void
    {
        Schema::dropIfExists('devengos');
        Schema::dropIfExists('detalles_movimiento_credito');
        Schema::dropIfExists('movimientos_credito');
    }
};
