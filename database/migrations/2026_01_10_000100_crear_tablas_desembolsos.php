<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Desembolsos (docs/desembolsos.md).
 *
 *  - solicitudes_desembolso: una por crédito (índice único parcial sobre las no canceladas). Máquina de
 *    estados reforzada por trigger: pendiente → autorizada → en_proceso → ejecutada | fallida → reintentada …,
 *    cancelada. CHECK neto = monto − Σ descuentos ≥ 0; la suma de descuentos se verifica con un trigger de
 *    restricción DIFERIDO (al COMMIT). Beneficiario SPEI: CLABE cifrada + hash HMAC + últimos 4.
 *  - descuentos_desembolso: desglose (comisión, seguro, cargo inicial, liquidación de crédito anterior,
 *    garantía líquida, otros) con su concepto y cuenta contable; editables solo en `pendiente`.
 *  - historial_estado_solicitud_desembolso, autorizaciones_desembolso, liquidaciones_desembolso: INMUTABLES.
 *  - desembolsos: registro de la ejecución, INMUTABLE (solo admite asignar corte_id una vez, ADR 0005),
 *    descuentos desglosados para la exportación de Colocación (Lendus B.1) con CHECK de cuadre.
 *  - intentos_desembolso: cada envío SPEI / layout / documento con resumen de solicitud y respuesta (sin secretos).
 *  - lotes_dispersion: layouts bancarios exportados (archivo con hash).
 *  - conciliaciones_desembolso: enlace con la conciliación bancaria de Tesorería (se desactiva, nunca se borra).
 *  - recepciones_desembolso_campo: entregas de efectivo en campo (ADR 0006: se persisten ANTES de validar).
 *
 * cajas / sesiones_caja (2026_01_11), cortes (2026_01_17) y fuentes de fondeo (2026_01_20) son posteriores:
 * sus ids se guardan sin FK física.
 */
return new class extends Migration
{
    private const ESTADOS = "'pendiente','autorizada','en_proceso','ejecutada','fallida','reintentada','cancelada'";

    private const METODOS = "'efectivo_caja','transferencia_spei','cheque','orden_pago_corresponsal'";

    private const INMUTABLES = ['historial_estado_solicitud_desembolso', 'autorizaciones_desembolso', 'liquidaciones_desembolso', 'lotes_dispersion'];

    public function up(): void
    {
        Schema::create('solicitudes_desembolso', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 30);
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->unsignedBigInteger('credito_id');
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete()->comment('Beneficiario (titular del crédito)');
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->unsignedBigInteger('sucursal_id');
            $table->unsignedBigInteger('nodo_id')->nullable();
            $table->string('origen', 10)->comment('evento (originación) | manual');
            $table->string('origen_credito', 20)->comment('nuevo, renovacion, reestructura, refinanciamiento, unificacion');
            $table->char('moneda', 3)->default('MXN');
            $table->decimal('monto_credito', 24, 2)->comment('«Monto desembolsado» Lendus');
            $table->decimal('total_descuentos', 24, 2)->default(0);
            $table->decimal('neto_a_entregar', 24, 2)->comment('«$ Desembolsado» = monto − Σ descuentos');
            $table->string('metodo', 30)->default('efectivo_caja');
            $table->string('beneficiario_nombre', 250);
            $table->text('beneficiario_clabe_cifrada')->nullable();
            $table->char('beneficiario_clabe_hash', 64)->nullable();
            $table->char('beneficiario_clabe_ultimos4', 4)->nullable();
            $table->char('beneficiario_banco_clave', 3)->nullable()->comment('Clave Banxico (primeros 3 dígitos de la CLABE)');
            $table->foreignId('cuenta_bancaria_id')->nullable()->constrained('cuentas_bancarias')->restrictOnDelete()->comment('Cuenta de la empresa que dispersa (SPEI, cheque, orden de pago)');
            $table->string('referencia', 40)->nullable()->comment('Concepto / referencia bancaria de la dispersión');
            $table->date('fecha_programada');
            $table->string('estado', 15)->default('pendiente');
            $table->unsignedSmallInteger('aprobaciones_requeridas')->default(1);
            $table->unsignedSmallInteger('ronda_autorizacion')->default(1)->comment('Se incrementa al volver a pendiente (recotización): exige autorizar de nuevo');
            $table->foreignId('solicitada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('autorizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('autorizada_en')->nullable();
            $table->string('motivo_cancelacion', 500)->nullable();
            $table->jsonb('observaciones')->default(DB::raw("'[]'::jsonb"))->comment('list<{codigo, mensaje, en}> sin PII');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado', 'fecha_programada']);
            $table->index(['empresa_id', 'sucursal_id', 'estado']);
            $table->index(['empresa_id', 'metodo', 'estado']);
            $table->index(['empresa_id', 'beneficiario_clabe_hash']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX solicitudes_desembolso_credito_vivo_uq ON solicitudes_desembolso (empresa_id, credito_id) WHERE estado <> \'cancelada\'');
        DB::statement('ALTER TABLE solicitudes_desembolso ADD CONSTRAINT solicitudes_desembolso_estado_chk CHECK (estado IN ('.self::ESTADOS.'))');
        DB::statement('ALTER TABLE solicitudes_desembolso ADD CONSTRAINT solicitudes_desembolso_metodo_chk CHECK (metodo IN ('.self::METODOS.'))');
        DB::statement("ALTER TABLE solicitudes_desembolso ADD CONSTRAINT solicitudes_desembolso_origen_chk CHECK (origen IN ('evento','manual'))");
        DB::statement('ALTER TABLE solicitudes_desembolso ADD CONSTRAINT solicitudes_desembolso_montos_chk CHECK (monto_credito > 0 AND total_descuentos >= 0 AND neto_a_entregar >= 0 AND neto_a_entregar = monto_credito - total_descuentos)');
        DB::statement("ALTER TABLE solicitudes_desembolso ADD CONSTRAINT solicitudes_desembolso_spei_chk CHECK (metodo <> 'transferencia_spei' OR (beneficiario_clabe_hash IS NOT NULL AND beneficiario_clabe_cifrada IS NOT NULL AND beneficiario_clabe_ultimos4 ~ '^[0-9]{4}$'))");
        DB::statement("ALTER TABLE solicitudes_desembolso ADD CONSTRAINT solicitudes_desembolso_autorizacion_chk CHECK (estado IN ('pendiente','cancelada') OR autorizada_por IS NOT NULL)");
        DB::statement('ALTER TABLE solicitudes_desembolso ADD CONSTRAINT solicitudes_desembolso_aprobaciones_chk CHECK (aprobaciones_requeridas BETWEEN 1 AND 3)');

        Schema::create('descuentos_desembolso', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_desembolso_id');
            $table->string('tipo', 25)->comment('comision, seguro, cargo_inicial, liquidacion_credito, garantia_liquida, otro');
            $table->string('codigo', 60)->comment('Clave del concepto de producto o código del descuento');
            $table->string('descripcion', 250);
            $table->decimal('monto', 24, 2)->comment('Importe sin IVA');
            $table->decimal('iva', 24, 2)->default(0);
            $table->decimal('total', 24, 2)->storedAs('monto + iva');
            $table->string('categoria_lendus', 20)->comment('apertura, seguro, subproductos, refinanciamiento, garantia, otros');
            $table->string('concepto_contable', 40)->comment('Concepto del evento desembolso.ejecutado');
            $table->string('concepto_contable_iva', 40)->nullable();
            $table->string('cuenta_contable', 60)->comment('Código de la cuenta de abono');
            $table->unsignedBigInteger('credito_liquidado_id')->nullable()->comment('Crédito anterior que se liquida (renovación/refinanciamiento)');
            $table->date('fecha_cotizacion')->nullable();
            $table->string('origen', 15)->comment('producto | manual | renovacion | reestructura (liquidación informada por Reestructuras)');
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['solicitud_desembolso_id', 'codigo']);
            $table->index(['empresa_id', 'credito_liquidado_id']);
            $table->foreign(['empresa_id', 'solicitud_desembolso_id'])->references(['empresa_id', 'id'])->on('solicitudes_desembolso')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_liquidado_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE descuentos_desembolso ADD CONSTRAINT descuentos_desembolso_tipo_chk CHECK (tipo IN ('comision','seguro','cargo_inicial','liquidacion_credito','garantia_liquida','otro'))");
        DB::statement("ALTER TABLE descuentos_desembolso ADD CONSTRAINT descuentos_desembolso_categoria_chk CHECK (categoria_lendus IN ('apertura','seguro','subproductos','refinanciamiento','garantia','otros'))");
        DB::statement("ALTER TABLE descuentos_desembolso ADD CONSTRAINT descuentos_desembolso_origen_chk CHECK (origen IN ('producto','manual','renovacion','reestructura'))");
        DB::statement('ALTER TABLE descuentos_desembolso ADD CONSTRAINT descuentos_desembolso_montos_chk CHECK (monto > 0 AND iva >= 0)');
        DB::statement("ALTER TABLE descuentos_desembolso ADD CONSTRAINT descuentos_desembolso_liquidacion_chk CHECK ((tipo = 'liquidacion_credito') = (credito_liquidado_id IS NOT NULL) AND (tipo <> 'liquidacion_credito' OR (iva = 0 AND fecha_cotizacion IS NOT NULL)))");
        DB::statement('ALTER TABLE descuentos_desembolso ADD CONSTRAINT descuentos_desembolso_iva_chk CHECK (iva = 0 OR concepto_contable_iva IS NOT NULL)');

        Schema::create('historial_estado_solicitud_desembolso', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_desembolso_id');
            $table->string('evento', 25)->default('transicion')->comment('transicion | rechazo_bloqueo | observacion | autorizacion_parcial');
            $table->string('estado_anterior', 15)->nullable();
            $table->string('estado_nuevo', 15);
            $table->string('motivo', 500)->nullable();
            $table->jsonb('datos')->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['empresa_id', 'solicitud_desembolso_id']);
            $table->foreign(['empresa_id', 'solicitud_desembolso_id'])->references(['empresa_id', 'id'])->on('solicitudes_desembolso')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE historial_estado_solicitud_desembolso ADD CONSTRAINT historial_desembolso_evento_chk CHECK (evento IN ('transicion','rechazo_bloqueo','observacion','autorizacion_parcial'))");

        Schema::create('autorizaciones_desembolso', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_desembolso_id');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->unsignedSmallInteger('ronda')->default(1);
            $table->unsignedSmallInteger('nivel');
            $table->decimal('monto', 24, 2);
            $table->string('comentario', 500)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['solicitud_desembolso_id', 'ronda', 'usuario_id']);
            $table->unique(['solicitud_desembolso_id', 'ronda', 'nivel']);
            $table->foreign(['empresa_id', 'solicitud_desembolso_id'])->references(['empresa_id', 'id'])->on('solicitudes_desembolso')->restrictOnDelete();
        });

        Schema::create('desembolsos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 30);
            $table->unsignedBigInteger('solicitud_desembolso_id');
            $table->unsignedBigInteger('credito_id');
            $table->unsignedBigInteger('sucursal_id');
            $table->string('metodo', 30);
            $table->string('canal', 15)->comment('sucursal | campo | spei | layout | documento');
            $table->char('moneda', 3)->default('MXN');
            $table->decimal('monto_credito', 24, 2);
            $table->decimal('descuento_apertura', 24, 2)->default(0);
            $table->decimal('descuento_seguro', 24, 2)->default(0);
            $table->decimal('descuento_subproductos', 24, 2)->default(0);
            $table->decimal('descuento_refinanciamiento', 24, 2)->default(0);
            $table->decimal('descuento_garantia_liquida', 24, 2)->default(0);
            $table->decimal('descuento_otros', 24, 2)->default(0);
            $table->decimal('total_descuentos', 24, 2);
            $table->decimal('monto_neto_entregado', 24, 2);
            $table->date('fecha_valor')->comment('Fecha de dispersión / entrega (negocio, zona de la empresa)');
            $table->timestampTz('dispersado_en');
            $table->timestampTz('registrado_en')->useCurrent();
            $table->unsignedBigInteger('corte_id')->nullable()->comment('Corte de cartera en que se reporta (ADR 0005); FK a cortes en 2026_01_17_000200');
            $table->string('referencia_bancaria', 60)->nullable();
            $table->string('clave_rastreo', 40)->nullable();
            $table->foreignId('cuenta_bancaria_id')->nullable()->constrained('cuentas_bancarias')->restrictOnDelete();
            $table->unsignedBigInteger('caja_id')->nullable()->comment('Sin FK: cajas (2026_01_11) es posterior');
            $table->unsignedBigInteger('sesion_caja_id')->nullable();
            $table->uuid('movimiento_caja_uuid')->nullable();
            $table->unsignedBigInteger('intento_desembolso_id')->nullable();
            $table->foreignId('operado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('ruta_id')->nullable()->comment('KPI: ruta (sin FK)');
            $table->unsignedBigInteger('cobertura_id')->nullable()->comment('KPI: cobertura de gestor volante (sin FK)');
            $table->uuid('uuid_operacion_campo')->nullable()->comment('Operación offline del gestor (ADR 0006)');
            $table->string('cuenta_medio_pago', 60)->nullable()->comment('Cuenta contable del medio (caja / banco)');
            $table->uuid('poliza_uuid')->nullable();
            $table->string('contabilizacion', 15)->comment('contabilizado | pendiente');
            $table->jsonb('metadatos')->default(DB::raw("'{}'::jsonb"));

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
            $table->unique(['solicitud_desembolso_id']);
            $table->unique(['empresa_id', 'credito_id']);
            $table->index(['empresa_id', 'fecha_valor']);
            $table->index(['empresa_id', 'sucursal_id', 'fecha_valor']);
            $table->index(['empresa_id', 'corte_id']);
            $table->index(['empresa_id', 'cuenta_bancaria_id', 'fecha_valor']);
            $table->index(['empresa_id', 'operado_por', 'fecha_valor']);
            $table->foreign(['empresa_id', 'solicitud_desembolso_id'])->references(['empresa_id', 'id'])->on('solicitudes_desembolso')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX desembolsos_operacion_campo_uq ON desembolsos (empresa_id, uuid_operacion_campo) WHERE uuid_operacion_campo IS NOT NULL');
        DB::statement('CREATE INDEX desembolsos_registrado_brin ON desembolsos USING brin (registrado_en)');
        DB::statement('ALTER TABLE desembolsos ADD CONSTRAINT desembolsos_metodo_chk CHECK (metodo IN ('.self::METODOS.'))');
        DB::statement("ALTER TABLE desembolsos ADD CONSTRAINT desembolsos_canal_chk CHECK (canal IN ('sucursal','campo','spei','layout','documento'))");
        DB::statement("ALTER TABLE desembolsos ADD CONSTRAINT desembolsos_contabilizacion_chk CHECK (contabilizacion IN ('contabilizado','pendiente') AND (contabilizacion = 'pendiente' OR poliza_uuid IS NOT NULL))");
        DB::statement(<<<'SQL'
            ALTER TABLE desembolsos ADD CONSTRAINT desembolsos_cuadre_chk CHECK (
                monto_credito > 0 AND monto_neto_entregado >= 0
                AND descuento_apertura >= 0 AND descuento_seguro >= 0 AND descuento_subproductos >= 0
                AND descuento_refinanciamiento >= 0 AND descuento_garantia_liquida >= 0 AND descuento_otros >= 0
                AND total_descuentos = descuento_apertura + descuento_seguro + descuento_subproductos
                                       + descuento_refinanciamiento + descuento_garantia_liquida + descuento_otros
                AND monto_neto_entregado = monto_credito - total_descuentos)
        SQL);
        DB::statement("ALTER TABLE desembolsos ADD CONSTRAINT desembolsos_medio_chk CHECK ((metodo = 'efectivo_caja' AND (monto_neto_entregado = 0 OR (caja_id IS NOT NULL AND movimiento_caja_uuid IS NOT NULL))) OR (metodo <> 'efectivo_caja' AND cuenta_bancaria_id IS NOT NULL))");

        Schema::create('liquidaciones_desembolso', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->comment('origen_uuid del pago DESCUENTO aplicado al crédito anterior');
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('desembolso_id');
            $table->unsignedBigInteger('descuento_desembolso_id');
            $table->unsignedBigInteger('credito_anterior_id');
            $table->unsignedBigInteger('credito_nuevo_id');
            $table->string('tipo_relacion', 20)->comment('renueva | refinancia | unifica');
            $table->decimal('monto', 24, 2);
            $table->uuid('movimiento_credito_uuid');
            $table->boolean('liquidado');
            $table->string('estado_credito_anterior', 25);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['descuento_desembolso_id']);
            $table->index(['empresa_id', 'credito_anterior_id']);
            $table->index(['empresa_id', 'credito_nuevo_id']);
            $table->foreign(['empresa_id', 'desembolso_id'])->references(['empresa_id', 'id'])->on('desembolsos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'descuento_desembolso_id'])->references(['empresa_id', 'id'])->on('descuentos_desembolso')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_anterior_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_nuevo_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE liquidaciones_desembolso ADD CONSTRAINT liquidaciones_desembolso_chk CHECK (monto > 0 AND credito_anterior_id <> credito_nuevo_id AND tipo_relacion IN ('renueva','refinancia','unifica'))");

        Schema::create('lotes_dispersion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 30);
            $table->foreignId('cuenta_bancaria_id')->constrained('cuentas_bancarias')->restrictOnDelete();
            $table->string('formato', 10)->comment('csv | txt');
            $table->unsignedInteger('operaciones');
            $table->decimal('total', 24, 2);
            $table->string('disco', 30);
            $table->string('ruta', 500)->comment('empresas/{uuid}/desembolsos/layouts/...');
            $table->char('hash_sha256', 64);
            $table->foreignId('generado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
        });

        Schema::create('intentos_desembolso', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_desembolso_id');
            $table->unsignedSmallInteger('numero');
            $table->string('canal', 15)->comment('spei | layout | documento');
            $table->string('proveedor', 40);
            $table->string('referencia_envio', 40)->comment('Referencia que viaja al banco (folio-numero)');
            $table->decimal('monto', 24, 2);
            $table->string('estado', 25)->default('enviado')->comment('enviado | pendiente_confirmacion | exitoso | rechazado | error');
            $table->string('clave_rastreo', 40)->nullable();
            $table->string('motivo_rechazo', 300)->nullable();
            $table->jsonb('solicitud_resumen')->comment('Sin CLABE completa ni credenciales');
            $table->jsonb('respuesta_resumen')->nullable();
            $table->unsignedBigInteger('lote_dispersion_id')->nullable();
            $table->foreignId('enviado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('enviado_en');
            $table->timestampTz('resuelto_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'referencia_envio']);
            $table->unique(['solicitud_desembolso_id', 'numero']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado']);
            $table->foreign(['empresa_id', 'solicitud_desembolso_id'])->references(['empresa_id', 'id'])->on('solicitudes_desembolso')->restrictOnDelete();
            $table->foreign(['empresa_id', 'lote_dispersion_id'])->references(['empresa_id', 'id'])->on('lotes_dispersion')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE intentos_desembolso ADD CONSTRAINT intentos_desembolso_estado_chk CHECK (estado IN ('enviado','pendiente_confirmacion','exitoso','rechazado','error') AND (estado <> 'exitoso' OR clave_rastreo IS NOT NULL) AND monto > 0)");
        DB::statement("ALTER TABLE intentos_desembolso ADD CONSTRAINT intentos_desembolso_canal_chk CHECK (canal IN ('spei','layout','documento'))");
        DB::statement('CREATE UNIQUE INDEX intentos_desembolso_vivo_uq ON intentos_desembolso (solicitud_desembolso_id) WHERE estado IN (\'enviado\',\'pendiente_confirmacion\')');

        Schema::create('conciliaciones_desembolso', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('desembolso_id');
            $table->foreignId('conciliacion_bancaria_id')->constrained('conciliaciones_bancarias')->restrictOnDelete();
            $table->jsonb('movimientos')->comment('list<{uuid, monto, fecha_valor}> de movimientos bancarios');
            $table->string('metodo', 15);
            $table->boolean('activa')->default(true);
            $table->timestampTz('conciliado_en');
            $table->timestampTz('deshecha_en')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['desembolso_id', 'conciliacion_bancaria_id']);
            $table->index(['empresa_id', 'desembolso_id', 'activa']);
            $table->foreign(['empresa_id', 'desembolso_id'])->references(['empresa_id', 'id'])->on('desembolsos')->restrictOnDelete();
        });

        Schema::create('recepciones_desembolso_campo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->uuid('uuid_operacion')->comment('uuid de la operación offline (idempotencia)');
            $table->uuid('solicitud_desembolso_uuid')->comment('Tal como llegó (puede no existir)');
            $table->unsignedBigInteger('solicitud_desembolso_id')->nullable();
            $table->foreignId('gestor_usuario_id')->constrained('users')->restrictOnDelete();
            $table->date('fecha_entrega');
            $table->decimal('monto_entregado', 24, 2);
            $table->unsignedBigInteger('ruta_id')->nullable();
            $table->unsignedBigInteger('cobertura_id')->nullable();
            $table->jsonb('metadatos')->default(DB::raw("'{}'::jsonb"))->comment('Sin PII');
            $table->string('estado', 30)->default('recibida')->comment('recibida | aplicada | aplicada_con_observacion | en_revision');
            $table->jsonb('observaciones')->default(DB::raw("'[]'::jsonb"));
            $table->unsignedBigInteger('desembolso_id')->nullable();
            $table->unsignedSmallInteger('intentos')->default(0);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'uuid_operacion']);
            $table->index(['empresa_id', 'estado']);
            $table->foreign(['empresa_id', 'desembolso_id'])->references(['empresa_id', 'id'])->on('desembolsos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE recepciones_desembolso_campo ADD CONSTRAINT recepciones_campo_estado_chk CHECK (estado IN ('recibida','aplicada','aplicada_con_observacion','en_revision') AND (estado NOT IN ('aplicada','aplicada_con_observacion') OR desembolso_id IS NOT NULL) AND monto_entregado >= 0)");

        $this->triggers();
    }

    private function triggers(): void
    {
        DB::unprepared(<<<'SQL'
            -- Máquina de estados y campos protegidos de solicitudes_desembolso.
            CREATE OR REPLACE FUNCTION solicitudes_desembolso_validar() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                permitido boolean;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las solicitudes de desembolso no se eliminan (cancelar)' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado IN ('ejecutada','cancelada') THEN
                    RAISE EXCEPTION 'Solicitud de desembolso % en estado final %', OLD.folio, OLD.estado USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.empresa_id IS DISTINCT FROM OLD.empresa_id OR NEW.credito_id IS DISTINCT FROM OLD.credito_id
                   OR NEW.solicitud_credito_id IS DISTINCT FROM OLD.solicitud_credito_id OR NEW.folio IS DISTINCT FROM OLD.folio
                   OR NEW.monto_credito IS DISTINCT FROM OLD.monto_credito OR NEW.persona_id IS DISTINCT FROM OLD.persona_id THEN
                    RAISE EXCEPTION 'Campos de origen inmutables en solicitudes_desembolso' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado <> 'pendiente' AND NEW.estado <> 'pendiente' AND (NEW.total_descuentos IS DISTINCT FROM OLD.total_descuentos
                   OR NEW.metodo IS DISTINCT FROM OLD.metodo OR NEW.beneficiario_clabe_hash IS DISTINCT FROM OLD.beneficiario_clabe_hash
                   OR NEW.cuenta_bancaria_id IS DISTINCT FROM OLD.cuenta_bancaria_id) THEN
                    RAISE EXCEPTION 'Descuentos, método y beneficiario solo se modifican en pendiente' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.estado IS DISTINCT FROM OLD.estado THEN
                    permitido := (OLD.estado = 'pendiente' AND NEW.estado IN ('autorizada','cancelada'))
                        OR (OLD.estado = 'autorizada' AND NEW.estado IN ('en_proceso','cancelada','pendiente'))
                        OR (OLD.estado = 'en_proceso' AND NEW.estado IN ('ejecutada','fallida','cancelada'))
                        OR (OLD.estado = 'fallida' AND NEW.estado IN ('reintentada','cancelada','pendiente'))
                        OR (OLD.estado = 'reintentada' AND NEW.estado IN ('en_proceso','cancelada','pendiente'));
                    IF NEW.estado = 'pendiente' AND NEW.ronda_autorizacion <> OLD.ronda_autorizacion + 1 THEN
                        RAISE EXCEPTION 'Volver a pendiente exige una nueva ronda de autorización' USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    IF NOT permitido THEN
                        RAISE EXCEPTION 'Transición de desembolso no permitida: % -> %', OLD.estado, NEW.estado USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER solicitudes_desembolso_validar BEFORE UPDATE OR DELETE ON solicitudes_desembolso
                FOR EACH ROW EXECUTE FUNCTION solicitudes_desembolso_validar();

            -- Descuentos editables solo mientras la solicitud está pendiente.
            CREATE OR REPLACE FUNCTION descuentos_desembolso_editable() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                est varchar;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Los descuentos no se modifican: se eliminan y se registran de nuevo (solo en pendiente)' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                SELECT estado INTO est FROM solicitudes_desembolso
                 WHERE id = COALESCE(NEW.solicitud_desembolso_id, OLD.solicitud_desembolso_id);
                IF est IS DISTINCT FROM 'pendiente' THEN
                    RAISE EXCEPTION 'Descuentos de desembolso solo editables en pendiente (estado %)', est USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN COALESCE(NEW, OLD);
            END;
            $$;
            CREATE TRIGGER descuentos_desembolso_editable BEFORE INSERT OR UPDATE OR DELETE ON descuentos_desembolso
                FOR EACH ROW EXECUTE FUNCTION descuentos_desembolso_editable();

            -- Σ descuentos = total_descuentos (diferido: se valida al COMMIT).
            CREATE OR REPLACE FUNCTION solicitudes_desembolso_suma_descuentos() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                sid bigint;
                declarado numeric;
                calculado numeric;
            BEGIN
                IF TG_TABLE_NAME = 'descuentos_desembolso' THEN
                    sid := COALESCE(NEW.solicitud_desembolso_id, OLD.solicitud_desembolso_id);
                ELSE
                    sid := NEW.id;
                END IF;
                SELECT total_descuentos INTO declarado FROM solicitudes_desembolso WHERE id = sid;
                IF declarado IS NULL THEN
                    RETURN NULL;
                END IF;
                SELECT COALESCE(SUM(total), 0) INTO calculado FROM descuentos_desembolso WHERE solicitud_desembolso_id = sid;
                IF calculado <> declarado THEN
                    RAISE EXCEPTION 'Descuentos de desembolso descuadrados: declarado %, suma %', declarado, calculado USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER descuentos_desembolso_suma AFTER INSERT OR DELETE ON descuentos_desembolso
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION solicitudes_desembolso_suma_descuentos();
            CREATE CONSTRAINT TRIGGER solicitudes_desembolso_suma AFTER INSERT OR UPDATE OF total_descuentos ON solicitudes_desembolso
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION solicitudes_desembolso_suma_descuentos();

            -- desembolsos: inmutable salvo asignar corte_id una vez (ADR 0005; función del Núcleo).
            CREATE TRIGGER desembolsos_inmutable_salvo_corte BEFORE UPDATE OR DELETE ON desembolsos
                FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion_salvo_corte();

            -- intentos: solo se resuelven una vez (enviado/pendiente_confirmacion → final).
            CREATE OR REPLACE FUNCTION intentos_desembolso_validar() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Los intentos de desembolso no se eliminan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado NOT IN ('enviado','pendiente_confirmacion') THEN
                    RAISE EXCEPTION 'Intento de desembolso ya resuelto (%)', OLD.estado USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.monto IS DISTINCT FROM OLD.monto OR NEW.referencia_envio IS DISTINCT FROM OLD.referencia_envio
                   OR NEW.solicitud_desembolso_id IS DISTINCT FROM OLD.solicitud_desembolso_id OR NEW.solicitud_resumen IS DISTINCT FROM OLD.solicitud_resumen THEN
                    RAISE EXCEPTION 'Campos del envío inmutables' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER intentos_desembolso_validar BEFORE UPDATE OR DELETE ON intentos_desembolso
                FOR EACH ROW EXECUTE FUNCTION intentos_desembolso_validar();

            -- conciliaciones: solo se desactivan (activa true → false).
            CREATE OR REPLACE FUNCTION conciliaciones_desembolso_validar() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.activa AND NOT NEW.activa
                   AND (to_jsonb(NEW) - 'activa' - 'deshecha_en') = (to_jsonb(OLD) - 'activa' - 'deshecha_en') THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'Conciliación de desembolso: solo se permite desactivarla' USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$;
            CREATE TRIGGER conciliaciones_desembolso_validar BEFORE UPDATE OR DELETE ON conciliaciones_desembolso
                FOR EACH ROW EXECUTE FUNCTION conciliaciones_desembolso_validar();

            -- recepciones de campo: nunca se borran; una recepción aplicada no cambia.
            CREATE OR REPLACE FUNCTION recepciones_desembolso_campo_validar() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las recepciones de campo no se eliminan (ADR 0006)' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado IN ('aplicada','aplicada_con_observacion') THEN
                    RAISE EXCEPTION 'Recepción de campo ya aplicada' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.uuid_operacion IS DISTINCT FROM OLD.uuid_operacion OR NEW.monto_entregado IS DISTINCT FROM OLD.monto_entregado
                   OR NEW.fecha_entrega IS DISTINCT FROM OLD.fecha_entrega OR NEW.gestor_usuario_id IS DISTINCT FROM OLD.gestor_usuario_id THEN
                    RAISE EXCEPTION 'Datos recibidos de campo inmutables' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER recepciones_desembolso_campo_validar BEFORE UPDATE OR DELETE ON recepciones_desembolso_campo
                FOR EACH ROW EXECUTE FUNCTION recepciones_desembolso_campo_validar();
        SQL);

        foreach (self::INMUTABLES as $tabla) {
            DB::statement("CREATE TRIGGER {$tabla}_inmutable BEFORE UPDATE OR DELETE ON {$tabla} FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()");
        }
    }

    public function down(): void
    {
        foreach (['recepciones_desembolso_campo', 'conciliaciones_desembolso', 'intentos_desembolso', 'lotes_dispersion', 'liquidaciones_desembolso', 'desembolsos', 'autorizaciones_desembolso', 'historial_estado_solicitud_desembolso', 'descuentos_desembolso', 'solicitudes_desembolso'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
        foreach (['solicitudes_desembolso_validar', 'descuentos_desembolso_editable', 'solicitudes_desembolso_suma_descuentos', 'intentos_desembolso_validar', 'conciliaciones_desembolso_validar', 'recepciones_desembolso_campo_validar'] as $funcion) {
            DB::statement("DROP FUNCTION IF EXISTS {$funcion}() CASCADE");
        }
    }
};
