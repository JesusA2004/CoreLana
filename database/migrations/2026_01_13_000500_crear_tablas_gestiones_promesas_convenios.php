<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cobranza (1/3): gestiones, promesas de pago y convenios de pago (docs/cobranza.md).
 *
 *  - resultados_gestion: catálogo configurable por empresa (contactado, no_localizado, promesa…).
 *  - gestiones_cobranza: bitácora INMUTABLE de cada gestión (canal, resultado, geolocalización,
 *    visita de Rutas, offline + uuid_cliente único por empresa = idempotencia de la app).
 *  - promesas_pago: pendiente → cumplida | parcial | incumplida | cancelada (trigger de transiciones;
 *    un estado final no cambia). Una sola promesa PENDIENTE por crédito (índice único parcial).
 *  - historial_promesas_pago / historial_convenios_pago: inmutables.
 *  - convenios_pago (+ pagos_convenio): acuerdo ligero SIN reestructurar el crédito:
 *    pendiente_autorizacion → vigente → cumplido | roto; pendiente/vigente → cancelado | escalado.
 *    Quien autoriza ≠ quien crea (CHECK).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resultados_gestion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40);
            $table->string('nombre', 120);
            $table->boolean('es_contacto')->default(false)->comment('Hubo contacto con el titular');
            $table->boolean('requiere_promesa')->default(false)->comment('La app debe capturar una promesa');
            $table->boolean('requiere_siguiente_accion')->default(false);
            $table->boolean('activo')->default(true);
            $table->unsignedSmallInteger('orden')->default(100);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
            $table->unique(['empresa_id', 'id']);
        });
        DB::statement("ALTER TABLE resultados_gestion ADD CONSTRAINT resultados_gestion_clave_chk CHECK (clave ~ '^[a-z][a-z0-9_]*$')");

        Schema::create('gestiones_cobranza', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->foreignId('gestor_id')->constrained('users')->restrictOnDelete()->comment('Quien gestionó (KPI por persona)');
            $table->unsignedBigInteger('sucursal_id');
            $table->unsignedBigInteger('ruta_id')->nullable();
            $table->unsignedBigInteger('cobertura_id')->nullable()->comment('Cobertura de volante vigente al gestionar');
            $table->string('canal', 20);
            $table->unsignedBigInteger('resultado_id');
            $table->string('resultado_clave', 40)->comment('Copia de la clave del catálogo al registrar');
            $table->string('comentario', 2000)->nullable();
            $table->geography('ubicacion', 'point', 4326)->nullable();
            $table->decimal('precision_metros', 10, 2)->nullable();
            $table->unsignedBigInteger('visita_campo_id')->nullable()->comment('Visita de Rutas ligada (gestión en campo)');
            $table->timestampTz('fecha_gestion')->comment('Cuándo ocurrió (hora del dispositivo corregida si fue offline)');
            $table->timestampTz('registrado_en')->useCurrent()->comment('Cuándo entró al servidor');
            $table->boolean('offline')->default(false);
            $table->uuid('uuid_cliente')->nullable()->comment('uuid generado por la app (idempotencia)');
            $table->unsignedBigInteger('operacion_offline_id')->nullable()->comment('operaciones_offline (Sincronización), sin FK');
            $table->string('siguiente_accion', 40)->nullable();
            $table->date('siguiente_accion_fecha')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'uuid_cliente']);
            $table->index(['empresa_id', 'credito_id', 'fecha_gestion']);
            $table->index(['empresa_id', 'gestor_id', 'fecha_gestion']);
            $table->index(['empresa_id', 'siguiente_accion_fecha']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cobertura_id'])->references(['empresa_id', 'id'])->on('coberturas_ruta')->restrictOnDelete();
            $table->foreign(['empresa_id', 'resultado_id'])->references(['empresa_id', 'id'])->on('resultados_gestion')->restrictOnDelete();
            $table->foreign(['empresa_id', 'visita_campo_id'])->references(['empresa_id', 'id'])->on('visitas_campo')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE gestiones_cobranza ADD CONSTRAINT gestiones_cobranza_chk CHECK (
            canal IN ('visita','llamada','whatsapp_manual','sms','correo','oficina')
            AND (precision_metros IS NULL OR precision_metros >= 0)
            AND (NOT offline OR uuid_cliente IS NOT NULL))");
        DB::statement('CREATE INDEX gestiones_cobranza_ubicacion_gist ON gestiones_cobranza USING gist (ubicacion)');
        DB::unprepared('CREATE TRIGGER gestiones_cobranza_inmutable BEFORE UPDATE OR DELETE ON gestiones_cobranza FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();');

        Schema::create('promesas_pago', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->unsignedBigInteger('gestion_id')->nullable();
            $table->unsignedBigInteger('cuota_id')->nullable()->comment('Cuota objetivo (opcional)');
            $table->unsignedBigInteger('sucursal_id');
            $table->decimal('monto', 24, 2);
            $table->date('fecha_registro')->comment('Fecha de negocio (zona de la empresa) en que se pactó: inicio de la ventana');
            $table->date('fecha_compromiso');
            $table->unsignedSmallInteger('dias_tolerancia')->comment('Copia de la configuración al registrar');
            $table->string('estado', 15)->default('pendiente');
            $table->decimal('monto_pagado', 24, 2)->default(0)->comment('Pagado en la ventana al evaluar');
            $table->string('canal', 20);
            $table->string('comentario', 1000)->nullable();
            $table->foreignId('registrada_por')->constrained('users')->restrictOnDelete();
            $table->boolean('offline')->default(false);
            $table->uuid('uuid_cliente')->nullable();
            $table->timestampTz('evaluada_en')->nullable();
            $table->foreignId('cancelada_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('motivo_cancelacion', 500)->nullable();
            $table->timestampTz('recordatorio_enviado_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'uuid_cliente']);
            $table->index(['empresa_id', 'estado', 'fecha_compromiso']);
            $table->index(['empresa_id', 'credito_id']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'gestion_id'])->references(['empresa_id', 'id'])->on('gestiones_cobranza')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cuota_id'])->references(['empresa_id', 'id'])->on('cuotas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE promesas_pago ADD CONSTRAINT promesas_pago_chk CHECK (
            monto > 0 AND monto_pagado >= 0 AND fecha_compromiso >= fecha_registro
            AND estado IN ('pendiente','cumplida','parcial','incumplida','cancelada')
            AND canal IN ('visita','llamada','whatsapp_manual','sms','correo','oficina','app')
            AND ((estado = 'cancelada') = (motivo_cancelacion IS NOT NULL))
            AND (estado IN ('pendiente','cancelada') OR evaluada_en IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX promesas_pago_una_pendiente_uq ON promesas_pago (credito_id) WHERE estado = 'pendiente'");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION cobranza_proteger_promesa() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las promesas de pago no se eliminan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado <> 'pendiente' THEN
                    IF (to_jsonb(NEW) - 'recordatorio_enviado_en' - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'recordatorio_enviado_en' - 'updated_at') THEN
                        RAISE EXCEPTION 'La promesa % ya fue resuelta (%)', OLD.id, OLD.estado USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF (to_jsonb(NEW) - 'estado' - 'monto_pagado' - 'evaluada_en' - 'cancelada_por' - 'motivo_cancelacion' - 'recordatorio_enviado_en' - 'updated_at')
                   IS DISTINCT FROM (to_jsonb(OLD) - 'estado' - 'monto_pagado' - 'evaluada_en' - 'cancelada_por' - 'motivo_cancelacion' - 'recordatorio_enviado_en' - 'updated_at') THEN
                    RAISE EXCEPTION 'Los datos pactados de la promesa % son inmutables', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER promesas_pago_proteger BEFORE UPDATE OR DELETE ON promesas_pago FOR EACH ROW EXECUTE FUNCTION cobranza_proteger_promesa();
        SQL);

        Schema::create('historial_promesas_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('promesa_id');
            $table->string('estado_anterior', 15)->nullable();
            $table->string('estado_nuevo', 15);
            $table->decimal('monto_pagado', 24, 2)->default(0);
            $table->string('motivo', 500)->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['empresa_id', 'promesa_id']);
            $table->foreign(['empresa_id', 'promesa_id'])->references(['empresa_id', 'id'])->on('promesas_pago')->restrictOnDelete();
        });
        DB::unprepared('CREATE TRIGGER historial_promesas_pago_inmutable BEFORE UPDATE OR DELETE ON historial_promesas_pago FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();');

        Schema::create('convenios_pago', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 30);
            $table->unsignedBigInteger('credito_id');
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->unsignedBigInteger('sucursal_id');
            $table->decimal('monto_total', 24, 2);
            $table->unsignedSmallInteger('numero_pagos');
            $table->date('fecha_inicio')->comment('Inicio de la ventana de pagos que cuentan');
            $table->unsignedSmallInteger('dias_tolerancia');
            $table->string('estado', 25)->default('pendiente_autorizacion');
            $table->string('motivo', 1000);
            $table->foreignId('creado_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('autorizado_en')->nullable();
            $table->uuid('documento_uuid')->nullable()->comment('documentos_generados (Núcleo)');
            $table->timestampTz('cumplido_en')->nullable();
            $table->timestampTz('roto_en')->nullable();
            $table->foreignId('cancelado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('cancelado_en')->nullable();
            $table->string('motivo_cancelacion', 500)->nullable();
            $table->uuid('solicitud_reestructura_uuid')->nullable()->comment('Reestructuras: escalamiento formal');
            $table->timestampTz('escalado_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado']);
            $table->index(['empresa_id', 'credito_id']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE convenios_pago ADD CONSTRAINT convenios_pago_chk CHECK (
            monto_total > 0 AND numero_pagos >= 1
            AND estado IN ('pendiente_autorizacion','vigente','cumplido','roto','cancelado','escalado')
            AND (autorizado_por IS NULL OR autorizado_por <> creado_por)
            AND (estado IN ('pendiente_autorizacion','cancelado') OR autorizado_por IS NOT NULL OR estado = 'escalado')
            AND (estado <> 'escalado' OR solicitud_reestructura_uuid IS NOT NULL)
            AND (estado <> 'cancelado' OR cancelado_por IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX convenios_pago_uno_vigente_uq ON convenios_pago (credito_id) WHERE estado IN ('pendiente_autorizacion','vigente')");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION cobranza_proteger_convenio() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Los convenios de pago no se eliminan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado IN ('cumplido','roto','cancelado','escalado') THEN
                    RAISE EXCEPTION 'El convenio % ya terminó (%)', OLD.id, OLD.estado USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NOT ((OLD.estado = NEW.estado)
                    OR (OLD.estado = 'pendiente_autorizacion' AND NEW.estado IN ('vigente','cancelado','escalado'))
                    OR (OLD.estado = 'vigente' AND NEW.estado IN ('cumplido','roto','cancelado','escalado'))) THEN
                    RAISE EXCEPTION 'Transición de convenio inválida: % → %', OLD.estado, NEW.estado USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF (to_jsonb(NEW) - 'estado' - 'autorizado_por' - 'autorizado_en' - 'documento_uuid' - 'cumplido_en' - 'roto_en' - 'cancelado_por' - 'cancelado_en' - 'motivo_cancelacion' - 'solicitud_reestructura_uuid' - 'escalado_en' - 'updated_at')
                   IS DISTINCT FROM (to_jsonb(OLD) - 'estado' - 'autorizado_por' - 'autorizado_en' - 'documento_uuid' - 'cumplido_en' - 'roto_en' - 'cancelado_por' - 'cancelado_en' - 'motivo_cancelacion' - 'solicitud_reestructura_uuid' - 'escalado_en' - 'updated_at') THEN
                    RAISE EXCEPTION 'Los términos del convenio % son inmutables', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER convenios_pago_proteger BEFORE UPDATE OR DELETE ON convenios_pago FOR EACH ROW EXECUTE FUNCTION cobranza_proteger_convenio();
        SQL);

        Schema::create('pagos_convenio', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('convenio_id');
            $table->unsignedSmallInteger('numero');
            $table->date('fecha');
            $table->decimal('monto', 24, 2);
            $table->string('estado', 12)->default('pendiente');
            $table->decimal('monto_cubierto', 24, 2)->default(0);
            $table->timestampTz('evaluado_en')->nullable();
            $table->timestampsTz();

            $table->unique(['convenio_id', 'numero']);
            $table->index(['empresa_id', 'estado', 'fecha']);
            $table->foreign(['empresa_id', 'convenio_id'])->references(['empresa_id', 'id'])->on('convenios_pago')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE pagos_convenio ADD CONSTRAINT pagos_convenio_chk CHECK (monto > 0 AND numero >= 1 AND monto_cubierto >= 0
            AND estado IN ('pendiente','cumplido','incumplido'))");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION cobranza_proteger_pago_convenio() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'El calendario del convenio no se elimina' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.fecha IS DISTINCT FROM OLD.fecha OR NEW.monto IS DISTINCT FROM OLD.monto OR NEW.numero IS DISTINCT FROM OLD.numero OR NEW.convenio_id IS DISTINCT FROM OLD.convenio_id THEN
                    RAISE EXCEPTION 'El calendario acordado es inmutable' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado <> 'pendiente' AND NEW.estado IS DISTINCT FROM OLD.estado THEN
                    RAISE EXCEPTION 'El pago % del convenio ya fue evaluado', OLD.numero USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER pagos_convenio_proteger BEFORE UPDATE OR DELETE ON pagos_convenio FOR EACH ROW EXECUTE FUNCTION cobranza_proteger_pago_convenio();
        SQL);

        Schema::create('historial_convenios_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('convenio_id');
            $table->string('estado_anterior', 25)->nullable();
            $table->string('estado_nuevo', 25);
            $table->string('motivo', 500)->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['empresa_id', 'convenio_id']);
            $table->foreign(['empresa_id', 'convenio_id'])->references(['empresa_id', 'id'])->on('convenios_pago')->restrictOnDelete();
        });
        DB::unprepared('CREATE TRIGGER historial_convenios_pago_inmutable BEFORE UPDATE OR DELETE ON historial_convenios_pago FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();');
    }

    public function down(): void
    {
        Schema::dropIfExists('historial_convenios_pago');
        Schema::dropIfExists('pagos_convenio');
        Schema::dropIfExists('convenios_pago');
        Schema::dropIfExists('historial_promesas_pago');
        Schema::dropIfExists('promesas_pago');
        Schema::dropIfExists('gestiones_cobranza');
        Schema::dropIfExists('resultados_gestion');
        DB::statement('DROP FUNCTION IF EXISTS cobranza_proteger_promesa()');
        DB::statement('DROP FUNCTION IF EXISTS cobranza_proteger_convenio()');
        DB::statement('DROP FUNCTION IF EXISTS cobranza_proteger_pago_convenio()');
    }
};
