<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Créditos (6/6): política de cartera por empresa (producto_crediticio_id NULL) o por producto
 * (gana la del producto). Sin fila se usan los valores por defecto de PoliticaCarteraCredito.
 *
 *  - dias_traspaso_vencida: días vencidos para el traspaso automático a cartera vencida (90).
 *  - uso_saldo_a_favor: aplicar_siguiente_vencimiento (comando programado al vencer cada cuota) |
 *    conservar (solo a solicitud).
 *  - Pago sostenido (CNBV): periodos consecutivos pagados a tiempo y/o porcentaje del capital
 *    (modo todos | cualquiera); regreso_vigente_requiere_pago_sostenido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('politicas_cartera_credito', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('producto_crediticio_id')->nullable()->comment('NULL = política general de la empresa');
            $table->unsignedSmallInteger('dias_traspaso_vencida')->default(90);
            $table->string('uso_saldo_a_favor', 30)->default('conservar');
            $table->boolean('regreso_vigente_requiere_pago_sostenido')->default(true);
            $table->unsignedSmallInteger('pago_sostenido_periodos')->default(3)->comment('0 = no se exige por periodos');
            $table->decimal('pago_sostenido_porcentaje_capital', 20, 12)->default(0)->comment('Fracción del capital base (0.2 = 20 %); 0 = no se exige');
            $table->string('pago_sostenido_modo', 15)->default('todos')->comment('todos | cualquiera (criterios habilitados)');
            $table->foreignId('actualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->foreign(['producto_crediticio_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('productos_crediticios')->restrictOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX politicas_cartera_credito_uq ON politicas_cartera_credito (empresa_id, producto_crediticio_id) NULLS NOT DISTINCT');
        DB::statement("ALTER TABLE politicas_cartera_credito ADD CONSTRAINT politicas_cartera_credito_chk CHECK (
            dias_traspaso_vencida BETWEEN 1 AND 3650
            AND uso_saldo_a_favor IN ('aplicar_siguiente_vencimiento','conservar')
            AND pago_sostenido_modo IN ('todos','cualquiera')
            AND pago_sostenido_porcentaje_capital >= 0 AND pago_sostenido_porcentaje_capital <= 1
            AND pago_sostenido_periodos <= 60
            AND (pago_sostenido_periodos > 0 OR pago_sostenido_porcentaje_capital > 0))");
    }

    public function down(): void
    {
        Schema::dropIfExists('politicas_cartera_credito');
    }
};
