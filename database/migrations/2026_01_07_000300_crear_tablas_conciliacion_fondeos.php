<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Tesorería — conciliación bancaria, fondeos y remesas.
 *
 *  - conciliaciones_bancarias: grupo de conciliación (conciliado / deshecha) o excepción
 *    (ambigüedad que exige decisión humana: excepcion / resuelta).
 *  - partidas_conciliacion: lado movimiento bancario + lado operación interna polimórfica
 *    (pago, desembolso, remesa, fondeo, deposito_caja…: tipo + id + uuid). Un movimiento y una
 *    operación pertenecen como máximo a UNA conciliación activa (índices únicos parciales).
 *  - fondeos (tesorería → sucursal/caja/cuenta) y remesas (sucursal/caja → banco): máquina de
 *    estados solicitado → autorizado → enviado → recibido | rechazado | cancelado, con
 *    autorización dual y segregación reforzadas por CHECK.
 *  - historial_traslados_tesoreria: historial inmutable de transiciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conciliaciones_bancarias', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('cuenta_bancaria_id');
            $table->string('estado', 12)->comment('conciliado | deshecha | excepcion | resuelta');
            $table->string('metodo', 12)->comment('referencia | monto_fecha | manual');
            $table->unsignedBigInteger('movimiento_bancario_id')->nullable()->comment('Solo excepciones: movimiento con candidatos ambiguos');
            $table->string('motivo_excepcion', 300)->nullable();
            $table->jsonb('candidatos')->nullable()->comment('Excepción: operaciones candidatas (tipo, uuid, monto, fecha)');
            $table->decimal('total_movimientos', 24, 2)->default(0);
            $table->decimal('total_operaciones', 24, 2)->default(0);
            $table->foreignId('conciliado_por')->nullable()->constrained('users')->nullOnDelete()->comment('NULL = automática');
            $table->foreignId('deshecha_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('deshecha_en')->nullable();
            $table->string('motivo', 500)->nullable();
            $table->unsignedBigInteger('resuelta_por_conciliacion_id')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'cuenta_bancaria_id', 'estado']);
            $table->foreign(['empresa_id', 'cuenta_bancaria_id'])->references(['empresa_id', 'id'])->on('cuentas_bancarias')->restrictOnDelete();
            $table->foreign(['empresa_id', 'movimiento_bancario_id'])->references(['empresa_id', 'id'])->on('movimientos_bancarios')->restrictOnDelete();
            $table->foreign('resuelta_por_conciliacion_id')->references('id')->on('conciliaciones_bancarias')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE conciliaciones_bancarias ADD CONSTRAINT conciliaciones_estado_chk CHECK (estado IN ('conciliado','deshecha','excepcion','resuelta'))");
        DB::statement("ALTER TABLE conciliaciones_bancarias ADD CONSTRAINT conciliaciones_metodo_chk CHECK (metodo IN ('referencia','monto_fecha','manual'))");
        DB::statement("ALTER TABLE conciliaciones_bancarias ADD CONSTRAINT conciliaciones_excepcion_chk CHECK ((estado IN ('excepcion','resuelta')) = (movimiento_bancario_id IS NOT NULL))");
        DB::statement("ALTER TABLE conciliaciones_bancarias ADD CONSTRAINT conciliaciones_cuadre_chk CHECK (estado NOT IN ('conciliado','deshecha') OR total_movimientos = total_operaciones)");
        DB::statement("ALTER TABLE conciliaciones_bancarias ADD CONSTRAINT conciliaciones_deshecha_chk CHECK ((estado = 'deshecha') = (deshecha_en IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX conciliaciones_excepcion_abierta_unica ON conciliaciones_bancarias (movimiento_bancario_id) WHERE estado = 'excepcion'");

        Schema::create('partidas_conciliacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('conciliacion_id')->constrained('conciliaciones_bancarias')->restrictOnDelete();
            $table->string('lado', 10)->comment('movimiento | operacion');
            $table->unsignedBigInteger('movimiento_bancario_id')->nullable();
            $table->string('operacion_tipo', 40)->nullable()->comment('pago | desembolso | remesa | fondeo | deposito_caja …');
            $table->unsignedBigInteger('operacion_id')->nullable();
            $table->uuid('operacion_uuid')->nullable();
            $table->decimal('monto', 24, 2);
            $table->boolean('activa')->default(true);
            $table->timestampsTz();

            $table->index(['empresa_id', 'conciliacion_id']);
            $table->index(['empresa_id', 'operacion_tipo', 'operacion_uuid']);
            $table->foreign(['empresa_id', 'movimiento_bancario_id'])->references(['empresa_id', 'id'])->on('movimientos_bancarios')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE partidas_conciliacion ADD CONSTRAINT partidas_conciliacion_lado_chk CHECK ((lado = 'movimiento' AND movimiento_bancario_id IS NOT NULL AND operacion_tipo IS NULL) OR (lado = 'operacion' AND movimiento_bancario_id IS NULL AND operacion_tipo IS NOT NULL AND operacion_uuid IS NOT NULL))");
        DB::statement('ALTER TABLE partidas_conciliacion ADD CONSTRAINT partidas_conciliacion_monto_chk CHECK (monto > 0)');
        DB::statement("CREATE UNIQUE INDEX partidas_conciliacion_movimiento_activo ON partidas_conciliacion (movimiento_bancario_id) WHERE activa AND lado = 'movimiento'");
        DB::statement("CREATE UNIQUE INDEX partidas_conciliacion_operacion_activa ON partidas_conciliacion (empresa_id, operacion_tipo, operacion_uuid) WHERE activa AND lado = 'operacion'");
        // Las partidas no se borran ni se editan: solo pueden desactivarse al deshacer la conciliación.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION tesoreria_partidas_conciliacion_proteger() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'partidas_conciliacion: no se permite borrar (id %)', OLD.id;
                END IF;
                IF NOT (OLD.activa AND NOT NEW.activa)
                   OR (NEW.empresa_id, NEW.conciliacion_id, NEW.lado, NEW.movimiento_bancario_id, NEW.operacion_tipo, NEW.operacion_id, NEW.operacion_uuid, NEW.monto)
                      IS DISTINCT FROM
                      (OLD.empresa_id, OLD.conciliacion_id, OLD.lado, OLD.movimiento_bancario_id, OLD.operacion_tipo, OLD.operacion_id, OLD.operacion_uuid, OLD.monto) THEN
                    RAISE EXCEPTION 'partidas_conciliacion: solo se permite desactivar una partida activa';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER partidas_conciliacion_proteger BEFORE UPDATE OR DELETE ON partidas_conciliacion
                FOR EACH ROW EXECUTE FUNCTION tesoreria_partidas_conciliacion_proteger();
        SQL);

        foreach (['fondeos', 'remesas'] as $tabla) {
            Schema::create($tabla, function (Blueprint $table) use ($tabla) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
                $table->string('folio', 30);

                if ($tabla === 'fondeos') {
                    $table->unsignedBigInteger('cuenta_bancaria_origen_id')->comment('Cuenta de tesorería que fondea');
                    $table->string('destino_tipo', 20)->comment('sucursal | caja | cuenta_bancaria');
                    $table->unsignedBigInteger('destino_sucursal_id')->nullable();
                    $table->unsignedBigInteger('destino_caja_id')->nullable()->comment('cajas.id (dominio Caja; FK pendiente)');
                    $table->uuid('destino_caja_uuid')->nullable();
                    $table->unsignedBigInteger('destino_cuenta_bancaria_id')->nullable();
                } else {
                    $table->string('origen_tipo', 20)->comment('sucursal | caja');
                    $table->unsignedBigInteger('origen_sucursal_id');
                    $table->unsignedBigInteger('origen_caja_id')->nullable()->comment('cajas.id (dominio Caja; FK pendiente)');
                    $table->uuid('origen_caja_uuid')->nullable();
                    $table->unsignedBigInteger('destino_cuenta_bancaria_id')->comment('Cuenta bancaria concentradora');
                }

                $table->decimal('monto', 24, 2);
                $table->char('moneda', 3)->default('MXN');
                $table->string('medio', 20)->comment('transferencia | efectivo | cheque | deposito');
                $table->string('estado', 12)->default('solicitado');
                $table->boolean('requiere_dual')->default(false);
                $table->string('concepto', 300)->nullable();
                $table->string('referencia', 100)->nullable()->comment('Referencia bancaria / guía de traslado');
                $table->date('fecha_valor')->nullable()->comment('Fecha de envío (negocio)');
                $table->jsonb('evidencia')->nullable()->comment('Metadatos de comprobantes (folio, hash, ruta); nunca el archivo');
                $table->foreignId('solicitado_por')->constrained('users')->restrictOnDelete();
                $table->foreignId('primer_autorizador_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestampTz('primera_autorizacion_en')->nullable();
                $table->foreignId('autorizado_por')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestampTz('autorizado_en')->nullable();
                $table->foreignId('enviado_por')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestampTz('enviado_en')->nullable();
                $table->foreignId('recibido_por')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestampTz('recibido_en')->nullable();
                $table->foreignId('rechazado_por')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('cancelado_por')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestampTz('finalizado_en')->nullable()->comment('Rechazo o cancelación');
                $table->string('motivo', 500)->nullable();
                $table->timestampsTz();

                $table->unique(['empresa_id', 'id']);
                $table->unique(['empresa_id', 'folio']);
                $table->index(['empresa_id', 'estado']);

                if ($tabla === 'fondeos') {
                    $table->index(['empresa_id', 'destino_sucursal_id']);
                    $table->foreign(['empresa_id', 'cuenta_bancaria_origen_id'])->references(['empresa_id', 'id'])->on('cuentas_bancarias')->restrictOnDelete();
                    $table->foreign(['empresa_id', 'destino_sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
                    $table->foreign(['empresa_id', 'destino_cuenta_bancaria_id'])->references(['empresa_id', 'id'])->on('cuentas_bancarias')->restrictOnDelete();
                } else {
                    $table->index(['empresa_id', 'origen_sucursal_id']);
                    $table->foreign(['empresa_id', 'origen_sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
                    $table->foreign(['empresa_id', 'destino_cuenta_bancaria_id'])->references(['empresa_id', 'id'])->on('cuentas_bancarias')->restrictOnDelete();
                }
            });

            DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_monto_chk CHECK (monto > 0)");
            DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_estado_chk CHECK (estado IN ('solicitado','autorizado','enviado','recibido','rechazado','cancelado'))");
            DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_medio_chk CHECK (medio IN ('transferencia','efectivo','cheque','deposito'))");
            // Segregación: nadie autoriza lo propio ni confirma la recepción de lo que envió.
            DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_segregacion_chk CHECK ((autorizado_por IS NULL OR autorizado_por <> solicitado_por) AND (primer_autorizador_id IS NULL OR primer_autorizador_id <> solicitado_por) AND (recibido_por IS NULL OR recibido_por <> enviado_por))");
            // Autorización dual: dos autorizadores distintos antes de pasar a autorizado.
            DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_dual_chk CHECK (NOT requiere_dual OR autorizado_por IS NULL OR (primer_autorizador_id IS NOT NULL AND primer_autorizador_id <> autorizado_por))");
            DB::statement("ALTER TABLE {$tabla} ADD CONSTRAINT {$tabla}_flujo_chk CHECK (
                (estado NOT IN ('autorizado','enviado','recibido') OR autorizado_por IS NOT NULL) AND
                (estado NOT IN ('enviado','recibido') OR enviado_por IS NOT NULL) AND
                (estado <> 'recibido' OR recibido_por IS NOT NULL) AND
                (estado NOT IN ('rechazado','cancelado') OR finalizado_en IS NOT NULL)
            )");
        }

        DB::statement(<<<'SQL'
            ALTER TABLE fondeos ADD CONSTRAINT fondeos_destino_chk CHECK (
                (destino_tipo = 'sucursal'        AND destino_sucursal_id IS NOT NULL AND destino_cuenta_bancaria_id IS NULL) OR
                (destino_tipo = 'caja'            AND destino_sucursal_id IS NOT NULL AND destino_caja_uuid IS NOT NULL AND destino_cuenta_bancaria_id IS NULL) OR
                (destino_tipo = 'cuenta_bancaria' AND destino_cuenta_bancaria_id IS NOT NULL AND destino_cuenta_bancaria_id <> cuenta_bancaria_origen_id)
            )
        SQL);
        DB::statement("ALTER TABLE remesas ADD CONSTRAINT remesas_origen_chk CHECK ((origen_tipo = 'sucursal') OR (origen_tipo = 'caja' AND origen_caja_uuid IS NOT NULL))");

        Schema::create('historial_traslados_tesoreria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('traslado_tipo', 10)->comment('fondeo | remesa');
            $table->unsignedBigInteger('traslado_id');
            $table->string('estado_anterior', 12)->nullable();
            $table->string('estado_nuevo', 12);
            $table->string('accion', 30);
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo', 500)->nullable();
            $table->jsonb('metadatos')->nullable();
            $table->timestampTz('ocurrido_en')->useCurrent();

            $table->index(['empresa_id', 'traslado_tipo', 'traslado_id']);
        });
        DB::statement("ALTER TABLE historial_traslados_tesoreria ADD CONSTRAINT historial_traslados_tipo_chk CHECK (traslado_tipo IN ('fondeo','remesa'))");
        DB::statement('CREATE TRIGGER historial_traslados_tesoreria_inmutable BEFORE UPDATE OR DELETE ON historial_traslados_tesoreria FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');
    }

    public function down(): void
    {
        Schema::dropIfExists('historial_traslados_tesoreria');
        Schema::dropIfExists('remesas');
        Schema::dropIfExists('fondeos');
        Schema::dropIfExists('partidas_conciliacion');
        DB::statement('DROP FUNCTION IF EXISTS tesoreria_partidas_conciliacion_proteger()');
        Schema::dropIfExists('conciliaciones_bancarias');
    }
};
