<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Caja: cajas (puntos de operación de efectivo), denominaciones, sesiones de caja,
 * movimientos inmutables, transferencias entre cajas, arqueos, cortes, diferencias y
 * comprobantes con bitácora de reimpresión. Ver docs/caja.md.
 *
 * Garantías en PostgreSQL (además del servicio):
 *  - Una sola sesión viva (abierta/en_corte) por caja: índice único parcial.
 *  - Una sola sesión viva por usuario cuando la caja lo exige (exclusiva_usuario).
 *  - movimientos_caja, arqueos, cortes, historial, comprobantes y reimpresiones: inmutables
 *    (corelana_prohibir_modificacion; movimientos_caja con corelana_prohibir_modificacion_salvo_corte,
 *    que solo admite asignar corte_id una vez). Correcciones = movimiento 'reverso' que referencia al original.
 *  - Solo se insertan movimientos en sesiones vivas de la MISMA caja y empresa (trigger).
 *  - Montos NUMERIC(24,2) > 0; tipo y naturaleza coherentes (CHECK).
 *  - Ciclo estricto por caja apertura -> cierre -> apertura... (cajas.ultimo_evento_ciclo +
 *    sesion_vigente_id + numero_ciclo consecutivo; triggers caja_validar_ciclo / caja_validar_sesion_nueva).
 *  - Ninguna sesión se cierra con efectivo: el efectivo contado se ENTREGA a una coordinadora
 *    (entregas_efectivo, regla de dos personas) y queda en una bóveda; saldo final 0 o el fondo fijo
 *    si la caja lo conserva (trigger caja_validar_cierre_sesion).
 *  - Encargado único vigente por caja (asignaciones_caja, historial sin sobrescribir).
 */
return new class extends Migration
{
    private const INMUTABLES = [
        'arqueos_caja', 'arqueo_denominaciones', 'historial_sesiones_caja',
        'cortes_caja', 'comprobantes_caja', 'reimpresiones_comprobantes_caja', 'entrega_denominaciones',
    ];

    public function up(): void
    {
        Schema::create('denominaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->char('moneda', 3);
            $table->string('tipo', 10)->comment('billete | moneda');
            $table->decimal('valor', 24, 2);
            $table->boolean('activa')->default(true);
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'moneda', 'tipo', 'valor']);
            $table->unique(['empresa_id', 'id']);
        });
        DB::statement("ALTER TABLE denominaciones ADD CONSTRAINT denominaciones_chk CHECK (valor > 0 AND tipo IN ('billete','moneda') AND moneda ~ '^[A-Z]{3}$')");

        Schema::create('cajas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('codigo', 40);
            $table->string('nombre', 150);
            $table->string('tipo', 15);
            $table->unsignedBigInteger('sucursal_id');
            $table->unsignedBigInteger('nodo_operativo_id')->nullable();
            $table->foreignId('responsable_usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->char('moneda', 3)->default('MXN');
            $table->decimal('limite_efectivo', 24, 2)->nullable()->comment('Alerta al rebasarlo (no bloquea)');
            $table->decimal('fondo_fijo', 24, 2)->default(0)->comment('Fondo esperado en la primera apertura (después: efectivo contado al último cierre)');
            $table->decimal('tolerancia_diferencia', 24, 2)->default(0)->comment('Diferencia de cierre que no exige autorización para cerrar');
            $table->boolean('permite_desembolsos')->default(false);
            $table->boolean('permite_pagos')->default(true);
            $table->boolean('una_sesion_por_usuario')->default(true);
            $table->boolean('requiere_dispositivo_autorizado')->default(false);
            $table->string('cuenta_contable_efectivo', 40)->default('1.1.01')->comment('Código de cuenta de efectivo en el catálogo vigente (las bóvedas pueden usar una subcuenta)');
            $table->string('modalidad', 10)->default('fija')->comment('fija | movil (tipo indica el propósito)');
            $table->boolean('conserva_fondo_fijo')->default(false)->comment('true: al cerrar se queda el fondo fijo; false: entrega total, saldo final 0');
            $table->boolean('requiere_ciclo_diario')->default(true)->comment('La sesión vence al cambiar la fecha operativa: debe cerrarse antes de operar otro día');
            $table->unsignedBigInteger('sesion_vigente_id')->nullable()->comment('Sesión del ciclo abierto (null = caja cerrada)');
            $table->string('ultimo_evento_ciclo', 10)->nullable()->comment('apertura | cierre (null = nunca abierta)');
            $table->unsignedInteger('ultimo_numero_ciclo')->default(0);
            $table->boolean('es_provisional')->default(false)->comment('Caja creada automáticamente para un usuario sin caja que cobró (ADR 0006): requiere revisión del supervisor');
            $table->string('estado', 15)->default('activa');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'codigo']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'sucursal_id']);
            $table->index(['empresa_id', 'nodo_operativo_id']);
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'nodo_operativo_id'])->references(['empresa_id', 'id'])->on('nodos_operativos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE cajas ADD CONSTRAINT cajas_tipo_chk CHECK (tipo IN ('sucursal','nodo_fijo','movil','gestor','tesoreria','principal','auxiliar','boveda'))");
        DB::statement("ALTER TABLE cajas ADD CONSTRAINT cajas_modalidad_chk CHECK (modalidad IN ('fija','movil'))");
        DB::statement("ALTER TABLE cajas ADD CONSTRAINT cajas_ciclo_chk CHECK ((ultimo_evento_ciclo IS NULL AND ultimo_numero_ciclo = 0 AND sesion_vigente_id IS NULL) OR (ultimo_evento_ciclo IN ('apertura','cierre') AND ultimo_numero_ciclo > 0 AND (ultimo_evento_ciclo = 'apertura') = (sesion_vigente_id IS NOT NULL)))");
        DB::statement("ALTER TABLE cajas ADD CONSTRAINT cajas_estado_chk CHECK (estado IN ('activa','suspendida','inactiva'))");
        DB::statement("ALTER TABLE cajas ADD CONSTRAINT cajas_montos_chk CHECK ((limite_efectivo IS NULL OR limite_efectivo >= 0) AND fondo_fijo >= 0 AND tolerancia_diferencia >= 0 AND moneda ~ '^[A-Z]{3}$')");

        Schema::create('dispositivos_caja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('caja_id');
            $table->unsignedBigInteger('dispositivo_id');
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['empresa_id', 'caja_id', 'dispositivo_id']);
            $table->foreign(['empresa_id', 'caja_id'])->references(['empresa_id', 'id'])->on('cajas')->cascadeOnDelete();
            $table->foreign(['empresa_id', 'dispositivo_id'])->references(['empresa_id', 'id'])->on('dispositivos')->cascadeOnDelete();
        });

        Schema::create('sesiones_caja', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('caja_id');
            $table->string('folio', 40);
            $table->unsignedInteger('numero_ciclo')->nullable()->comment('Consecutivo por caja (1, 2, 3... sin huecos); NULL en sesiones de continuidad');
            $table->boolean('es_continuidad')->default(false)->comment('ADR 0006: sesión automática para cobros/desembolsos con la caja sin sesión abierta (no entra al ciclo estricto)');
            $table->unsignedBigInteger('sesion_origen_id')->nullable()->comment('Sesión normal en corte/pendiente de entrega que originó la continuidad (si la había)');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('dispositivo_id')->nullable();
            $table->string('estado', 20)->default('abierta');
            $table->boolean('exclusiva_usuario')->default(true)->comment('Copia de la política de la caja al abrir');
            $table->date('fecha_operativa')->comment('Fecha de negocio en la zona horaria de la sucursal/empresa');
            $table->char('moneda', 3);
            $table->decimal('fondo_esperado', 24, 2);
            $table->decimal('fondo_contado', 24, 2);
            $table->foreignId('apertura_autorizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('abierta_en');
            $table->timestampTz('en_corte_desde')->nullable();
            $table->timestampTz('cerrada_en')->nullable();
            $table->foreignId('cerrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cierre_autorizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('efectivo_esperado_cierre', 24, 2)->nullable();
            $table->decimal('efectivo_contado_cierre', 24, 2)->nullable();
            $table->decimal('diferencia_cierre', 24, 2)->nullable();
            $table->decimal('efectivo_retenido', 24, 2)->nullable()->comment('Fondo fijo que se queda en la caja (0 si entrega total)');
            $table->decimal('efectivo_entregado', 24, 2)->nullable()->comment('Efectivo declarado en la entrega (contado - retenido)');
            $table->decimal('efectivo_final_cierre', 24, 2)->nullable()->comment('Saldo de efectivo tras la entrega (= retenido)');
            $table->timestampTz('pendiente_entrega_desde')->nullable();
            $table->timestampTz('cancelada_en')->nullable();
            $table->string('motivo_cancelacion', 500)->nullable();
            $table->unsignedBigInteger('corte_id')->nullable()->comment('Corte del dominio Cortes y reportes (sin FK hasta que exista)');
            $table->string('observaciones', 1000)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'folio']);
            $table->unique(['caja_id', 'numero_ciclo']);
            $table->index(['empresa_id', 'caja_id', 'fecha_operativa']);
            $table->index(['empresa_id', 'usuario_id', 'estado']);
            $table->index(['empresa_id', 'corte_id']);
            $table->foreign(['empresa_id', 'caja_id'])->references(['empresa_id', 'id'])->on('cajas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'dispositivo_id'])->references(['empresa_id', 'id'])->on('dispositivos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sesion_origen_id'])->references(['empresa_id', 'id'])->on('sesiones_caja')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE sesiones_caja ADD CONSTRAINT sesiones_caja_continuidad_chk CHECK (es_continuidad = (numero_ciclo IS NULL) AND (es_continuidad OR sesion_origen_id IS NULL))');
        DB::statement('ALTER TABLE sesiones_caja ADD COLUMN ubicacion_apertura geography(Point, 4326) NULL');
        DB::statement("ALTER TABLE sesiones_caja ADD CONSTRAINT sesiones_caja_estado_chk CHECK (estado IN ('abierta','en_corte','pendiente_entrega','cerrada','cancelada'))");
        DB::statement("ALTER TABLE sesiones_caja ADD CONSTRAINT sesiones_caja_entrega_chk CHECK (estado NOT IN ('pendiente_entrega','cerrada') OR (efectivo_contado_cierre IS NOT NULL AND efectivo_retenido IS NOT NULL AND efectivo_retenido >= 0 AND efectivo_entregado IS NOT NULL AND efectivo_entregado >= 0 AND efectivo_entregado = efectivo_contado_cierre - efectivo_retenido))");
        DB::statement("ALTER TABLE sesiones_caja ADD CONSTRAINT sesiones_caja_final_chk CHECK (estado <> 'cerrada' OR efectivo_final_cierre = efectivo_retenido)");
        DB::statement("ALTER TABLE sesiones_caja ADD CONSTRAINT sesiones_caja_pendiente_chk CHECK (estado <> 'pendiente_entrega' OR pendiente_entrega_desde IS NOT NULL)");
        DB::statement("ALTER TABLE sesiones_caja ADD CONSTRAINT sesiones_caja_cierre_chk CHECK ((estado = 'cerrada') = (cerrada_en IS NOT NULL) AND (estado <> 'cerrada' OR (efectivo_esperado_cierre IS NOT NULL AND efectivo_contado_cierre IS NOT NULL AND diferencia_cierre = efectivo_contado_cierre - efectivo_esperado_cierre)))");
        DB::statement("ALTER TABLE sesiones_caja ADD CONSTRAINT sesiones_caja_cancelada_chk CHECK ((estado = 'cancelada') = (cancelada_en IS NOT NULL))");
        DB::statement('ALTER TABLE sesiones_caja ADD CONSTRAINT sesiones_caja_fondos_chk CHECK (fondo_esperado >= 0 AND fondo_contado >= 0)');
        DB::statement("CREATE UNIQUE INDEX sesiones_caja_una_viva_por_caja ON sesiones_caja (caja_id) WHERE estado IN ('abierta','en_corte','pendiente_entrega') AND NOT es_continuidad");
        DB::statement("CREATE UNIQUE INDEX sesiones_caja_una_viva_por_usuario ON sesiones_caja (empresa_id, usuario_id) WHERE estado IN ('abierta','en_corte','pendiente_entrega') AND exclusiva_usuario AND NOT es_continuidad");
        DB::statement("CREATE UNIQUE INDEX sesiones_caja_una_continuidad_por_caja ON sesiones_caja (caja_id) WHERE estado = 'abierta' AND es_continuidad");
        // Tablero: conteo de sesiones vivas por empresa (abiertas, en corte, pendientes de entrega).
        DB::statement("CREATE INDEX sesiones_caja_vivas_idx ON sesiones_caja (empresa_id, estado) WHERE estado IN ('abierta','en_corte','pendiente_entrega')");
        DB::statement('ALTER TABLE cajas ADD CONSTRAINT cajas_sesion_vigente_fk FOREIGN KEY (empresa_id, sesion_vigente_id) REFERENCES sesiones_caja (empresa_id, id) ON DELETE RESTRICT');

        // Ciclo estricto de la caja: apertura → cierre → apertura… (la fila de la caja se bloquea en el servicio).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION caja_validar_ciclo() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.ultimo_evento_ciclo IS NOT DISTINCT FROM OLD.ultimo_evento_ciclo
                   AND NEW.sesion_vigente_id IS NOT DISTINCT FROM OLD.sesion_vigente_id
                   AND NEW.ultimo_numero_ciclo = OLD.ultimo_numero_ciclo THEN
                    RETURN NEW;
                END IF;
                IF NEW.ultimo_evento_ciclo = 'apertura' THEN
                    IF OLD.ultimo_evento_ciclo = 'apertura' THEN
                        RAISE EXCEPTION 'Ciclo de caja: apertura sobre apertura (la caja % no está cerrada)', NEW.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.ultimo_numero_ciclo <> OLD.ultimo_numero_ciclo + 1 OR NOT EXISTS (
                        SELECT 1 FROM sesiones_caja s WHERE s.id = NEW.sesion_vigente_id AND s.caja_id = NEW.id
                           AND s.numero_ciclo = NEW.ultimo_numero_ciclo AND s.estado = 'abierta') THEN
                        RAISE EXCEPTION 'Ciclo de caja: apertura inconsistente (ciclo % de la caja %)', NEW.ultimo_numero_ciclo, NEW.id USING ERRCODE = 'check_violation';
                    END IF;
                ELSIF NEW.ultimo_evento_ciclo = 'cierre' THEN
                    IF OLD.ultimo_evento_ciclo IS DISTINCT FROM 'apertura' THEN
                        RAISE EXCEPTION 'Ciclo de caja: cierre sobre cierre (la caja % no está abierta)', NEW.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.ultimo_numero_ciclo <> OLD.ultimo_numero_ciclo OR NOT EXISTS (
                        SELECT 1 FROM sesiones_caja s WHERE s.id = OLD.sesion_vigente_id AND s.estado IN ('cerrada','cancelada')) THEN
                        RAISE EXCEPTION 'Ciclo de caja: la sesión vigente de la caja % no está cerrada', NEW.id USING ERRCODE = 'check_violation';
                    END IF;
                ELSE
                    RAISE EXCEPTION 'Ciclo de caja: evento inválido' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER cajas_validar_ciclo BEFORE UPDATE ON cajas
                FOR EACH ROW EXECUTE FUNCTION caja_validar_ciclo();

            -- Una sesión nueva solo nace con la caja cerrada y con el siguiente número de ciclo.
            CREATE OR REPLACE FUNCTION caja_validar_sesion_nueva() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                c RECORD;
            BEGIN
                -- Excepción documentada (ADR 0006): la sesión de continuidad no entra al ciclo estricto;
                -- nace abierta, sin número de ciclo y ligada (si la hay) a la sesión normal pendiente.
                IF NEW.es_continuidad THEN
                    IF NEW.estado <> 'abierta' OR (NEW.sesion_origen_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM sesiones_caja s WHERE s.id = NEW.sesion_origen_id AND s.caja_id = NEW.caja_id AND NOT s.es_continuidad)) THEN
                        RAISE EXCEPTION 'Sesión de continuidad inválida para la caja %', NEW.caja_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                SELECT ultimo_evento_ciclo, ultimo_numero_ciclo INTO c FROM cajas WHERE id = NEW.caja_id;
                IF c.ultimo_evento_ciclo = 'apertura' THEN
                    RAISE EXCEPTION 'Ciclo de caja: la caja % tiene una sesión sin cerrar', NEW.caja_id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.numero_ciclo <> c.ultimo_numero_ciclo + 1 OR NEW.estado <> 'abierta' THEN
                    RAISE EXCEPTION 'Ciclo de caja: número de ciclo % inválido para la caja %', NEW.numero_ciclo, NEW.caja_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER sesiones_caja_validar_nueva BEFORE INSERT ON sesiones_caja
                FOR EACH ROW EXECUTE FUNCTION caja_validar_sesion_nueva();

            -- Cierre: sin efectivo (o solo el fondo fijo) y con la entrega recibida; una sesión
            -- cerrada o cancelada no se modifica (solo corte_id, que asigna el dominio de Cortes).
            CREATE OR REPLACE FUNCTION caja_validar_cierre_sesion() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                c RECORD;
                saldo NUMERIC;
            BEGIN
                IF OLD.estado IN ('cerrada','cancelada') THEN
                    IF (to_jsonb(NEW) - 'corte_id' - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'corte_id' - 'updated_at') THEN
                        RAISE EXCEPTION 'La sesión de caja % ya está %: no se reabre ni se modifica', OLD.id, OLD.estado USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF NEW.estado = 'cerrada' THEN
                    SELECT tipo, conserva_fondo_fijo, fondo_fijo INTO c FROM cajas WHERE id = NEW.caja_id;
                    SELECT COALESCE(SUM(CASE WHEN naturaleza = 'entrada' THEN monto ELSE -monto END), 0) INTO saldo
                      FROM movimientos_caja WHERE sesion_id = NEW.id AND medio = 'efectivo';
                    IF saldo <> NEW.efectivo_final_cierre THEN
                        RAISE EXCEPTION 'La sesión % no puede cerrarse con efectivo %: debe entregarse a una coordinadora', NEW.id, saldo USING ERRCODE = 'check_violation';
                    END IF;
                    -- Las bóvedas (custodia) conservan su efectivo; las demás cajas lo entregan.
                    IF NEW.es_continuidad AND NEW.efectivo_retenido <> 0 THEN
                        RAISE EXCEPTION 'La sesión de continuidad % debe entregar todo su efectivo', NEW.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF c.tipo NOT IN ('boveda','tesoreria','principal')
                       AND ((NOT c.conserva_fondo_fijo AND NEW.efectivo_retenido <> 0) OR (c.conserva_fondo_fijo AND NEW.efectivo_retenido > c.fondo_fijo)) THEN
                        RAISE EXCEPTION 'La sesión % retiene efectivo no permitido por la caja', NEW.id USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.efectivo_entregado > 0 AND NOT EXISTS (
                        SELECT 1 FROM entregas_efectivo e WHERE e.sesion_id = NEW.id AND e.estado = 'recibida') THEN
                        RAISE EXCEPTION 'La sesión % no tiene entrega de efectivo recibida', NEW.id USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER sesiones_caja_validar_cierre BEFORE UPDATE ON sesiones_caja
                FOR EACH ROW EXECUTE FUNCTION caja_validar_cierre_sesion();
        SQL);

        // Encargado / suplentes por caja con historial (nunca se sobrescribe: solo se cierra la vigencia).
        Schema::create('asignaciones_caja', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('caja_id');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('rol', 10)->comment('encargado | suplente');
            $table->timestampTz('vigente_desde');
            $table->timestampTz('vigente_hasta')->nullable();
            $table->foreignId('asignado_por')->constrained('users')->restrictOnDelete();
            $table->string('motivo', 500)->nullable();
            $table->foreignId('finalizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_fin', 500)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'usuario_id', 'vigente_hasta']);
            $table->index(['empresa_id', 'caja_id']);
            $table->foreign(['empresa_id', 'caja_id'])->references(['empresa_id', 'id'])->on('cajas')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE asignaciones_caja ADD CONSTRAINT asignaciones_caja_chk CHECK (rol IN ('encargado','suplente') AND (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde))");
        DB::statement("CREATE UNIQUE INDEX asignaciones_caja_un_encargado ON asignaciones_caja (caja_id) WHERE rol = 'encargado' AND vigente_hasta IS NULL");
        DB::statement('CREATE UNIQUE INDEX asignaciones_caja_usuario_vigente ON asignaciones_caja (caja_id, usuario_id) WHERE vigente_hasta IS NULL');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION caja_validar_asignacion() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las asignaciones de caja no se eliminan (historial)' USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF OLD.vigente_hasta IS NOT NULL OR NEW.vigente_hasta IS NULL
                       OR (to_jsonb(NEW) - 'vigente_hasta' - 'finalizado_por' - 'motivo_fin') IS DISTINCT FROM (to_jsonb(OLD) - 'vigente_hasta' - 'finalizado_por' - 'motivo_fin') THEN
                        RAISE EXCEPTION 'Una asignación de caja solo se finaliza (no se sobrescribe)' USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                IF NEW.rol = 'encargado' AND EXISTS (SELECT 1 FROM cajas WHERE id = NEW.caja_id AND ultimo_evento_ciclo = 'apertura') THEN
                    RAISE EXCEPTION 'El encargado de la caja % solo cambia con la caja cerrada', NEW.caja_id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER asignaciones_caja_validar BEFORE INSERT OR UPDATE OR DELETE ON asignaciones_caja
                FOR EACH ROW EXECUTE FUNCTION caja_validar_asignacion();
        SQL);

        Schema::create('historial_sesiones_caja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('sesion_id');
            $table->string('estado_anterior', 20)->nullable();
            $table->string('estado_nuevo', 20);
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo', 500)->nullable();
            $table->timestampTz('ocurrido_en')->useCurrent();

            $table->index(['empresa_id', 'sesion_id']);
            $table->foreign(['empresa_id', 'sesion_id'])->references(['empresa_id', 'id'])->on('sesiones_caja')->restrictOnDelete();
        });

        Schema::create('movimientos_caja', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('sesion_id');
            $table->unsignedBigInteger('caja_id');
            $table->string('tipo', 25);
            $table->string('naturaleza', 7);
            $table->string('medio', 15);
            $table->decimal('monto', 24, 2);
            $table->char('moneda', 3);
            $table->string('origen_tipo', 40)->nullable()->comment('pago, desembolso, fondeo, remesa, transferencia_caja, diferencia_caja...');
            $table->uuid('origen_uuid')->nullable();
            $table->date('fecha_valor');
            $table->timestampTz('registrado_en');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('movimiento_revertido_id')->nullable()->unique();
            $table->string('concepto', 300)->nullable();
            $table->string('cuenta_contrapartida', 40)->nullable()->comment('Código contable para ingresos/egresos propios de caja');
            $table->unsignedBigInteger('corte_id')->nullable()->comment('Corte del dominio Cortes y reportes (sin FK)');
            $table->unsignedBigInteger('ruta_id')->nullable()->comment('Ruta cobrada (tabla rutas del dominio Rutas, migración posterior: sin FK)');
            $table->unsignedBigInteger('cobertura_id')->nullable()->comment('Cobertura de ruta por gestor volante (coberturas_ruta del dominio Rutas: sin FK)');
            $table->jsonb('metadatos')->nullable();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'sesion_id', 'id']);
            $table->index(['empresa_id', 'caja_id', 'registrado_en']);
            $table->index(['empresa_id', 'corte_id']);
            $table->index(['empresa_id', 'ruta_id']);
            $table->foreign(['empresa_id', 'sesion_id'])->references(['empresa_id', 'id'])->on('sesiones_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'caja_id'])->references(['empresa_id', 'id'])->on('cajas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'movimiento_revertido_id'])->references(['empresa_id', 'id'])->on('movimientos_caja')->restrictOnDelete();
        });
        DB::statement('CREATE INDEX movimientos_caja_registrado_brin ON movimientos_caja USING BRIN (registrado_en)');
        DB::statement("CREATE UNIQUE INDEX movimientos_caja_origen_unico ON movimientos_caja (empresa_id, origen_tipo, origen_uuid, tipo) WHERE origen_uuid IS NOT NULL AND tipo <> 'reverso'");
        // Conciliación bancaria de depósitos de caja/bóveda (FuenteDepositosCajaConciliables).
        DB::statement("CREATE INDEX movimientos_caja_depositos_idx ON movimientos_caja (empresa_id, (metadatos->>'cuenta_bancaria_uuid'), fecha_valor) WHERE tipo = 'deposito_bancario'");
        DB::statement('ALTER TABLE movimientos_caja ADD CONSTRAINT movimientos_caja_monto_chk CHECK (monto > 0)');
        DB::statement("ALTER TABLE movimientos_caja ADD CONSTRAINT movimientos_caja_medio_chk CHECK (medio IN ('efectivo','tarjeta','transferencia','cheque','deposito','vale','otro'))");
        DB::statement(<<<'SQL'
            ALTER TABLE movimientos_caja ADD CONSTRAINT movimientos_caja_tipo_chk CHECK (
                (naturaleza = 'entrada' AND tipo IN ('fondo_inicial','ingreso_pago','ingreso_otro','transferencia_entrada','fondeo_entrada','ajuste_sobrante','entrega_entrada','reverso'))
             OR (naturaleza = 'salida' AND tipo IN ('desembolso_efectivo','egreso_autorizado','transferencia_salida','remesa_salida','deposito_bancario','retiro_autorizado','ajuste_faltante','entrega_salida','reverso'))
            )
        SQL);
        DB::statement("ALTER TABLE movimientos_caja ADD CONSTRAINT movimientos_caja_reverso_chk CHECK ((tipo = 'reverso') = (movimiento_revertido_id IS NOT NULL))");

        // Defensa en profundidad: un movimiento solo entra en una sesión viva de la misma caja.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION caja_validar_movimiento() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                s RECORD;
            BEGIN
                SELECT estado, caja_id, empresa_id, moneda INTO s FROM sesiones_caja WHERE id = NEW.sesion_id;
                IF NOT FOUND OR s.empresa_id <> NEW.empresa_id OR s.caja_id <> NEW.caja_id THEN
                    RAISE EXCEPTION 'Movimiento de caja incoherente con su sesión' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                -- Las sesiones de continuidad (ADR 0006) nacen 'abierta': cobros y desembolsos que llegan con la
                -- sesión normal en corte, pendiente de entrega o sin abrir se registran ahí, nunca se pierden.
                -- pendiente_entrega solo admite la entrega a la coordinadora y el ajuste por su conteo.
                IF s.estado NOT IN ('abierta','en_corte')
                   AND NOT (s.estado = 'pendiente_entrega' AND NEW.tipo IN ('entrega_salida','ajuste_faltante','ajuste_sobrante')) THEN
                    RAISE EXCEPTION 'La sesión de caja % no admite movimientos (estado %)', NEW.sesion_id, s.estado USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF s.moneda <> NEW.moneda THEN
                    RAISE EXCEPTION 'Moneda del movimiento distinta a la de la sesión' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER movimientos_caja_validar BEFORE INSERT ON movimientos_caja
                FOR EACH ROW EXECUTE FUNCTION caja_validar_movimiento();
        SQL);

        Schema::create('arqueos_caja', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('sesion_id');
            $table->string('tipo', 20)->comment('apertura | parcial | corte_parcial | cierre | recepcion_entrega');
            $table->decimal('efectivo_esperado', 24, 2);
            $table->decimal('efectivo_contado', 24, 2);
            $table->decimal('diferencia', 24, 2);
            $table->foreignId('contado_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('supervisor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('ultimo_movimiento_id')->nullable()->comment('Último movimiento considerado en el esperado');
            $table->string('observaciones', 1000)->nullable();
            $table->timestampTz('registrado_en');

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'sesion_id']);
            $table->foreign(['empresa_id', 'sesion_id'])->references(['empresa_id', 'id'])->on('sesiones_caja')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE arqueos_caja ADD CONSTRAINT arqueos_caja_chk CHECK (tipo IN ('apertura','parcial','corte_parcial','cierre','recepcion_entrega') AND efectivo_esperado >= 0 AND efectivo_contado >= 0 AND diferencia = efectivo_contado - efectivo_esperado)");

        Schema::create('arqueo_denominaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('arqueo_id');
            $table->unsignedBigInteger('denominacion_id');
            $table->unsignedInteger('cantidad');
            $table->decimal('importe', 24, 2);

            $table->unique(['arqueo_id', 'denominacion_id']);
            $table->index(['empresa_id', 'arqueo_id']);
            $table->foreign(['empresa_id', 'arqueo_id'])->references(['empresa_id', 'id'])->on('arqueos_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'denominacion_id'])->references(['empresa_id', 'id'])->on('denominaciones')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE arqueo_denominaciones ADD CONSTRAINT arqueo_denominaciones_chk CHECK (cantidad > 0 AND importe > 0)');

        Schema::create('cortes_caja', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('sesion_id');
            $table->unsignedBigInteger('caja_id');
            $table->string('tipo', 10)->comment('parcial | final');
            $table->unsignedInteger('numero');
            $table->unsignedBigInteger('arqueo_id')->nullable();
            $table->jsonb('totales')->comment('Entradas/salidas/neto por medio y por tipo (montos como cadena)');
            $table->decimal('efectivo_esperado', 24, 2);
            $table->decimal('efectivo_contado', 24, 2)->nullable();
            $table->decimal('diferencia', 24, 2)->nullable();
            $table->unsignedInteger('movimientos_incluidos');
            $table->unsignedBigInteger('ultimo_movimiento_id')->nullable();
            $table->foreignId('registrado_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('registrado_en');

            $table->unique(['empresa_id', 'id']);
            $table->unique(['sesion_id', 'numero']);
            $table->index(['empresa_id', 'caja_id', 'registrado_en']);
            $table->foreign(['empresa_id', 'sesion_id'])->references(['empresa_id', 'id'])->on('sesiones_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'caja_id'])->references(['empresa_id', 'id'])->on('cajas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'arqueo_id'])->references(['empresa_id', 'id'])->on('arqueos_caja')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE cortes_caja ADD CONSTRAINT cortes_caja_tipo_chk CHECK (tipo IN ('parcial','final'))");
        DB::statement("CREATE UNIQUE INDEX cortes_caja_final_unico ON cortes_caja (sesion_id) WHERE tipo = 'final'");

        Schema::create('diferencias_caja', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('sesion_id');
            $table->unsignedBigInteger('caja_id');
            $table->unsignedBigInteger('arqueo_id')->nullable()->unique();
            $table->string('origen', 10)->comment('apertura | arqueo | cierre | entrega');
            $table->string('tipo', 10)->comment('sobrante | faltante');
            $table->decimal('monto', 24, 2);
            $table->string('estado', 15)->default('registrada');
            $table->foreignId('responsable_usuario_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('registrada_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('registrada_en');
            $table->text('justificacion')->nullable();
            $table->foreignId('justificada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('justificada_en')->nullable();
            $table->foreignId('autorizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('autorizada_en')->nullable();
            $table->string('comentario_autorizacion', 1000)->nullable();
            $table->foreignId('poliza_id')->nullable()->constrained('polizas')->restrictOnDelete();
            $table->timestampTz('contabilizada_en')->nullable();
            $table->unsignedBigInteger('movimiento_ajuste_id')->nullable()->unique();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado']);
            $table->index(['empresa_id', 'sesion_id']);
            $table->foreign(['empresa_id', 'sesion_id'])->references(['empresa_id', 'id'])->on('sesiones_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'caja_id'])->references(['empresa_id', 'id'])->on('cajas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'arqueo_id'])->references(['empresa_id', 'id'])->on('arqueos_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'movimiento_ajuste_id'])->references(['empresa_id', 'id'])->on('movimientos_caja')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE diferencias_caja ADD CONSTRAINT diferencias_caja_chk CHECK (monto > 0 AND tipo IN ('sobrante','faltante') AND origen IN ('apertura','arqueo','cierre','entrega') AND estado IN ('registrada','justificada','autorizada','contabilizada'))");
        DB::statement("ALTER TABLE diferencias_caja ADD CONSTRAINT diferencias_caja_flujo_chk CHECK ((estado IN ('autorizada','contabilizada')) = (autorizada_por IS NOT NULL) AND (estado = 'contabilizada') = (poliza_id IS NOT NULL) AND (estado = 'registrada' OR justificacion IS NOT NULL))");

        Schema::create('transferencias_caja', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 40);
            $table->unsignedBigInteger('caja_origen_id');
            $table->unsignedBigInteger('caja_destino_id');
            $table->unsignedBigInteger('sesion_origen_id');
            $table->unsignedBigInteger('sesion_destino_id')->nullable();
            $table->decimal('monto', 24, 2);
            $table->char('moneda', 3);
            $table->string('estado', 10)->default('enviada');
            $table->string('concepto', 300)->nullable();
            $table->foreignId('enviada_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('enviada_en');
            $table->foreignId('recibida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('recibida_en')->nullable();
            $table->foreignId('rechazada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('rechazada_en')->nullable();
            $table->string('motivo_rechazo', 500)->nullable();
            $table->unsignedBigInteger('movimiento_salida_id');
            $table->unsignedBigInteger('movimiento_entrada_id')->nullable();
            $table->unsignedBigInteger('movimiento_devolucion_id')->nullable();
            $table->foreignId('poliza_id')->nullable()->constrained('polizas')->restrictOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'folio']);
            $table->index(['empresa_id', 'caja_destino_id', 'estado']);
            $table->index(['empresa_id', 'caja_origen_id', 'estado']);
            $table->foreign(['empresa_id', 'caja_origen_id'])->references(['empresa_id', 'id'])->on('cajas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'caja_destino_id'])->references(['empresa_id', 'id'])->on('cajas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sesion_origen_id'])->references(['empresa_id', 'id'])->on('sesiones_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sesion_destino_id'])->references(['empresa_id', 'id'])->on('sesiones_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'movimiento_salida_id'])->references(['empresa_id', 'id'])->on('movimientos_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'movimiento_entrada_id'])->references(['empresa_id', 'id'])->on('movimientos_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'movimiento_devolucion_id'])->references(['empresa_id', 'id'])->on('movimientos_caja')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE transferencias_caja ADD CONSTRAINT transferencias_caja_chk CHECK (monto > 0 AND caja_origen_id <> caja_destino_id AND estado IN ('enviada','recibida','rechazada'))");
        DB::statement("ALTER TABLE transferencias_caja ADD CONSTRAINT transferencias_caja_flujo_chk CHECK ((estado = 'recibida') = (movimiento_entrada_id IS NOT NULL AND recibida_en IS NOT NULL) AND (estado = 'rechazada') = (movimiento_devolucion_id IS NOT NULL AND rechazada_en IS NOT NULL))");

        Schema::create('comprobantes_caja', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('sucursal_id');
            $table->unsignedBigInteger('caja_id');
            $table->unsignedBigInteger('sesion_id')->nullable();
            $table->string('tipo', 30);
            $table->string('folio', 40);
            $table->string('documento_tipo', 40)->comment('arqueo_caja, corte_caja, sesion_caja, transferencia_caja');
            $table->unsignedBigInteger('documento_id');
            $table->jsonb('datos')->comment('Contenido congelado del comprobante (montos como cadena)');
            $table->foreignId('emitido_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('emitido_en');

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'sucursal_id', 'folio']);
            $table->unique(['empresa_id', 'tipo', 'documento_tipo', 'documento_id']);
            $table->index(['empresa_id', 'sesion_id']);
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'caja_id'])->references(['empresa_id', 'id'])->on('cajas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sesion_id'])->references(['empresa_id', 'id'])->on('sesiones_caja')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE comprobantes_caja ADD CONSTRAINT comprobantes_caja_tipo_chk CHECK (tipo IN ('apertura','arqueo','corte_parcial','cierre','transferencia_envio','transferencia_recepcion','transferencia_rechazo','entrega_efectivo','recepcion_entrega'))");

        // Entrega del efectivo de cierre a una coordinadora (custodia en bóveda). Regla de dos personas.
        Schema::create('entregas_efectivo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 40);
            $table->unsignedBigInteger('sesion_id');
            $table->unsignedBigInteger('caja_id');
            $table->foreignId('entregado_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('recibido_por')->constrained('users')->restrictOnDelete()->comment('Coordinadora destinataria');
            $table->decimal('monto', 24, 2)->comment('Efectivo declarado por quien entrega');
            $table->char('moneda', 3);
            $table->string('estado', 20)->default('pendiente_recepcion');
            $table->timestampTz('registrada_en');
            $table->decimal('monto_recibido', 24, 2)->nullable()->comment('Conteo de la coordinadora');
            $table->decimal('diferencia_recepcion', 24, 2)->nullable();
            $table->unsignedBigInteger('diferencia_id')->nullable();
            $table->timestampTz('recibida_en')->nullable();
            $table->timestampTz('rechazada_en')->nullable();
            $table->string('motivo_rechazo', 500)->nullable();
            $table->unsignedBigInteger('caja_resguardo_id')->nullable()->comment('Bóveda que recibe');
            $table->unsignedBigInteger('sesion_resguardo_id')->nullable();
            $table->unsignedBigInteger('movimiento_salida_id')->nullable();
            $table->unsignedBigInteger('movimiento_entrada_id')->nullable();
            $table->foreignId('poliza_id')->nullable()->constrained('polizas')->restrictOnDelete();
            $table->string('destino', 20)->default('resguardo')->comment('resguardo | deposito_bancario | transferencia');
            $table->uuid('destino_referencia_uuid')->nullable()->comment('Movimiento de depósito o transferencia de caja');
            $table->timestampTz('destino_registrado_en')->nullable();
            $table->timestampTz('alerta_pendiente_en')->nullable();
            $table->string('observaciones', 1000)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'folio']);
            $table->index(['empresa_id', 'recibido_por', 'estado']);
            $table->index(['empresa_id', 'sesion_id']);
            $table->foreign(['empresa_id', 'sesion_id'])->references(['empresa_id', 'id'])->on('sesiones_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'caja_id'])->references(['empresa_id', 'id'])->on('cajas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'caja_resguardo_id'])->references(['empresa_id', 'id'])->on('cajas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sesion_resguardo_id'])->references(['empresa_id', 'id'])->on('sesiones_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'movimiento_salida_id'])->references(['empresa_id', 'id'])->on('movimientos_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'movimiento_entrada_id'])->references(['empresa_id', 'id'])->on('movimientos_caja')->restrictOnDelete();
            $table->foreign(['empresa_id', 'diferencia_id'])->references(['empresa_id', 'id'])->on('diferencias_caja')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE entregas_efectivo ADD CONSTRAINT entregas_efectivo_chk CHECK (monto > 0 AND recibido_por <> entregado_por AND estado IN ('pendiente_recepcion','recibida','rechazada') AND destino IN ('resguardo','deposito_bancario','transferencia') AND (caja_resguardo_id IS NULL OR caja_resguardo_id <> caja_id))");
        DB::statement("ALTER TABLE entregas_efectivo ADD CONSTRAINT entregas_efectivo_flujo_chk CHECK ((estado = 'recibida') = (recibida_en IS NOT NULL AND monto_recibido IS NOT NULL AND monto_recibido > 0 AND movimiento_salida_id IS NOT NULL AND movimiento_entrada_id IS NOT NULL AND sesion_resguardo_id IS NOT NULL AND diferencia_recepcion IS NOT NULL AND diferencia_recepcion = monto_recibido - monto) AND (estado = 'rechazada') = (rechazada_en IS NOT NULL AND motivo_rechazo IS NOT NULL) AND (destino = 'resguardo' OR (estado = 'recibida' AND destino_referencia_uuid IS NOT NULL)))");
        DB::statement("CREATE UNIQUE INDEX entregas_efectivo_una_vigente ON entregas_efectivo (sesion_id) WHERE estado IN ('pendiente_recepcion','recibida')");
        DB::unprepared(<<<'SQL'
            -- Recibida o rechazada: inmutable, salvo registrar UNA vez el destino del resguardo.
            CREATE OR REPLACE FUNCTION caja_validar_entrega() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                libres CONSTANT text[] := ARRAY['destino','destino_referencia_uuid','destino_registrado_en','updated_at'];
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las entregas de efectivo no se eliminan' USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.estado IN ('recibida','rechazada') THEN
                    IF OLD.estado = 'rechazada' OR OLD.destino <> 'resguardo'
                       OR (to_jsonb(NEW) - libres) IS DISTINCT FROM (to_jsonb(OLD) - libres) THEN
                        RAISE EXCEPTION 'La entrega de efectivo % ya está % (inmutable)', OLD.id, OLD.estado USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER entregas_efectivo_validar BEFORE UPDATE OR DELETE ON entregas_efectivo
                FOR EACH ROW EXECUTE FUNCTION caja_validar_entrega();
        SQL);

        Schema::create('entrega_denominaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('entrega_id');
            $table->string('momento', 10)->comment('entrega (cajero) | recepcion (coordinadora)');
            $table->unsignedBigInteger('denominacion_id');
            $table->unsignedInteger('cantidad');
            $table->decimal('importe', 24, 2);

            $table->unique(['entrega_id', 'momento', 'denominacion_id']);
            $table->index(['empresa_id', 'entrega_id']);
            $table->foreign(['empresa_id', 'entrega_id'])->references(['empresa_id', 'id'])->on('entregas_efectivo')->restrictOnDelete();
            $table->foreign(['empresa_id', 'denominacion_id'])->references(['empresa_id', 'id'])->on('denominaciones')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE entrega_denominaciones ADD CONSTRAINT entrega_denominaciones_chk CHECK (momento IN ('entrega','recepcion') AND cantidad > 0 AND importe > 0)");

        Schema::create('reimpresiones_comprobantes_caja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('comprobante_id');
            $table->unsignedInteger('numero');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('motivo', 500);
            $table->timestampTz('registrado_en');

            $table->unique(['comprobante_id', 'numero']);
            $table->index(['empresa_id', 'comprobante_id']);
            $table->foreign(['empresa_id', 'comprobante_id'])->references(['empresa_id', 'id'])->on('comprobantes_caja')->restrictOnDelete();
        });

        foreach (self::INMUTABLES as $tabla) {
            DB::statement("CREATE TRIGGER {$tabla}_inmutable BEFORE UPDATE OR DELETE ON {$tabla} FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()");
        }
        // movimientos_caja: inmutable salvo la asignación única de corte_id (NULL → valor) al cerrar un corte (ADR 0005).
        DB::statement('CREATE TRIGGER movimientos_caja_inmutable BEFORE UPDATE OR DELETE ON movimientos_caja FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion_salvo_corte()');
        // Autovacuum/fillfactor (docs/rendimiento.md): sesiones_caja y cajas (sesion_vigente_id) se actualizan
        // en cada operación del ciclo; movimientos_caja es solo inserción (visibility map al día).
        DB::statement('ALTER TABLE sesiones_caja SET (fillfactor = 85, autovacuum_vacuum_scale_factor = 0.05)');
        DB::statement('ALTER TABLE cajas SET (fillfactor = 90)');
        DB::statement('ALTER TABLE movimientos_caja SET (autovacuum_vacuum_insert_scale_factor = 0.05)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE IF EXISTS cajas DROP CONSTRAINT IF EXISTS cajas_sesion_vigente_fk');
        Schema::dropIfExists('entrega_denominaciones');
        Schema::dropIfExists('entregas_efectivo');
        DB::statement('DROP FUNCTION IF EXISTS caja_validar_entrega() CASCADE');
        Schema::dropIfExists('reimpresiones_comprobantes_caja');
        Schema::dropIfExists('comprobantes_caja');
        Schema::dropIfExists('transferencias_caja');
        Schema::dropIfExists('diferencias_caja');
        Schema::dropIfExists('cortes_caja');
        Schema::dropIfExists('arqueo_denominaciones');
        Schema::dropIfExists('arqueos_caja');
        Schema::dropIfExists('movimientos_caja');
        DB::statement('DROP FUNCTION IF EXISTS caja_validar_movimiento()');
        Schema::dropIfExists('historial_sesiones_caja');
        Schema::dropIfExists('asignaciones_caja');
        DB::statement('DROP FUNCTION IF EXISTS caja_validar_asignacion() CASCADE');
        Schema::dropIfExists('sesiones_caja');
        DB::statement('DROP FUNCTION IF EXISTS caja_validar_sesion_nueva() CASCADE');
        DB::statement('DROP FUNCTION IF EXISTS caja_validar_cierre_sesion() CASCADE');
        Schema::dropIfExists('dispositivos_caja');
        Schema::dropIfExists('cajas');
        DB::statement('DROP FUNCTION IF EXISTS caja_validar_ciclo() CASCADE');
        Schema::dropIfExists('denominaciones');
    }
};
