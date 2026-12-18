<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Pagos: catálogo de medios, pagos (cobros de caja, campo, banco, nómina, app), su historial,
 * aplicaciones por cuota × concepto (fila de «Ingresos Cobranza» Lendus), recibos inmutables con
 * bitácora de reimpresiones, reversos con autorización dual, conciliaciones bancarias, importaciones
 * masivas (nómina/descuentos) y caché de documentos PDF. Ver docs/pagos.md.
 *
 * Garantías en PostgreSQL:
 *  - pagos: columnas financieras inmutables; máquina de estados reforzada por trigger
 *    (registrado → aplicado | aplicado_con_observacion | en_revision; en_revision → aplicado* ;
 *    aplicado* → reversado); corte_id solo NULL → valor; credito_id solo NULL → valor en revisión.
 *    Nunca DELETE.
 *  - origen offline único por empresa (idempotencia de Sincronización); un movimiento bancario
 *    genera a lo sumo un pago; una fila de importación genera a lo sumo un pago.
 *  - aplicaciones_pago, historial_estado_pago, reimpresiones_recibo, conciliaciones (altas): inmutables.
 *  - recibos: inmutables salvo el registro ÚNICO del PDF generado (pdf_* NULL → valor).
 *  - reversos_pago: quien autoriza ≠ quien solicita (CHECK); un solo reverso vivo por pago.
 *  - Montos NUMERIC(24,2); nunca float.
 */
return new class extends Migration
{
    private const INMUTABLES = ['historial_estado_pago', 'reimpresiones_recibo'];

    public function up(): void
    {
        Schema::create('medios_pago', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('codigo', 40);
            $table->string('nombre', 120);
            $table->string('tipo', 30)->comment('efectivo, transferencia_spei, deposito_referenciado, tarjeta_terminal, descuento_nomina, corresponsal, app');
            $table->boolean('requiere_caja')->default(false)->comment('Se registra en una sesión de caja (efectivo, tarjeta en terminal de caja)');
            $table->boolean('requiere_referencia')->default(false)->comment('Referencia externa obligatoria (folio de terminal, corresponsal, SPEI)');
            $table->foreignId('cuenta_bancaria_id')->nullable()->constrained('cuentas_bancarias')->restrictOnDelete()->comment('Cuenta donde se acredita (banco, nómina, corresponsal)');
            $table->string('cuenta_contable', 40)->nullable()->comment('Sobrescribe la cuenta del medio de pago (variable @medio_pago)');
            $table->boolean('activo')->default(true);
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'codigo']);
            $table->unique(['empresa_id', 'id']);
        });
        DB::statement("ALTER TABLE medios_pago ADD CONSTRAINT medios_pago_tipo_chk CHECK (tipo IN ('efectivo','transferencia_spei','deposito_referenciado','tarjeta_terminal','descuento_nomina','corresponsal','app') AND codigo ~ '^[a-z][a-z0-9_]{1,39}$')");

        Schema::create('importaciones_pago', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('nombre_archivo', 255);
            $table->char('hash_archivo', 64)->comment('SHA-256 del archivo: re-subir el mismo archivo devuelve la misma importación');
            $table->string('formato', 5);
            $table->string('ruta_archivo', 500)->nullable();
            $table->foreignId('medio_pago_id')->constrained('medios_pago')->restrictOnDelete();
            $table->string('operacion', 40)->default('pago_contrato');
            $table->string('estado', 15)->default('validada')->comment('validada → aplicando → terminada | fallida');
            $table->unsignedInteger('total_filas')->default(0);
            $table->unsignedInteger('filas_validas')->default(0);
            $table->unsignedInteger('filas_invalidas')->default(0);
            $table->unsignedInteger('procesadas')->default(0);
            $table->unsignedInteger('aplicadas')->default(0);
            $table->unsignedInteger('en_revision')->default(0);
            $table->decimal('monto_total', 24, 2)->default(0);
            $table->foreignId('creado_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('confirmado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('confirmado_en')->nullable();
            $table->timestampTz('terminado_en')->nullable();
            $table->string('error', 1000)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'hash_archivo']);
            $table->unique(['empresa_id', 'id']);
        });
        DB::statement("ALTER TABLE importaciones_pago ADD CONSTRAINT importaciones_pago_chk CHECK (estado IN ('validada','aplicando','terminada','fallida') AND formato IN ('csv','xlsx') AND procesadas <= total_filas)");

        Schema::create('filas_importacion_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('importacion_id');
            $table->unsignedInteger('numero_fila');
            $table->string('numero_contrato', 40)->nullable();
            $table->string('monto_texto', 40)->nullable();
            $table->decimal('monto', 24, 2)->nullable();
            $table->date('fecha')->nullable();
            $table->string('referencia', 100)->nullable();
            $table->unsignedBigInteger('credito_id')->nullable();
            $table->boolean('valida')->default(false);
            $table->jsonb('errores')->nullable();
            $table->unsignedBigInteger('pago_id')->nullable();
            $table->timestampTz('procesada_en')->nullable();

            $table->unique(['importacion_id', 'numero_fila']);
            $table->index(['empresa_id', 'importacion_id', 'procesada_en']);
            $table->foreign(['empresa_id', 'importacion_id'])->references(['empresa_id', 'id'])->on('importaciones_pago')->restrictOnDelete();
        });

        Schema::create('pagos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 30);
            $table->unsignedBigInteger('credito_id')->nullable()->comment('Null solo en revisión (p. ej. fila de nómina sin contrato reconocible)');
            $table->string('numero_contrato_capturado', 40)->nullable()->comment('Contrato tal como llegó (importación, banco)');
            $table->foreignId('persona_id')->nullable()->constrained('personas')->restrictOnDelete()->comment('Titular del crédito');
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->decimal('monto', 24, 2);
            $table->char('moneda', 3)->default('MXN');
            $table->foreignId('medio_pago_id')->constrained('medios_pago')->restrictOnDelete();
            $table->string('operacion', 40)->default('pago_contrato')->comment('Catálogo «Operación» Lendus');
            $table->string('clase_transaccion', 15)->default('PAGO');
            $table->string('estrategia_excedente', 40)->default('saldo_a_favor');
            $table->date('fecha_valor')->comment('«Fecha transacción»: día al que corresponde');
            $table->timestampTz('registrado_en')->comment('Cuándo entró al servidor');
            $table->timestampTz('capturado_en')->nullable()->comment('Hora del dispositivo (campo/offline)');
            $table->string('canal', 20)->comment('caja_sucursal, campo, banco, conciliacion, app, nomina');
            $table->uuid('origen_offline_uuid')->nullable()->comment('uuid de la operación offline (Sincronización)');
            $table->unsignedBigInteger('dispositivo_id')->nullable();
            $table->string('folio_ticket', 80)->nullable()->comment('Folio del ticket impreso en campo (bloque del dispositivo; uso en usos_folio_dispositivo)');
            $table->foreignId('caja_id')->nullable()->constrained('cajas')->restrictOnDelete();
            $table->foreignId('sesion_caja_id')->nullable()->constrained('sesiones_caja')->restrictOnDelete();
            $table->foreignId('movimiento_caja_id')->nullable()->constrained('movimientos_caja')->restrictOnDelete();
            $table->foreignId('cuenta_bancaria_id')->nullable()->constrained('cuentas_bancarias')->restrictOnDelete();
            $table->foreignId('movimiento_bancario_id')->nullable()->constrained('movimientos_bancarios')->restrictOnDelete();
            $table->string('referencia', 60)->nullable()->comment('Referencia de pago del crédito (MOD97) u otra');
            $table->string('referencia_externa', 100)->nullable()->comment('Autorización de terminal, folio corresponsal, clave de rastreo SPEI (nunca datos de tarjeta)');
            $table->foreignId('operado_por')->nullable()->constrained('users')->restrictOnDelete()->comment('«Usuario» Lendus: quien registró/cobró');
            $table->unsignedBigInteger('ruta_id')->nullable()->comment('Ruta del crédito al cobrar (Rutas, sin FK)');
            $table->unsignedBigInteger('cobertura_id')->nullable()->comment('Cobertura de gestor volante vigente');
            $table->foreignId('gestor_vigente_id')->nullable()->constrained('users')->restrictOnDelete()->comment('Titular de la ruta a la fecha (KPI de ruta)');
            $table->foreignId('gestor_operativo_id')->nullable()->constrained('users')->restrictOnDelete()->comment('Quien operó la ruta (volante si cubre)');
            $table->string('estado', 30)->default('registrado');
            $table->boolean('extemporaneo')->default(false)->comment('Su corte natural ya estaba cerrado al registrarse (ADR 0005)');
            $table->unsignedBigInteger('corte_id')->nullable()->comment('Corte de cobranza en que se reporta (Reportes lo asigna al cerrar)');
            $table->decimal('monto_aplicado', 24, 2)->nullable();
            $table->decimal('excedente', 24, 2)->nullable();
            $table->decimal('saldo_a_favor', 24, 2)->nullable();
            $table->decimal('saldo_anterior', 24, 2)->nullable();
            $table->decimal('saldo_posterior', 24, 2)->nullable();
            $table->integer('dias_atraso_contrato')->nullable();
            $table->uuid('movimiento_credito_uuid')->nullable();
            $table->uuid('poliza_uuid')->nullable();
            $table->jsonb('observaciones')->default(DB::raw("'[]'::jsonb"))->comment('list<{codigo, mensaje}> sin PII');
            $table->unsignedBigInteger('importacion_id')->nullable();
            $table->unsignedInteger('fila_importacion')->nullable();
            $table->timestampTz('aplicado_en')->nullable();
            $table->foreignId('aplicado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'credito_id', 'fecha_valor']);
            $table->index(['empresa_id', 'estado']);
            $table->index(['empresa_id', 'corte_id']);
            $table->index(['empresa_id', 'fecha_valor']);
            $table->index(['empresa_id', 'operado_por', 'fecha_valor']);
            $table->index(['empresa_id', 'gestor_operativo_id', 'fecha_valor']);
            $table->index(['empresa_id', 'ruta_id', 'fecha_valor']);
            $table->index(['empresa_id', 'persona_id']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'importacion_id'])->references(['empresa_id', 'id'])->on('importaciones_pago')->restrictOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX pagos_origen_offline_uk ON pagos (empresa_id, origen_offline_uuid) WHERE origen_offline_uuid IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX pagos_movimiento_bancario_uk ON pagos (empresa_id, movimiento_bancario_id) WHERE movimiento_bancario_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX pagos_fila_importacion_uk ON pagos (empresa_id, importacion_id, fila_importacion) WHERE importacion_id IS NOT NULL');
        DB::statement('CREATE INDEX pagos_registrado_en_brin ON pagos USING brin (registrado_en)');
        DB::statement("ALTER TABLE pagos ADD CONSTRAINT pagos_chk CHECK (
            monto > 0
            AND estado IN ('registrado','aplicado','aplicado_con_observacion','en_revision','reversado')
            AND canal IN ('caja_sucursal','campo','banco','conciliacion','app','nomina')
            AND clase_transaccion IN ('PAGO','DESCUENTO')
            AND (excedente IS NULL OR excedente >= 0)
            AND (monto_aplicado IS NULL OR (monto_aplicado >= 0 AND monto_aplicado <= monto))
            AND (estado IN ('registrado','en_revision') OR (credito_id IS NOT NULL AND movimiento_credito_uuid IS NOT NULL))
            AND moneda ~ '^[A-Z]{3}$')");

        // Máquina de estados + columnas inmutables. Nunca DELETE.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION pagos_proteger() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Los pagos no se eliminan: se reversan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.empresa_id <> OLD.empresa_id OR NEW.uuid <> OLD.uuid OR NEW.folio <> OLD.folio
                   OR NEW.monto <> OLD.monto OR NEW.medio_pago_id <> OLD.medio_pago_id OR NEW.fecha_valor <> OLD.fecha_valor
                   OR NEW.registrado_en <> OLD.registrado_en OR NEW.canal <> OLD.canal
                   OR NEW.origen_offline_uuid IS DISTINCT FROM OLD.origen_offline_uuid
                   OR NEW.operado_por IS DISTINCT FROM OLD.operado_por
                   OR NEW.importacion_id IS DISTINCT FROM OLD.importacion_id
                   OR NEW.movimiento_bancario_id IS DISTINCT FROM OLD.movimiento_bancario_id
                   OR NEW.capturado_en IS DISTINCT FROM OLD.capturado_en THEN
                    RAISE EXCEPTION 'Columnas financieras del pago % inmutables', OLD.folio USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.corte_id IS NOT NULL AND NEW.corte_id IS DISTINCT FROM OLD.corte_id THEN
                    RAISE EXCEPTION 'El corte de un pago solo se asigna una vez' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.credito_id IS DISTINCT FROM OLD.credito_id AND NOT (OLD.credito_id IS NULL AND OLD.estado IN ('registrado','en_revision')) THEN
                    RAISE EXCEPTION 'El crédito de un pago solo se asigna en revisión' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.movimiento_credito_uuid IS NOT NULL AND NEW.movimiento_credito_uuid IS DISTINCT FROM OLD.movimiento_credito_uuid THEN
                    RAISE EXCEPTION 'La aplicación de un pago es inmutable' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.estado <> OLD.estado AND NOT (
                       (OLD.estado = 'registrado' AND NEW.estado IN ('aplicado','aplicado_con_observacion','en_revision'))
                    OR (OLD.estado = 'en_revision' AND NEW.estado IN ('aplicado','aplicado_con_observacion'))
                    OR (OLD.estado IN ('aplicado','aplicado_con_observacion') AND NEW.estado = 'reversado')) THEN
                    RAISE EXCEPTION 'Transición de pago inválida: % → %', OLD.estado, NEW.estado USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.estado = 'reversado' AND (to_jsonb(NEW) - 'updated_at' - 'corte_id') <> (to_jsonb(OLD) - 'updated_at' - 'corte_id') THEN
                    RAISE EXCEPTION 'Un pago reversado es inmutable' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER pagos_proteger BEFORE UPDATE OR DELETE ON pagos FOR EACH ROW EXECUTE FUNCTION pagos_proteger();
        SQL);

        Schema::create('historial_estado_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('pago_id');
            $table->string('estado_anterior', 30)->nullable();
            $table->string('estado_nuevo', 30);
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('datos')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['empresa_id', 'pago_id']);
            $table->foreign(['empresa_id', 'pago_id'])->references(['empresa_id', 'id'])->on('pagos')->restrictOnDelete();
        });

        Schema::create('reversos_pago', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('pago_id');
            $table->string('folio', 30)->nullable();
            $table->decimal('monto', 24, 2);
            $table->string('motivo', 500);
            $table->string('estado', 12)->default('solicitado')->comment('solicitado → ejecutado | rechazado');
            $table->foreignId('solicitado_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('solicitado_en');
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('autorizado_en')->nullable();
            $table->foreignId('rechazado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('motivo_rechazo', 500)->nullable();
            $table->uuid('movimiento_credito_uuid')->nullable();
            $table->foreignId('movimiento_caja_id')->nullable()->constrained('movimientos_caja')->restrictOnDelete();
            $table->timestampTz('registrado_en')->nullable()->comment('Instante de ejecución (corte en que se reporta)');
            $table->unsignedBigInteger('corte_id')->nullable();
            $table->jsonb('observaciones')->default(DB::raw("'[]'::jsonb"));
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado']);
            $table->index(['empresa_id', 'corte_id']);
            $table->foreign(['empresa_id', 'pago_id'])->references(['empresa_id', 'id'])->on('pagos')->restrictOnDelete();
        });
        DB::statement("CREATE UNIQUE INDEX reversos_pago_vivo_uk ON reversos_pago (pago_id) WHERE estado IN ('solicitado','ejecutado')");
        DB::statement("ALTER TABLE reversos_pago ADD CONSTRAINT reversos_pago_chk CHECK (
            estado IN ('solicitado','ejecutado','rechazado') AND monto > 0
            AND (autorizado_por IS NULL OR autorizado_por <> solicitado_por)
            AND (rechazado_por IS NULL OR rechazado_por <> solicitado_por)
            AND (estado <> 'ejecutado' OR (autorizado_por IS NOT NULL AND registrado_en IS NOT NULL))
            AND (estado <> 'rechazado' OR rechazado_por IS NOT NULL))");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reversos_pago_proteger() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Los reversos no se eliminan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado <> 'solicitado' AND (to_jsonb(NEW) - 'updated_at' - 'corte_id') <> (to_jsonb(OLD) - 'updated_at' - 'corte_id') THEN
                    RAISE EXCEPTION 'Un reverso % es inmutable', OLD.estado USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.corte_id IS NOT NULL AND NEW.corte_id IS DISTINCT FROM OLD.corte_id THEN
                    RAISE EXCEPTION 'El corte de un reverso solo se asigna una vez' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.pago_id <> OLD.pago_id OR NEW.monto <> OLD.monto OR NEW.solicitado_por <> OLD.solicitado_por THEN
                    RAISE EXCEPTION 'Datos de la solicitud de reverso inmutables' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER reversos_pago_proteger BEFORE UPDATE OR DELETE ON reversos_pago FOR EACH ROW EXECUTE FUNCTION reversos_pago_proteger();
        SQL);

        Schema::create('aplicaciones_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('pago_id');
            $table->unsignedBigInteger('reverso_pago_id')->nullable()->comment('Fila de reverso (importe negado) que compensa la original');
            $table->unsignedBigInteger('credito_id');
            $table->unsignedBigInteger('cuota_id')->nullable();
            $table->uuid('cuota_uuid')->nullable();
            $table->unsignedSmallInteger('numero_cuota')->nullable();
            $table->date('fecha_cuota')->nullable();
            $table->string('categoria', 30)->comment('Categoría de concepto (capital, interes_ordinario, iva_*, cargo_*, seguro…) o saldo_a_favor');
            $table->string('tipo_concepto', 40)->nullable();
            $table->string('codigo_concepto', 60)->nullable();
            $table->decimal('monto', 24, 2)->comment('Con signo: negativo en filas de reverso');
            $table->string('clase_transaccion', 15)->comment('PAGO, DESCUENTO, CONDONACION, REVERSO');
            $table->string('operacion', 40);
            $table->boolean('es_pago_adelantado')->default(false);
            $table->boolean('es_excedente')->default(false);
            $table->integer('dias_vencido_cuota')->nullable();
            $table->integer('dias_atraso_contrato')->nullable();
            $table->char('tramo', 1)->comment('S sano, A atraso, V vencido (bucket de cobranza)');
            $table->unsignedBigInteger('gestor_vigente_id')->nullable();
            $table->unsignedBigInteger('gestor_operativo_id')->nullable();
            $table->date('fecha_valor');
            $table->timestampTz('registrado_en');
            $table->unsignedBigInteger('corte_id')->nullable()->comment('Corte de cobranza en que se reporta la fila (Reportes lo asigna al cerrar, ADR 0005)');

            $table->index(['empresa_id', 'pago_id']);
            $table->index(['empresa_id', 'credito_id']);
            $table->index(['empresa_id', 'corte_id']);
            $table->index(['empresa_id', 'reverso_pago_id']);
            $table->foreign(['empresa_id', 'pago_id'])->references(['empresa_id', 'id'])->on('pagos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'reverso_pago_id'])->references(['empresa_id', 'id'])->on('reversos_pago')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE aplicaciones_pago ADD CONSTRAINT aplicaciones_pago_chk CHECK (
            monto <> 0 AND tramo IN ('S','A','V')
            AND clase_transaccion IN ('PAGO','DESCUENTO','CONDONACION','REVERSO')
            AND ((clase_transaccion = 'REVERSO') = (reverso_pago_id IS NOT NULL))
            AND ((clase_transaccion = 'REVERSO') = (monto < 0)))");

        Schema::create('recibos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('pago_id');
            $table->string('folio', 30);
            $table->unsignedSmallInteger('version')->default(1)->comment('Versión de la plantilla/datos del recibo');
            $table->decimal('monto', 24, 2);
            $table->jsonb('datos')->comment('Fotografía inmutable de los datos impresos (montos como cadena)');
            $table->timestampTz('emitido_en');
            $table->foreignId('emitido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('pdf_disco', 40)->nullable();
            $table->string('pdf_ruta', 500)->nullable();
            $table->char('pdf_sha256', 64)->nullable();
            $table->timestampTz('pdf_generado_en')->nullable();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'pago_id']);
            $table->unique(['empresa_id', 'id']);
            $table->foreign(['empresa_id', 'pago_id'])->references(['empresa_id', 'id'])->on('pagos')->restrictOnDelete();
        });
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION recibos_proteger() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.pdf_ruta IS NULL AND NEW.pdf_ruta IS NOT NULL AND NEW.pdf_sha256 IS NOT NULL
                   AND (to_jsonb(NEW) - 'pdf_disco' - 'pdf_ruta' - 'pdf_sha256' - 'pdf_generado_en')
                     = (to_jsonb(OLD) - 'pdf_disco' - 'pdf_ruta' - 'pdf_sha256' - 'pdf_generado_en') THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'Recibo inmutable: solo se registra una vez su PDF' USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$;
            CREATE TRIGGER recibos_proteger BEFORE UPDATE OR DELETE ON recibos FOR EACH ROW EXECUTE FUNCTION recibos_proteger();
        SQL);

        Schema::create('reimpresiones_recibo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('recibo_id');
            $table->unsignedInteger('numero');
            $table->string('formato', 10)->comment('pdf | ticket');
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('dispositivo_id')->nullable();
            $table->string('motivo', 300)->nullable();
            $table->char('pdf_sha256', 64)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['recibo_id', 'numero']);
            $table->index(['empresa_id', 'recibo_id']);
            $table->foreign(['empresa_id', 'recibo_id'])->references(['empresa_id', 'id'])->on('recibos')->restrictOnDelete();
        });

        Schema::create('conciliaciones_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('pago_id');
            $table->uuid('conciliacion_bancaria_uuid')->comment('conciliaciones_bancarias.uuid (Tesorería)');
            $table->string('estado', 12)->default('conciliada')->comment('conciliada | deshecha');
            $table->timestampTz('conciliada_en');
            $table->timestampTz('deshecha_en')->nullable();
            $table->uuid('evento_uuid')->comment('Evento outbox que la originó');

            $table->unique(['empresa_id', 'pago_id', 'conciliacion_bancaria_uuid']);
            $table->index(['empresa_id', 'conciliacion_bancaria_uuid']);
            $table->foreign(['empresa_id', 'pago_id'])->references(['empresa_id', 'id'])->on('pagos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE conciliaciones_pago ADD CONSTRAINT conciliaciones_pago_chk CHECK (estado IN ('conciliada','deshecha') AND ((estado = 'deshecha') = (deshecha_en IS NOT NULL)))");

        Schema::create('documentos_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 20)->comment('estado_cuenta | historial');
            $table->unsignedBigInteger('credito_id');
            $table->char('hash_contenido', 64)->comment('SHA-256 de los datos del documento: mismo contenido ⇒ mismo PDF');
            $table->string('disco', 40);
            $table->string('ruta', 500);
            $table->char('pdf_sha256', 64);
            $table->foreignId('generado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['empresa_id', 'tipo', 'credito_id', 'hash_contenido']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });

        Schema::create('lotes_documentos_pago', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 20)->comment('estado_cuenta | historial');
            $table->jsonb('parametros');
            $table->string('estado', 12)->default('pendiente')->comment('pendiente → procesando → terminado | fallido');
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('procesados')->default(0);
            $table->string('disco', 40)->nullable();
            $table->string('ruta_zip', 500)->nullable();
            $table->string('error', 1000)->nullable();
            $table->foreignId('solicitado_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('terminado_en')->nullable();
            $table->timestampsTz();

            $table->index(['empresa_id', 'estado']);
        });
        DB::statement("ALTER TABLE lotes_documentos_pago ADD CONSTRAINT lotes_documentos_pago_chk CHECK (estado IN ('pendiente','procesando','terminado','fallido') AND tipo IN ('estado_cuenta','historial') AND procesados <= total)");

        // aplicaciones_pago: inmutable salvo la asignación ÚNICA de corte_id (NULL → valor), función del Núcleo.
        DB::unprepared('CREATE TRIGGER aplicaciones_pago_inmutable BEFORE UPDATE OR DELETE ON aplicaciones_pago FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion_salvo_corte();');

        foreach (self::INMUTABLES as $tabla) {
            DB::unprepared("CREATE TRIGGER {$tabla}_inmutable BEFORE UPDATE OR DELETE ON {$tabla} FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();");
        }
    }

    public function down(): void
    {
        foreach (['lotes_documentos_pago', 'documentos_pago', 'conciliaciones_pago', 'reimpresiones_recibo', 'recibos', 'aplicaciones_pago', 'reversos_pago', 'historial_estado_pago', 'pagos', 'filas_importacion_pago', 'importaciones_pago', 'medios_pago'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS pagos_proteger() CASCADE; DROP FUNCTION IF EXISTS reversos_pago_proteger() CASCADE; DROP FUNCTION IF EXISTS recibos_proteger() CASCADE;');
    }
};
