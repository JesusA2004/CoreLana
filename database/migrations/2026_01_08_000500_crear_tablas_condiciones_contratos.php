<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Originación (4/4): condiciones aprobadas (snapshot inmutable), tabla preliminar de
 * amortización (filas, sin JSON), plantillas de contrato, contratos y firmas.
 *
 * Contrato con Créditos (docs/originacion.md): Créditos crea el crédito a partir de
 * condiciones_aprobadas y RECALCULA con la fecha real de desembolso; la tabla preliminar es
 * informativa (contrato/CAT) y nunca se convierte en el calendario definitivo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('condiciones_aprobadas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->unsignedBigInteger('version_producto_id');
            $table->unsignedBigInteger('contrapropuesta_id')->nullable()->comment('Si se aprobó una contrapropuesta aceptada');
            $table->string('instancia_aprobacion', 40);
            // Atributos comerciales copiados de la solicitud al aprobar (Créditos los hereda).
            $table->string('origen_credito', 20);
            $table->foreignId('promotor_usuario_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('coordinador_usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('fuente_fondeo_id')->nullable()->comment('FK compuesta → fuentes_fondeo; la agrega 2026_01_20_000100 (Fondeo)');
            $table->unsignedBigInteger('grupo_id')->nullable()->comment('FK compuesta → grupos_solidarios; la agrega 2026_01_20_000200 (Grupos)');
            $table->decimal('monto', 24, 2);
            $table->decimal('principal', 24, 2)->comment('Monto + cargos financiados');
            $table->decimal('desembolso_neto', 24, 2)->comment('Monto − cargos descontados');
            $table->unsignedSmallInteger('plazo');
            $table->string('frecuencia', 20);
            $table->unsignedSmallInteger('periodos_gracia')->default(0);
            $table->string('metodo_amortizacion', 30);
            $table->string('convencion_dias', 20);
            $table->date('fecha_desembolso_estimada');
            $table->date('fecha_primer_pago_estimada');
            $table->decimal('tasa_anual', 20, 12);
            $table->string('regla_tasa_id', 60)->comment('uuid de reglas_tasa o "base"');
            $table->string('regla_tasa_descripcion', 300);
            $table->decimal('tasa_moratoria_anual', 20, 12)->comment('Tasa moratoria anual efectiva resuelta');
            $table->string('base_moratorio', 30);
            $table->decimal('iva_tasa', 20, 12);
            $table->boolean('iva_sobre_interes');
            $table->boolean('iva_sobre_moratorios');
            $table->decimal('cuota_nivelada', 24, 2)->nullable();
            $table->decimal('total_capital', 24, 2);
            $table->decimal('total_interes', 24, 2);
            $table->decimal('total_iva', 24, 2);
            $table->decimal('total_conceptos', 24, 2);
            $table->decimal('total_pagos', 24, 2);
            $table->decimal('cargos_iniciales', 24, 2);
            $table->decimal('iva_cargos_iniciales', 24, 2);
            $table->decimal('cat', 20, 12)->nullable()->comment('Fracción');
            $table->decimal('cat_porcentaje', 8, 1)->nullable();
            $table->string('nota_cat', 500);
            $table->foreignId('aprobado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('aprobado_en');
            $table->timestampTz('created_at')->nullable();

            $table->unique(['empresa_id', 'solicitud_credito_id']);
            $table->unique(['id', 'empresa_id']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
            $table->foreign(['version_producto_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('versiones_producto')->restrictOnDelete();
            $table->foreign(['contrapropuesta_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('contrapropuestas')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE condiciones_aprobadas ADD CONSTRAINT condiciones_aprobadas_chk CHECK (monto > 0 AND plazo > 0 AND principal >= monto AND desembolso_neto > 0 AND desembolso_neto <= monto AND fecha_primer_pago_estimada > fecha_desembolso_estimada)');

        Schema::create('conceptos_condiciones_aprobadas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('condiciones_aprobadas_id');
            $table->string('codigo', 60);
            $table->string('nombre', 200);
            $table->string('clase', 10)->comment('cargo, seguro');
            $table->string('tipo_concepto', 30);
            $table->string('momento', 20);
            $table->string('forma_cobro', 30);
            $table->string('tipo_calculo', 30);
            $table->decimal('monto', 24, 2)->nullable()->comment('Monto fijo configurado');
            $table->decimal('tasa', 20, 12)->nullable()->comment('Porcentaje configurado (fracción por evento)');
            $table->boolean('aplica_iva');
            $table->decimal('monto_inicial', 24, 2)->nullable()->comment('Cargo al inicio resuelto por el Motor');
            $table->decimal('iva_inicial', 24, 2)->nullable();

            $table->unique(['condiciones_aprobadas_id', 'codigo']);
            $table->foreign(['condiciones_aprobadas_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('condiciones_aprobadas')->restrictOnDelete();
        });

        Schema::create('tabla_preliminar_cuotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('condiciones_aprobadas_id');
            $table->unsignedSmallInteger('numero');
            $table->date('fecha_inicio');
            $table->date('fecha_vencimiento');
            $table->unsignedSmallInteger('dias');
            $table->decimal('saldo_inicial', 24, 2);
            $table->decimal('capital', 24, 2);
            $table->decimal('interes', 24, 2);
            $table->decimal('iva_interes', 24, 2);
            $table->decimal('conceptos', 24, 2);
            $table->decimal('iva_conceptos', 24, 2);
            $table->decimal('total', 24, 2);
            $table->decimal('saldo_final', 24, 2);
            $table->decimal('interes_capitalizado', 24, 2);
            $table->boolean('es_gracia');

            $table->unique(['condiciones_aprobadas_id', 'numero']);
            $table->unique(['id', 'empresa_id']);
            $table->foreign(['condiciones_aprobadas_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('condiciones_aprobadas')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE tabla_preliminar_cuotas ADD CONSTRAINT tabla_preliminar_cuotas_chk CHECK (numero >= 1 AND fecha_vencimiento > fecha_inicio AND total = capital + interes + iva_interes + conceptos + iva_conceptos)');

        Schema::create('tabla_preliminar_conceptos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('tabla_preliminar_cuota_id');
            $table->string('codigo', 60);
            $table->string('tipo_concepto', 30);
            $table->decimal('monto', 24, 2);
            $table->decimal('iva', 24, 2);

            $table->unique(['tabla_preliminar_cuota_id', 'codigo']);
            $table->foreign(['tabla_preliminar_cuota_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('tabla_preliminar_cuotas')->restrictOnDelete();
        });

        foreach (['condiciones_aprobadas', 'conceptos_condiciones_aprobadas', 'tabla_preliminar_cuotas', 'tabla_preliminar_conceptos'] as $tabla) {
            DB::unprepared("CREATE TRIGGER {$tabla}_inmutable BEFORE UPDATE OR DELETE ON {$tabla} FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();");
        }

        Schema::create('plantillas_contrato', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('producto_crediticio_id')->nullable()->constrained('productos_crediticios')->restrictOnDelete()->comment('NULL = plantilla general de la empresa');
            $table->string('codigo', 60);
            $table->string('version', 30);
            $table->string('vista', 150)->comment('Vista Blade (resources/views/pdf/contratos/...)');
            $table->boolean('es_ejemplo')->default(false)->comment('true = muestra "Plantilla de ejemplo — requiere revisión legal"');
            $table->boolean('activa')->default(true);
            $table->foreignId('registrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'codigo', 'version']);
            $table->index(['empresa_id', 'producto_crediticio_id', 'activa']);
        });
        DB::statement("ALTER TABLE plantillas_contrato ADD CONSTRAINT plantillas_contrato_vista_chk CHECK (vista ~ '^pdf\\.contratos\\.[a-z0-9_.-]+$')");
        DB::statement('CREATE UNIQUE INDEX plantillas_contrato_activa_uq ON plantillas_contrato (empresa_id, producto_crediticio_id) NULLS NOT DISTINCT WHERE activa');

        Schema::create('contratos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('numero_contrato', 20)->comment('<PREFIJO_SUCURSAL><YY><LETRA_FRECUENCIA><consecutivo ≥4 dígitos>, p. ej. ORI26S0001; Créditos lo reutiliza');
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->unsignedBigInteger('condiciones_aprobadas_id');
            $table->foreignId('plantilla_contrato_id')->constrained('plantillas_contrato')->restrictOnDelete();
            $table->string('version_plantilla', 30);
            $table->boolean('plantilla_ejemplo');
            $table->string('numero_reca', 60)->nullable()->comment('Registro de Contratos de Adhesión (CONDUSEF); Productos aún no lo modela');
            $table->foreignId('documento_generado_id')->constrained('documentos_generados')->restrictOnDelete();
            $table->char('hash_sha256', 64);
            $table->string('disco', 30);
            $table->string('ruta', 500)->comment('empresas/{uuid}/contratos/...');
            $table->string('estado', 20)->default('generado')->comment('generado, firmado, cancelado');
            $table->foreignId('generado_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('generado_en');
            $table->timestampTz('firmado_en')->nullable();
            $table->timestampTz('cancelado_en')->nullable();
            $table->string('motivo_cancelacion', 500)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'numero_contrato']);
            $table->unique(['id', 'empresa_id']);
            $table->index(['empresa_id', 'solicitud_credito_id']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
            $table->foreign(['condiciones_aprobadas_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('condiciones_aprobadas')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE contratos ADD CONSTRAINT contratos_chk CHECK (estado IN ('generado','firmado','cancelado') AND hash_sha256 ~ '^[0-9a-f]{64}$' AND ruta LIKE 'empresas/%/contratos/%'
            AND (estado <> 'firmado' OR firmado_en IS NOT NULL) AND ((estado = 'cancelado') = (cancelado_en IS NOT NULL)))");
        DB::statement("ALTER TABLE contratos ADD CONSTRAINT contratos_numero_chk CHECK (numero_contrato ~ '^[A-Z]{3}[0-9]{2}[A-Z][0-9]{4,}$')");
        // Búsqueda por prefijo / ILIKE (pg_trgm se habilita en la migración del núcleo).
        DB::statement('CREATE INDEX contratos_numero_trgm ON contratos USING gin (numero_contrato gin_trgm_ops)');
        DB::statement("CREATE UNIQUE INDEX contratos_vigente_uq ON contratos (empresa_id, solicitud_credito_id) WHERE estado <> 'cancelado'");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION originacion_proteger_contrato() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Los contratos no se eliminan: se cancelan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF (to_jsonb(NEW) - 'estado' - 'firmado_en' - 'cancelado_en' - 'motivo_cancelacion' - 'updated_at')
                   IS DISTINCT FROM (to_jsonb(OLD) - 'estado' - 'firmado_en' - 'cancelado_en' - 'motivo_cancelacion' - 'updated_at')
                   OR OLD.estado = 'cancelado'
                   OR (OLD.estado = 'firmado' AND NEW.estado NOT IN ('firmado','cancelado'))
                   OR (OLD.firmado_en IS NOT NULL AND NEW.firmado_en IS DISTINCT FROM OLD.firmado_en) THEN
                    RAISE EXCEPTION 'Contrato %: documento, hash y referencias son inmutables', OLD.numero_contrato USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER contratos_proteger BEFORE UPDATE OR DELETE ON contratos
                FOR EACH ROW EXECUTE FUNCTION originacion_proteger_contrato();
        SQL);

        Schema::create('firmas_contrato', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('contrato_id');
            $table->foreignId('persona_id')->nullable()->constrained('personas')->restrictOnDelete()->comment('Firmante (titular, aval, representante)');
            $table->foreignId('usuario_id')->nullable()->constrained('users')->restrictOnDelete()->comment('Firmante por la empresa');
            $table->string('rol', 20)->comment('titular, aval, representante, empresa');
            $table->string('metodo', 20)->comment('autografa, electronica (pendiente de proveedor)');
            $table->timestampTz('firmado_en');
            $table->jsonb('evidencia')->nullable()->comment('documento_uuid del escaneo, ip, dispositivo; sin PII completa');
            $table->foreignId('registrada_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->nullable();

            $table->index(['empresa_id', 'contrato_id']);
            $table->foreign(['contrato_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('contratos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE firmas_contrato ADD CONSTRAINT firmas_contrato_chk CHECK (rol IN ('titular','aval','representante','empresa') AND metodo IN ('autografa','electronica')
            AND ((rol = 'empresa' AND usuario_id IS NOT NULL) OR (rol <> 'empresa' AND persona_id IS NOT NULL)))");
        DB::statement('CREATE UNIQUE INDEX firmas_contrato_firmante_uq ON firmas_contrato (contrato_id, rol, coalesce(persona_id, 0), coalesce(usuario_id, 0))');
        DB::statement("CREATE UNIQUE INDEX firmas_contrato_empresa_uq ON firmas_contrato (contrato_id) WHERE rol = 'empresa'");
        DB::unprepared('CREATE TRIGGER firmas_contrato_inmutable BEFORE UPDATE OR DELETE ON firmas_contrato FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();');
    }

    public function down(): void
    {
        Schema::dropIfExists('firmas_contrato');
        Schema::dropIfExists('contratos');
        DB::unprepared('DROP FUNCTION IF EXISTS originacion_proteger_contrato()');
        foreach (['plantillas_contrato', 'tabla_preliminar_conceptos', 'tabla_preliminar_cuotas', 'conceptos_condiciones_aprobadas', 'condiciones_aprobadas'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
