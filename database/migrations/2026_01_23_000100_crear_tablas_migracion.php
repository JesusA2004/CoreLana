<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Migración (dominio Migracion): importador de la cartera viva y catálogos del sistema anterior
 * (Lendus) por lotes. Ver docs/migracion.md.
 *
 *  - lotes_migracion: un archivo (o par de archivos en cartera: saldos + calendario) de un tipo de
 *    fuente. Máquina de estados con historial inmutable; quien autoriza ≠ quien carga (CHECK).
 *    Un mismo archivo (sha256) no se carga dos veces por empresa y tipo salvo que el lote se revierta.
 *  - filas_migracion: staging por fila. `datos` (fila original, puede traer PII) va CIFRADO; `normalizado`
 *    (jsonb) solo lleva valores sin PII (montos como cadena, fechas ISO, códigos). Errores y advertencias
 *    por fila; referencia a la entidad creada.
 *  - mapeos_migracion: valor de catálogo de origen → entidad de CoreLana (sucursal, producto/versión,
 *    frecuencia, usuario, estatus, puesto, cliente).
 *  - conciliaciones_migracion: saldo origen vs CoreLana al corte por crédito y concepto, y totales del lote.
 *  - colocaciones_migracion / pagos_historicos_migracion: datos de REFERENCIA (originación y cobranza
 *    histórica de Lendus) para reportes/KPIs; nunca se re-aplican al libro.
 */
return new class extends Migration
{
    public const ESTADOS = ['cargando', 'cargado', 'validado', 'con_errores', 'simulado', 'autorizado', 'aplicando', 'aplicado', 'revertido'];

    public const TIPOS = ['empleados', 'cartera', 'colocacion', 'cobranza'];

    public function up(): void
    {
        Schema::create('lotes_migracion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo_fuente', 20);
            $table->string('sistema_origen', 30)->default('lendus');
            $table->string('nombre_archivo', 255);
            $table->char('archivo_sha256', 64)->comment('Huella del archivo (o de saldos+calendario en cartera)');
            $table->jsonb('archivos')->comment('Lista de {rol, nombre, sha256, ruta, formato} en el almacenamiento de la empresa');
            $table->date('fecha_corte')->nullable()->comment('Fecha de corte de saldos (obligatoria en cartera)');
            $table->string('estado', 15)->default('cargando');
            $table->string('etapa_en_curso', 15)->nullable()->comment('cargar | validar | simular | aplicar | revertir mientras corre un trabajo');
            $table->unsignedInteger('progreso_procesadas')->default(0);
            $table->unsignedInteger('progreso_total')->default(0);
            $table->unsignedInteger('filas_total')->default(0);
            $table->unsignedInteger('filas_validas')->default(0);
            $table->unsignedInteger('filas_con_error')->default(0);
            $table->unsignedInteger('filas_con_advertencia')->default(0);
            $table->unsignedInteger('filas_aplicadas')->default(0);
            $table->boolean('omitir_errores')->default(false)->comment('true = se simula/aplica sin las filas con error (decisión registrada)');
            $table->boolean('crear_usuarios')->default(false)->comment('Empleados: crear usuario si trae correo');
            $table->jsonb('resumen')->nullable()->comment('Resultado de la simulación / aplicación (totales por concepto, póliza)');
            $table->string('poliza_uuid', 36)->nullable();
            $table->string('error', 1000)->nullable();
            $table->foreignId('iniciado_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('autorizado_en')->nullable();
            $table->timestampTz('simulado_en')->nullable();
            $table->timestampTz('aplicado_en')->nullable();
            $table->foreignId('revertido_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revertido_en')->nullable();
            $table->string('motivo_reversion', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'tipo_fuente', 'estado']);
            $table->index(['empresa_id', 'created_at']);
        });
        $estados = "'".implode("','", self::ESTADOS)."'";
        $tipos = "'".implode("','", self::TIPOS)."'";
        DB::statement("ALTER TABLE lotes_migracion ADD CONSTRAINT lotes_migracion_chk CHECK (
            estado IN ({$estados}) AND tipo_fuente IN ({$tipos})
            AND (etapa_en_curso IS NULL OR etapa_en_curso IN ('cargar','validar','simular','aplicar','revertir'))
            AND (autorizado_por IS NULL OR autorizado_por <> iniciado_por)
            AND (estado NOT IN ('autorizado','aplicando','aplicado') OR autorizado_por IS NOT NULL)
            AND (tipo_fuente <> 'cartera' OR fecha_corte IS NOT NULL)
            AND (estado <> 'revertido' OR revertido_en IS NOT NULL)
            AND jsonb_typeof(archivos) = 'array')");
        DB::statement("CREATE UNIQUE INDEX lotes_migracion_archivo_uq ON lotes_migracion (empresa_id, tipo_fuente, archivo_sha256) WHERE estado <> 'revertido'");

        Schema::create('historial_lotes_migracion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('lote_id');
            $table->string('estado_anterior', 15)->nullable();
            $table->string('estado_nuevo', 15);
            $table->string('motivo', 500)->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('metadatos')->nullable();
            $table->timestampTz('ocurrido_en')->useCurrent();

            $table->index(['empresa_id', 'lote_id', 'ocurrido_en']);
            $table->foreign(['empresa_id', 'lote_id'])->references(['empresa_id', 'id'])->on('lotes_migracion')->restrictOnDelete();
        });
        DB::statement('CREATE TRIGGER historial_lotes_migracion_inmutable BEFORE UPDATE OR DELETE ON historial_lotes_migracion FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');

        Schema::create('filas_migracion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->comment('Origen estable de las entidades creadas (idempotencia)');
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('lote_id');
            $table->string('tipo_registro', 15)->comment('empleado | credito | cuota | colocacion | cobranza');
            $table->unsignedInteger('numero_fila')->comment('Fila del archivo (1 = primera fila de datos tras el encabezado)');
            $table->string('clave', 60)->nullable()->comment('Número de contrato o código de empleado (sin PII)');
            $table->char('clave_persona', 64)->nullable()->comment('Hash de CURP/RFC (HasherPii) para el dedupe; nunca el valor');
            $table->text('datos')->comment('Fila original CIFRADA (encrypted:array)');
            $table->jsonb('normalizado')->default(DB::raw("'{}'::jsonb"))->comment('Valores normalizados sin PII');
            $table->string('estado', 12)->default('pendiente');
            $table->jsonb('errores')->default(DB::raw("'[]'::jsonb"));
            $table->jsonb('advertencias')->default(DB::raw("'[]'::jsonb"));
            $table->string('entidad_tipo', 30)->nullable();
            $table->unsignedBigInteger('entidad_id')->nullable();
            $table->uuid('entidad_uuid')->nullable();
            $table->timestampTz('aplicada_en')->nullable();
            $table->timestampsTz();

            $table->unique(['lote_id', 'tipo_registro', 'numero_fila']);
            $table->index(['empresa_id', 'lote_id', 'tipo_registro', 'clave']);
            $table->index(['empresa_id', 'lote_id', 'estado']);
            $table->index(['empresa_id', 'entidad_tipo', 'entidad_id']);
            $table->foreign(['empresa_id', 'lote_id'])->references(['empresa_id', 'id'])->on('lotes_migracion')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE filas_migracion ADD CONSTRAINT filas_migracion_chk CHECK (
            tipo_registro IN ('empleado','credito','cuota','colocacion','cobranza')
            AND estado IN ('pendiente','valida','con_error','omitida','aplicada','revertida')
            AND jsonb_typeof(errores) = 'array' AND jsonb_typeof(advertencias) = 'array'
            AND (estado <> 'aplicada' OR aplicada_en IS NOT NULL))");

        Schema::create('mapeos_migracion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 15)->comment('sucursal | producto | frecuencia | usuario | estatus | puesto | cliente');
            $table->string('valor_origen', 150)->comment('Valor normalizado (mayúsculas, sin acentos) del sistema de origen');
            $table->unsignedBigInteger('destino_id')->nullable()->comment('Id interno de la entidad destino (sucursal, versión de producto, usuario, puesto, persona)');
            $table->string('destino_valor', 40)->nullable()->comment('Valor destino de catálogos cerrados (frecuencia, estatus)');
            $table->boolean('automatico')->default(false)->comment('true = lo creó el importador (p. ej. cliente → persona)');
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'tipo', 'valor_origen']);
        });
        DB::statement("ALTER TABLE mapeos_migracion ADD CONSTRAINT mapeos_migracion_chk CHECK (
            tipo IN ('sucursal','producto','frecuencia','usuario','estatus','puesto','cliente')
            AND (destino_id IS NOT NULL OR destino_valor IS NOT NULL))");

        Schema::create('conciliaciones_migracion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('lote_id');
            $table->string('etapa', 12)->comment('simulacion | aplicacion | revision');
            $table->unsignedBigInteger('credito_id')->nullable()->comment('Crédito de CoreLana (NULL en la simulación, que no deja créditos)');
            $table->string('numero_contrato', 40)->nullable()->comment('NULL = renglón de totales del lote');
            $table->string('concepto', 30)->comment('Categoría de concepto o «total»');
            $table->decimal('saldo_origen', 24, 2);
            $table->decimal('saldo_corelana', 24, 2);
            $table->decimal('diferencia', 24, 2)->storedAs('saldo_corelana - saldo_origen');
            $table->string('estado', 12)->storedAs("CASE WHEN saldo_corelana = saldo_origen THEN 'cuadra' ELSE 'diferencia' END");
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['empresa_id', 'lote_id', 'etapa', 'numero_contrato']);
            $table->foreign(['empresa_id', 'lote_id'])->references(['empresa_id', 'id'])->on('lotes_migracion')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE conciliaciones_migracion ADD CONSTRAINT conciliaciones_migracion_chk CHECK (etapa IN ('simulacion','aplicacion','revision'))");

        Schema::create('colocaciones_migracion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('lote_id');
            $table->unsignedBigInteger('fila_id');
            $table->string('numero_contrato', 40);
            $table->unsignedBigInteger('credito_id')->nullable()->comment('Crédito de CoreLana con ese contrato, si existe');
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('promotor_usuario_id')->nullable();
            $table->string('producto', 40)->nullable();
            $table->string('origen_credito', 30)->nullable();
            $table->date('fecha_desembolso');
            $table->date('fecha_primer_pago')->nullable();
            $table->date('fecha_vencimiento')->nullable();
            $table->unsignedSmallInteger('numero_pagos')->nullable();
            $table->string('periodicidad', 20)->nullable();
            $table->decimal('tasa_anual', 20, 12)->nullable();
            $table->decimal('monto_desembolsado', 24, 2);
            $table->decimal('desembolsado_neto', 24, 2)->nullable()->comment('«$ Desembolsado» (efectivo entregado)');
            $table->decimal('interes', 24, 2)->default(0);
            $table->decimal('impuesto', 24, 2)->default(0);
            $table->decimal('adeudo_total', 24, 2)->default(0);
            $table->decimal('garantia', 24, 2)->default(0);
            $table->decimal('seguro', 24, 2)->default(0);
            $table->decimal('apertura', 24, 2)->default(0);
            $table->decimal('descuento_refinanciamiento', 24, 2)->default(0);
            $table->decimal('descuento_subproductos', 24, 2)->default(0);
            $table->decimal('descuento_personalizado', 24, 2)->default(0);
            $table->string('metodo_desembolso', 40)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['empresa_id', 'lote_id', 'fila_id']);
            $table->index(['empresa_id', 'numero_contrato']);
            $table->index(['empresa_id', 'fecha_desembolso']);
            $table->index(['empresa_id', 'credito_id']);
            $table->foreign(['empresa_id', 'lote_id'])->references(['empresa_id', 'id'])->on('lotes_migracion')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });

        Schema::create('pagos_historicos_migracion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('lote_id');
            $table->unsignedBigInteger('fila_id');
            $table->string('numero_contrato', 40);
            $table->unsignedBigInteger('credito_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('gestor_usuario_id')->nullable()->comment('Promotor/gestor de Lendus mapeado (KPI histórico)');
            $table->date('fecha_transaccion');
            $table->date('fecha_cuota')->nullable();
            $table->unsignedSmallInteger('numero_cuota')->nullable();
            $table->string('operacion', 80)->nullable();
            $table->string('concepto', 80)->nullable();
            $table->string('transaccion', 20)->comment('PAGO | DESCUENTO | CONDONACION | ...');
            $table->decimal('capital', 24, 2)->default(0);
            $table->decimal('interes', 24, 2)->default(0);
            $table->decimal('impuesto', 24, 2)->default(0);
            $table->decimal('cargos_inicio', 24, 2)->default(0);
            $table->decimal('cargos_calendario', 24, 2)->default(0);
            $table->decimal('cargos_vencimiento', 24, 2)->default(0);
            $table->decimal('cargos_evento', 24, 2)->default(0);
            $table->decimal('pago_adelantado', 24, 2)->default(0);
            $table->decimal('excedente', 24, 2)->default(0);
            $table->decimal('total', 24, 2);
            $table->integer('dias_atraso')->nullable();
            $table->integer('dias_vencidos_pago')->nullable();
            $table->string('estatus_pago', 30)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['empresa_id', 'lote_id', 'fila_id']);
            $table->index(['empresa_id', 'fecha_transaccion']);
            $table->index(['empresa_id', 'credito_id', 'fecha_transaccion']);
            $table->index(['empresa_id', 'gestor_usuario_id', 'fecha_transaccion']);
            $table->foreign(['empresa_id', 'lote_id'])->references(['empresa_id', 'id'])->on('lotes_migracion')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos_historicos_migracion');
        Schema::dropIfExists('colocaciones_migracion');
        Schema::dropIfExists('conciliaciones_migracion');
        Schema::dropIfExists('mapeos_migracion');
        Schema::dropIfExists('filas_migracion');
        Schema::dropIfExists('historial_lotes_migracion');
        Schema::dropIfExists('lotes_migracion');
    }
};
