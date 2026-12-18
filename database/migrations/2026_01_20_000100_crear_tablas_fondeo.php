<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Fondeo — fuentes de fondeo de la cartera (fondeadores/fondos) y su pasivo.
 *
 * NO confundir con `fondeos` de Tesorería (traslado de efectivo a sucursales/cajas).
 *
 *  - fuentes_fondeo: quién fondea la cartera (capital propio, línea bancaria, inversionista,
 *    programa gubernamental, fideicomiso) con sus condiciones (tasa pasiva, comisiones, garantías,
 *    aforo / porcentaje de cartera elegible) y criterios de elegibilidad de créditos (columnas
 *    tipadas + tablas hijas productos_elegibles_fondeo / sucursales_elegibles_fondeo).
 *  - lineas_fondeo: monto autorizado, dispuesto, amortizado; disponible DERIVADO (columna generada)
 *    y nunca negativo (CHECK).
 *  - disposiciones_fondeo + cuotas_pasivo_fondeo: cada disposición (drawdown) con su calendario de
 *    amortización del pasivo (generado con el Motor financiero).
 *  - pagos_pasivo y devengos_interes_pasivo: INMUTABLES (corelana_prohibir_modificacion).
 *  - asignaciones_cartera_fondeo: qué créditos están asignados/pignorados a qué fuente.
 *    `credito_id` con FK compuesta (empresa_id, credito_id) → creditos (2026_01_09_*, anterior):
 *    un crédito de otra empresa o inexistente nunca puede asignarse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fuentes_fondeo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40);
            $table->string('nombre', 200);
            $table->string('tipo', 30)->comment('capital_propio | linea_bancaria | inversionista | programa_gubernamental | fideicomiso | otro');
            $table->string('estado', 15)->default('activa')->comment('activa | suspendida | cerrada');
            $table->char('moneda', 3)->default('MXN');
            $table->foreignId('persona_id')->nullable()->constrained('personas')->restrictOnDelete()
                ->comment('Persona (moral/física) fondeadora, si está registrada en Personas');
            $table->string('tipo_tasa', 10)->default('fija')->comment('fija | variable');
            $table->decimal('tasa_pasiva_anual', 20, 12)->nullable()->comment('Fracción anual (0.11 = 11 %); en variable: sobretasa');
            $table->string('tasa_referencia', 30)->nullable()->comment('TIIE28, TIIE_FONDEO… (solo variable)');
            $table->string('convencion_dias', 12)->default('real_360');
            $table->decimal('comision_apertura', 20, 12)->default(0)->comment('Fracción sobre el monto autorizado de la línea');
            $table->decimal('comision_disposicion', 20, 12)->default(0)->comment('Fracción sobre cada disposición');
            $table->decimal('comision_no_disposicion', 20, 12)->default(0)->comment('Fracción anual sobre lo no dispuesto');
            $table->string('garantia_requerida', 20)->default('ninguna')->comment('ninguna | cartera_cedida | liquida | prendaria | hipotecaria | mixta');
            $table->decimal('porcentaje_garantia_liquida', 20, 12)->nullable();
            $table->decimal('aforo', 20, 12)->nullable()->comment('Cartera cedida requerida por peso dispuesto (1.25 = 125 %)');
            $table->decimal('porcentaje_cartera_elegible', 20, 12)->nullable()->comment('Tope de la cartera total de la empresa asignable a esta fuente (0.40 = 40 %)');
            $table->decimal('limite_exposicion', 24, 2)->nullable()->comment('Saldo máximo de cartera asignada a la fuente');
            $table->decimal('monto_minimo_credito', 24, 2)->nullable()->comment('Criterio de elegibilidad: monto mínimo del crédito');
            $table->decimal('monto_maximo_credito', 24, 2)->nullable()->comment('Criterio de elegibilidad: monto máximo del crédito');
            $table->unsignedSmallInteger('plazo_maximo_dias')->nullable()->comment('Criterio de elegibilidad: plazo máximo del crédito');
            $table->unsignedSmallInteger('prioridad')->default(100)->comment('Menor = se propone primero');
            $table->string('observaciones', 1000)->nullable();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado', 'prioridad']);
        });
        DB::statement("ALTER TABLE fuentes_fondeo ADD CONSTRAINT fuentes_fondeo_tipo_chk CHECK (tipo IN ('capital_propio','linea_bancaria','inversionista','programa_gubernamental','fideicomiso','otro'))");
        DB::statement("ALTER TABLE fuentes_fondeo ADD CONSTRAINT fuentes_fondeo_estado_chk CHECK (estado IN ('activa','suspendida','cerrada'))");
        DB::statement("ALTER TABLE fuentes_fondeo ADD CONSTRAINT fuentes_fondeo_tipo_tasa_chk CHECK (tipo_tasa IN ('fija','variable') AND (tipo_tasa = 'fija' OR tasa_referencia IS NOT NULL))");
        DB::statement("ALTER TABLE fuentes_fondeo ADD CONSTRAINT fuentes_fondeo_convencion_chk CHECK (convencion_dias IN ('real_360','real_365','30_360'))");
        DB::statement("ALTER TABLE fuentes_fondeo ADD CONSTRAINT fuentes_fondeo_garantia_chk CHECK (garantia_requerida IN ('ninguna','cartera_cedida','liquida','prendaria','hipotecaria','mixta'))");
        DB::statement('ALTER TABLE fuentes_fondeo ADD CONSTRAINT fuentes_fondeo_tasas_chk CHECK (coalesce(tasa_pasiva_anual,0) >= 0 AND comision_apertura >= 0 AND comision_disposicion >= 0 AND comision_no_disposicion >= 0
            AND coalesce(porcentaje_garantia_liquida,0) BETWEEN 0 AND 1 AND coalesce(aforo,0) >= 0 AND coalesce(porcentaje_cartera_elegible,0) BETWEEN 0 AND 1)');
        DB::statement('ALTER TABLE fuentes_fondeo ADD CONSTRAINT fuentes_fondeo_montos_chk CHECK (coalesce(limite_exposicion,0) >= 0 AND coalesce(monto_minimo_credito,0) >= 0
            AND (monto_maximo_credito IS NULL OR monto_maximo_credito >= coalesce(monto_minimo_credito,0)))');

        Schema::create('productos_elegibles_fondeo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('fuente_fondeo_id');
            $table->foreignId('producto_crediticio_id')->constrained('productos_crediticios')->restrictOnDelete();
            $table->timestampsTz();

            $table->unique(['fuente_fondeo_id', 'producto_crediticio_id']);
            $table->index(['empresa_id', 'producto_crediticio_id']);
            $table->foreign(['empresa_id', 'fuente_fondeo_id'])->references(['empresa_id', 'id'])->on('fuentes_fondeo')->cascadeOnDelete();
        });

        Schema::create('sucursales_elegibles_fondeo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('fuente_fondeo_id');
            $table->unsignedBigInteger('sucursal_id');
            $table->timestampsTz();

            $table->unique(['fuente_fondeo_id', 'sucursal_id']);
            $table->index(['empresa_id', 'sucursal_id']);
            $table->foreign(['empresa_id', 'fuente_fondeo_id'])->references(['empresa_id', 'id'])->on('fuentes_fondeo')->cascadeOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });

        Schema::create('lineas_fondeo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('fuente_fondeo_id');
            $table->string('folio', 40);
            $table->string('contrato', 80)->nullable()->comment('Número de contrato con el fondeador');
            $table->char('moneda', 3)->default('MXN');
            $table->boolean('revolvente')->default(false)->comment('Si lo amortizado vuelve a estar disponible');
            $table->decimal('monto_autorizado', 24, 2);
            $table->decimal('monto_dispuesto', 24, 2)->default(0)->comment('Acumulado de disposiciones');
            $table->decimal('monto_amortizado', 24, 2)->default(0)->comment('Acumulado de capital pagado');
            $table->decimal('tasa_anual', 20, 12)->nullable()->comment('Tasa pactada de la línea; NULL = la de la fuente');
            $table->date('vigente_desde');
            $table->date('vigente_hasta');
            $table->string('estado', 15)->default('activa')->comment('activa | suspendida | cancelada');
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'fuente_fondeo_id', 'estado']);
            $table->foreign(['empresa_id', 'fuente_fondeo_id'])->references(['empresa_id', 'id'])->on('fuentes_fondeo')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE lineas_fondeo ADD COLUMN monto_disponible NUMERIC(24,2) GENERATED ALWAYS AS
            (monto_autorizado - monto_dispuesto + CASE WHEN revolvente THEN monto_amortizado ELSE 0 END) STORED');
        DB::statement("ALTER TABLE lineas_fondeo ADD CONSTRAINT lineas_fondeo_estado_chk CHECK (estado IN ('activa','suspendida','cancelada'))");
        DB::statement('ALTER TABLE lineas_fondeo ADD CONSTRAINT lineas_fondeo_montos_chk CHECK (monto_autorizado > 0 AND monto_dispuesto >= 0 AND monto_amortizado >= 0 AND monto_amortizado <= monto_dispuesto)');
        DB::statement('ALTER TABLE lineas_fondeo ADD CONSTRAINT lineas_fondeo_disponible_chk CHECK (monto_autorizado - monto_dispuesto + CASE WHEN revolvente THEN monto_amortizado ELSE 0 END >= 0)');
        DB::statement('ALTER TABLE lineas_fondeo ADD CONSTRAINT lineas_fondeo_vigencia_chk CHECK (vigente_hasta >= vigente_desde)');
        DB::statement('ALTER TABLE lineas_fondeo ADD CONSTRAINT lineas_fondeo_tasa_chk CHECK (coalesce(tasa_anual,0) >= 0)');

        Schema::create('disposiciones_fondeo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('linea_fondeo_id');
            $table->unsignedBigInteger('fuente_fondeo_id');
            $table->string('folio', 40);
            $table->date('fecha_disposicion')->comment('fecha_valor del pasivo');
            $table->decimal('monto', 24, 2);
            $table->decimal('comision', 24, 2)->default(0);
            $table->decimal('tasa_anual', 20, 12);
            $table->string('metodo_amortizacion', 20);
            $table->string('frecuencia', 12);
            $table->unsignedSmallInteger('plazo');
            $table->string('convencion_dias', 12);
            $table->date('fecha_primer_pago')->nullable();
            $table->decimal('saldo_capital', 24, 2);
            $table->decimal('interes_devengado', 24, 2)->default(0)->comment('Acumulado devengado (gasto financiero reconocido)');
            $table->decimal('interes_pagado', 24, 2)->default(0);
            $table->date('devengado_hasta')->nullable()->comment('Último día devengado (inclusive)');
            $table->string('estado', 12)->default('vigente')->comment('vigente | liquidada');
            $table->unsignedBigInteger('cuenta_bancaria_id')->nullable()->comment('Cuenta donde se recibió (Tesorería)');
            $table->string('cuenta_contable_banco', 40)->nullable();
            $table->string('referencia', 120)->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('registrado_en')->useCurrent();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'linea_fondeo_id', 'estado']);
            $table->index(['empresa_id', 'fuente_fondeo_id', 'estado']);
            $table->foreign(['empresa_id', 'linea_fondeo_id'])->references(['empresa_id', 'id'])->on('lineas_fondeo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'fuente_fondeo_id'])->references(['empresa_id', 'id'])->on('fuentes_fondeo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cuenta_bancaria_id'])->references(['empresa_id', 'id'])->on('cuentas_bancarias')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE disposiciones_fondeo ADD CONSTRAINT disposiciones_fondeo_estado_chk CHECK (estado IN ('vigente','liquidada'))");
        DB::statement("ALTER TABLE disposiciones_fondeo ADD CONSTRAINT disposiciones_fondeo_metodo_chk CHECK (metodo_amortizacion IN ('cuota_nivelada','capital_constante','interes_global','al_vencimiento'))");
        DB::statement('ALTER TABLE disposiciones_fondeo ADD CONSTRAINT disposiciones_fondeo_montos_chk CHECK (monto > 0 AND comision >= 0 AND tasa_anual >= 0 AND plazo > 0
            AND saldo_capital >= 0 AND saldo_capital <= monto AND interes_devengado >= 0 AND interes_pagado >= 0)');
        DB::statement("ALTER TABLE disposiciones_fondeo ADD CONSTRAINT disposiciones_fondeo_liquidada_chk CHECK ((estado = 'liquidada') = (saldo_capital = 0))");

        Schema::create('cuotas_pasivo_fondeo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('disposicion_fondeo_id');
            $table->unsignedSmallInteger('numero');
            $table->date('fecha_inicio');
            $table->date('fecha_vencimiento');
            $table->unsignedSmallInteger('dias');
            $table->decimal('saldo_inicial', 24, 2);
            $table->decimal('capital', 24, 2);
            $table->decimal('interes', 24, 2);
            $table->decimal('total', 24, 2);
            $table->decimal('saldo_final', 24, 2);
            $table->decimal('capital_pagado', 24, 2)->default(0);
            $table->decimal('interes_pagado', 24, 2)->default(0);
            $table->string('estado', 10)->default('pendiente')->comment('pendiente | parcial | pagada');
            $table->timestampsTz();

            $table->unique(['disposicion_fondeo_id', 'numero']);
            $table->index(['empresa_id', 'fecha_vencimiento', 'estado']);
            $table->foreign(['empresa_id', 'disposicion_fondeo_id'])->references(['empresa_id', 'id'])->on('disposiciones_fondeo')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE cuotas_pasivo_fondeo ADD CONSTRAINT cuotas_pasivo_estado_chk CHECK (estado IN ('pendiente','parcial','pagada'))");
        DB::statement('ALTER TABLE cuotas_pasivo_fondeo ADD CONSTRAINT cuotas_pasivo_montos_chk CHECK (capital >= 0 AND interes >= 0 AND total = capital + interes
            AND saldo_final = saldo_inicial - capital AND capital_pagado BETWEEN 0 AND capital AND interes_pagado BETWEEN 0 AND interes)');

        Schema::create('pagos_pasivo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('disposicion_fondeo_id');
            $table->unsignedBigInteger('linea_fondeo_id');
            $table->unsignedBigInteger('fuente_fondeo_id');
            $table->string('folio', 40);
            $table->date('fecha_pago')->comment('fecha_valor');
            $table->decimal('monto_total', 24, 2);
            $table->decimal('capital', 24, 2);
            $table->decimal('interes', 24, 2)->comment('Interés total pagado');
            $table->decimal('interes_devengado_aplicado', 24, 2)->comment('Parte del interés que ya estaba devengada (pasivo)');
            $table->decimal('comision', 24, 2)->default(0);
            $table->unsignedBigInteger('cuenta_bancaria_id')->nullable();
            $table->string('cuenta_contable_banco', 40)->nullable();
            $table->string('referencia', 120)->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('registrado_en')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['empresa_id', 'folio']);
            $table->index(['empresa_id', 'disposicion_fondeo_id', 'fecha_pago']);
            $table->index(['empresa_id', 'fuente_fondeo_id', 'fecha_pago']);
            $table->foreign(['empresa_id', 'disposicion_fondeo_id'])->references(['empresa_id', 'id'])->on('disposiciones_fondeo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'linea_fondeo_id'])->references(['empresa_id', 'id'])->on('lineas_fondeo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'fuente_fondeo_id'])->references(['empresa_id', 'id'])->on('fuentes_fondeo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cuenta_bancaria_id'])->references(['empresa_id', 'id'])->on('cuentas_bancarias')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE pagos_pasivo ADD CONSTRAINT pagos_pasivo_montos_chk CHECK (capital >= 0 AND interes >= 0 AND comision >= 0 AND monto_total > 0
            AND monto_total = capital + interes + comision AND interes_devengado_aplicado BETWEEN 0 AND interes)');
        DB::statement('CREATE TRIGGER pagos_pasivo_inmutable BEFORE UPDATE OR DELETE ON pagos_pasivo FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');

        Schema::create('devengos_interes_pasivo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('disposicion_fondeo_id');
            $table->date('fecha_desde');
            $table->date('fecha_hasta')->comment('Inclusive; fecha_valor del devengo');
            $table->unsignedSmallInteger('dias');
            $table->decimal('saldo_base', 24, 2);
            $table->decimal('tasa_anual', 20, 12);
            $table->decimal('monto', 24, 2);
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('registrado_en')->useCurrent();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['disposicion_fondeo_id', 'fecha_hasta']);
            $table->index(['empresa_id', 'fecha_hasta']);
            $table->foreign(['empresa_id', 'disposicion_fondeo_id'])->references(['empresa_id', 'id'])->on('disposiciones_fondeo')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE devengos_interes_pasivo ADD CONSTRAINT devengos_pasivo_chk CHECK (fecha_hasta >= fecha_desde AND dias > 0 AND monto >= 0 AND saldo_base >= 0)');
        DB::statement('CREATE TRIGGER devengos_interes_pasivo_inmutable BEFORE UPDATE OR DELETE ON devengos_interes_pasivo FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');

        Schema::create('asignaciones_cartera_fondeo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('fuente_fondeo_id');
            $table->unsignedBigInteger('linea_fondeo_id')->nullable();
            $table->unsignedBigInteger('credito_id')->comment('Crédito asignado (FK compuesta por empresa a creditos)');
            $table->string('tipo', 12)->default('asignado')->comment('asignado (fondeado) | garantia (pignorado/cedido en garantía)');
            $table->unsignedBigInteger('producto_crediticio_id')->nullable()->comment('Instantánea para concentración');
            $table->unsignedBigInteger('sucursal_id')->nullable()->comment('Instantánea para concentración');
            $table->unsignedBigInteger('cliente_id')->nullable()->comment('Instantánea para concentración por acreditado');
            $table->decimal('monto_asignado', 24, 2)->comment('Saldo del crédito al asignarse');
            $table->date('fecha_asignacion');
            $table->date('fecha_liberacion')->nullable();
            $table->string('motivo_liberacion', 300)->nullable();
            $table->string('estado', 10)->default('activa')->comment('activa | liberada');
            $table->foreignId('asignado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('liberado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'fuente_fondeo_id', 'estado']);
            $table->index(['empresa_id', 'credito_id']);
            $table->foreign(['empresa_id', 'fuente_fondeo_id'])->references(['empresa_id', 'id'])->on('fuentes_fondeo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'linea_fondeo_id'])->references(['empresa_id', 'id'])->on('lineas_fondeo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE asignaciones_cartera_fondeo ADD CONSTRAINT asignaciones_fondeo_tipo_chk CHECK (tipo IN ('asignado','garantia'))");
        DB::statement("ALTER TABLE asignaciones_cartera_fondeo ADD CONSTRAINT asignaciones_fondeo_estado_chk CHECK (estado IN ('activa','liberada') AND (estado = 'liberada') = (fecha_liberacion IS NOT NULL))");
        DB::statement('ALTER TABLE asignaciones_cartera_fondeo ADD CONSTRAINT asignaciones_fondeo_monto_chk CHECK (monto_asignado > 0)');
        // Un crédito está asignado a lo más a UNA fuente a la vez.
        DB::statement("CREATE UNIQUE INDEX asignaciones_fondeo_credito_activa ON asignaciones_cartera_fondeo (empresa_id, credito_id) WHERE estado = 'activa'");

        // FK hacia atrás (patrón acordado): Originación (2026_01_08) y Créditos (2026_01_09) guardan la fuente
        // de fondeo antes de que exista esta tabla; la restricción la agrega el dominio referenciado.
        // Compuesta por empresa: una fuente de otra empresa nunca puede asignarse.
        DB::statement('ALTER TABLE solicitudes_credito ADD CONSTRAINT solicitudes_credito_fuente_fondeo_fk
            FOREIGN KEY (empresa_id, fuente_fondeo_id) REFERENCES fuentes_fondeo (empresa_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE condiciones_aprobadas ADD CONSTRAINT condiciones_aprobadas_fuente_fondeo_fk
            FOREIGN KEY (empresa_id, fuente_fondeo_id) REFERENCES fuentes_fondeo (empresa_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE creditos ADD CONSTRAINT creditos_fuente_fondeo_fk
            FOREIGN KEY (empresa_id, fuente_fondeo_id) REFERENCES fuentes_fondeo (empresa_id, id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE IF EXISTS solicitudes_credito DROP CONSTRAINT IF EXISTS solicitudes_credito_fuente_fondeo_fk');
        DB::statement('ALTER TABLE IF EXISTS condiciones_aprobadas DROP CONSTRAINT IF EXISTS condiciones_aprobadas_fuente_fondeo_fk');
        DB::statement('ALTER TABLE IF EXISTS creditos DROP CONSTRAINT IF EXISTS creditos_fuente_fondeo_fk');
        Schema::dropIfExists('asignaciones_cartera_fondeo');
        Schema::dropIfExists('devengos_interes_pasivo');
        Schema::dropIfExists('pagos_pasivo');
        Schema::dropIfExists('cuotas_pasivo_fondeo');
        Schema::dropIfExists('disposiciones_fondeo');
        Schema::dropIfExists('lineas_fondeo');
        Schema::dropIfExists('sucursales_elegibles_fondeo');
        Schema::dropIfExists('productos_elegibles_fondeo');
        Schema::dropIfExists('fuentes_fondeo');
    }
};
