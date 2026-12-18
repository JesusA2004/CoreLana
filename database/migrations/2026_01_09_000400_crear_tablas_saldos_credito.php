<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Créditos (4/5): fotografía VIGENTE de saldos por crédito (saldos_credito) y por crédito ×
 * categoría de concepto (saldos_credito_conceptos, columnas de paridad Lendus B.3 55-140).
 *
 * Solo la escribe el libro (LibroCredito::recalcularSaldos) dentro de la misma transacción que el
 * movimiento, con la fila del crédito bloqueada (FOR UPDATE). Es una proyección: el comando
 * corelana:creditos:verificar-integridad comprueba saldos == Σ movimientos. Las fotos por corte
 * cerrado son de Cortes (snapshots_cartera).
 * Definición de días (dias_vencido / dias_atraso / dias_mora) y tramo: docs/creditos.md §5.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saldos_credito', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->unsignedInteger('version')->default(0)->comment('Se incrementa en cada recálculo');
            $table->date('calculado_al')->comment('Fecha de referencia de pendiente/atrasado/días');
            foreach (['total_exigible', 'total_pagado', 'total_condonado', 'total_ajustado', 'saldo_total',
                'saldo_capital', 'saldo_interes', 'saldo_iva_interes', 'saldo_moratorio', 'saldo_iva_moratorio',
                'saldo_cargos', 'saldo_iva_cargos', 'saldo_seguros', 'saldo_iva_seguros',
                'capital_vigente', 'capital_atrasado', 'saldo_pendiente', 'saldo_atrasado', 'saldo_vencido_mora',
                'saldo_a_favor', 'excedente_pagado', 'garantia_liquida_saldo'] as $columna) {
                $table->decimal($columna, 24, 2)->default(0);
            }
            $table->decimal('interes_devengado', 30, 12)->default(0);
            $table->decimal('saldo_liquidar', 24, 2)->nullable()->comment('CotizadorLiquidacion a calculado_al');
            $table->unsignedSmallInteger('cuotas_totales')->default(0);
            $table->unsignedSmallInteger('cuotas_pagadas')->default(0);
            $table->unsignedSmallInteger('cuotas_vencidas')->default(0)->comment('Vencidas con saldo («Pagos atrasados»)');
            $table->unsignedSmallInteger('cuotas_pendientes')->default(0)->comment('Con saldo («Pagos pendientes»)');
            $table->unsignedSmallInteger('numero_siguiente_pago')->nullable();
            $table->date('fecha_siguiente_pago')->nullable();
            $table->date('fecha_primer_pago_realizado')->nullable();
            $table->date('fecha_ultimo_pago')->nullable();
            $table->decimal('monto_ultimo_pago', 24, 2)->nullable();
            $table->date('fecha_ultima_transaccion')->nullable();
            $table->unsignedInteger('dias_vencido')->default(0);
            $table->unsignedInteger('dias_atraso')->default(0);
            $table->unsignedInteger('dias_mora')->default(0);
            $table->string('tramo_mora', 10)->default('0');
            $table->date('ultimo_devengo')->nullable()->comment('Último día devengado (idempotencia del devengo diario)');
            $table->timestampTz('updated_at')->nullable();

            $table->unique('credito_id');
            $table->unique(['empresa_id', 'credito_id']);
            $table->index(['empresa_id', 'tramo_mora', 'dias_vencido']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE saldos_credito ADD CONSTRAINT saldos_credito_chk CHECK (tramo_mora IN ('0','1-30','31-60','61-90','91-120','>120')
            AND saldo_total >= 0 AND saldo_capital >= 0 AND saldo_a_favor >= 0)");

        Schema::create('saldos_credito_conceptos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->string('categoria', 30);
            foreach (['total', 'pagado', 'condonado', 'ajustado', 'saldo', 'pendiente', 'atrasado'] as $columna) {
                $table->decimal($columna, 24, 2)->default(0);
            }
            $table->decimal('devengado', 30, 12)->default(0);
            $table->timestampTz('updated_at')->nullable();

            $table->unique(['credito_id', 'categoria']);
            $table->index(['empresa_id', 'categoria']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE saldos_credito_conceptos ADD CONSTRAINT saldos_credito_conceptos_chk CHECK (saldo = total - pagado - condonado + ajustado AND saldo = pendiente + atrasado AND saldo >= 0)');
        // Proyección actualizada en cada pago/devengo (docs/rendimiento.md): fillfactor para HOT updates y
        // vacuum/analyze tempranos.
        DB::statement('ALTER TABLE saldos_credito SET (fillfactor = 80, autovacuum_vacuum_scale_factor = 0.02, autovacuum_analyze_scale_factor = 0.02)');
        DB::statement('ALTER TABLE saldos_credito_conceptos SET (fillfactor = 85, autovacuum_vacuum_scale_factor = 0.05)');
    }

    public function down(): void
    {
        Schema::dropIfExists('saldos_credito_conceptos');
        Schema::dropIfExists('saldos_credito');
    }
};
