<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Reestructuras (docs/reestructuras.md): reestructuras, renovaciones, refinanciamientos,
 * unificaciones, condonaciones (quitas) y castigos SIN sobrescribir el crédito original.
 *
 *  - politicas_reestructura: una por empresa (capitalización permitida, límites de autorización dual,
 *    días mínimos para castigo, evaluación de riesgo, cláusulas del convenio con marcadores seguros).
 *  - solicitudes_reestructura + solicitudes_reestructura_creditos (1..N créditos origen) con máquina
 *    de estados borrador → simulada → en_autorizacion → autorizada | rechazada → aplicada | cancelada.
 *    Un trigger impide salir de los estados finales y modificar la identidad de la solicitud.
 *  - historial_estado_reestructura: transiciones (INMUTABLE).
 *  - simulaciones_reestructura: fotografía comparativa antes/después entregada al cliente (INMUTABLE).
 *  - autorizaciones_reestructura: votos de autorización/rechazo; un voto por usuario (INMUTABLE).
 *  - relaciones_creditos: origen → destino (renovacion, reestructura, refinanciamiento, unificacion) con
 *    monto cotizado; el monto liquidado lo completa una sola vez la liquidación (Desembolsos).
 *  - registros_reestructura: bandera regulatoria por crédito reestructurado (conteo, estado previo,
 *    pago sostenido pendiente) para reportes CNBV/Lendus.
 */
return new class extends Migration
{
    public const TIPOS = ['reestructura', 'renovacion', 'refinanciamiento', 'unificacion', 'condonacion', 'castigo'];

    public const ESTADOS = ['borrador', 'simulada', 'en_autorizacion', 'autorizada', 'rechazada', 'aplicada', 'cancelada'];

    public function up(): void
    {
        Schema::create('politicas_reestructura', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->unique()->constrained('empresas')->restrictOnDelete();
            $table->boolean('permite_capitalizar_intereses')->default(true);
            $table->boolean('permite_capitalizar_moratorios')->default(false);
            $table->decimal('limite_dual_condonacion', 24, 2)->default(0)->comment('Condonación > límite exige dos autorizadores');
            $table->decimal('limite_dual_castigo', 24, 2)->default(0)->comment('Castigo > límite exige dos autorizadores (0 = siempre dual)');
            $table->unsignedSmallInteger('dias_minimos_castigo')->default(90)->comment('Días de atraso mínimos para castigar');
            $table->boolean('requiere_evaluacion_riesgo')->default(true)->comment('Renovación/refinanciamiento/unificación pasan por Riesgos');
            $table->decimal('ratio_capacidad_pago', 20, 12)->default('0.5')->comment('Fracción del disponible mensual que puede ir a la nueva cuota');
            $table->unsignedSmallInteger('pagos_sostenidos_requeridos')->default(3)->comment('Pagos puntuales para considerar regularizada una reestructura');
            $table->text('clausulas_convenio')->nullable()->comment('Cláusulas con marcadores {{cliente}}, {{numero_contrato}}, ... (texto plano, se escapa al imprimir)');
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE politicas_reestructura ADD CONSTRAINT politicas_reestructura_chk CHECK (limite_dual_condonacion >= 0 AND limite_dual_castigo >= 0 AND ratio_capacidad_pago > 0 AND ratio_capacidad_pago <= 1)');

        Schema::create('solicitudes_reestructura', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 30);
            $table->string('tipo', 20);
            $table->string('estado', 20)->default('borrador');
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_principal_id')->comment('Primer crédito origen (ámbito y numeración)');
            $table->unsignedBigInteger('sucursal_id')->comment('Ámbito de autorización (sucursal del crédito principal)');
            $table->string('motivo', 1000);
            $table->date('fecha_efectiva')->comment('Fecha valor de la cotización y de la aplicación');
            // Condiciones solicitadas (reestructura / crédito nuevo).
            $table->unsignedSmallInteger('nuevo_plazo')->nullable();
            $table->string('nueva_frecuencia', 20)->nullable();
            $table->decimal('nueva_tasa_anual', 20, 12)->nullable();
            $table->date('fecha_primer_pago')->nullable();
            $table->boolean('capitalizar_intereses')->default(false);
            $table->boolean('capitalizar_moratorios')->default(false);
            $table->decimal('dinero_nuevo', 24, 2)->default(0)->comment('Monto adicional que recibe el cliente (renovación)');
            // Condonación / castigo.
            $table->decimal('monto_condonacion', 24, 2)->nullable();
            $table->jsonb('categorias_condonacion')->nullable();
            $table->decimal('monto_no_reservado', 24, 2)->default(0)->comment('Castigo: parte del capital sin estimación (a quebrantos)');
            // Evaluación, simulación y resultado.
            $table->jsonb('evaluacion')->nullable()->comment('Capacidad de pago, riesgo y bloqueos al simular');
            $table->unsignedBigInteger('simulacion_vigente_id')->nullable();
            $table->unsignedSmallInteger('autorizaciones_requeridas')->default(1);
            $table->unsignedBigInteger('credito_nuevo_id')->nullable()->comment('Renovación/refinanciamiento/unificación');
            $table->jsonb('resultado')->nullable()->comment('Resultado de la aplicación (uuids de versión, movimientos, pólizas)');
            $table->foreignId('solicitado_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('aplicado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('aplicado_en')->nullable();
            $table->string('motivo_cierre', 1000)->nullable()->comment('Rechazo o cancelación');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado', 'tipo']);
            $table->index(['empresa_id', 'persona_id']);
            $table->index(['empresa_id', 'sucursal_id', 'estado']);
            $table->foreign(['empresa_id', 'credito_principal_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_nuevo_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        $tipos = "'".implode("','", self::TIPOS)."'";
        $estados = "'".implode("','", self::ESTADOS)."'";
        DB::statement("ALTER TABLE solicitudes_reestructura ADD CONSTRAINT solicitudes_reestructura_chk CHECK (
            tipo IN ({$tipos}) AND estado IN ({$estados})
            AND (nuevo_plazo IS NULL OR nuevo_plazo > 0)
            AND (nueva_frecuencia IS NULL OR nueva_frecuencia IN ('diaria','semanal','catorcenal','quincenal','mensual','bimestral','trimestral','semestral','anual'))
            AND (nueva_tasa_anual IS NULL OR nueva_tasa_anual >= 0)
            AND dinero_nuevo >= 0 AND monto_no_reservado >= 0
            AND (monto_condonacion IS NULL OR monto_condonacion > 0)
            AND (tipo <> 'condonacion' OR monto_condonacion IS NOT NULL)
            AND (tipo <> 'reestructura' OR nuevo_plazo IS NOT NULL)
            AND autorizaciones_requeridas BETWEEN 1 AND 3
            AND (estado <> 'aplicada' OR (aplicado_en IS NOT NULL AND aplicado_por IS NOT NULL)))");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reestructuras_proteger_solicitud() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las solicitudes de reestructura no se eliminan: se cancelan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.empresa_id IS DISTINCT FROM OLD.empresa_id OR NEW.uuid IS DISTINCT FROM OLD.uuid OR NEW.folio IS DISTINCT FROM OLD.folio
                   OR NEW.tipo IS DISTINCT FROM OLD.tipo OR NEW.persona_id IS DISTINCT FROM OLD.persona_id
                   OR NEW.credito_principal_id IS DISTINCT FROM OLD.credito_principal_id OR NEW.solicitado_por IS DISTINCT FROM OLD.solicitado_por THEN
                    RAISE EXCEPTION 'La identidad de la solicitud de reestructura % es inmutable', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado IN ('rechazada','aplicada','cancelada') AND (to_jsonb(NEW) - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'updated_at') THEN
                    RAISE EXCEPTION 'La solicitud de reestructura % está en estado final (%)', OLD.id, OLD.estado USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                -- Autorizada: solo puede pasar a aplicada/cancelada (las condiciones quedan congeladas).
                IF OLD.estado IN ('en_autorizacion','autorizada') AND (
                       NEW.nuevo_plazo IS DISTINCT FROM OLD.nuevo_plazo OR NEW.nueva_frecuencia IS DISTINCT FROM OLD.nueva_frecuencia
                    OR NEW.nueva_tasa_anual IS DISTINCT FROM OLD.nueva_tasa_anual OR NEW.capitalizar_intereses IS DISTINCT FROM OLD.capitalizar_intereses
                    OR NEW.capitalizar_moratorios IS DISTINCT FROM OLD.capitalizar_moratorios OR NEW.dinero_nuevo IS DISTINCT FROM OLD.dinero_nuevo
                    OR NEW.monto_condonacion IS DISTINCT FROM OLD.monto_condonacion OR NEW.fecha_efectiva IS DISTINCT FROM OLD.fecha_efectiva
                    OR NEW.simulacion_vigente_id IS DISTINCT FROM OLD.simulacion_vigente_id OR NEW.fecha_primer_pago IS DISTINCT FROM OLD.fecha_primer_pago) THEN
                    RAISE EXCEPTION 'Las condiciones de la solicitud de reestructura % quedan congeladas al enviarla a autorización', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER solicitudes_reestructura_proteger BEFORE UPDATE OR DELETE ON solicitudes_reestructura FOR EACH ROW EXECUTE FUNCTION reestructuras_proteger_solicitud();
        SQL);

        Schema::create('solicitudes_reestructura_creditos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_reestructura_id');
            $table->unsignedBigInteger('credito_id');
            $table->unsignedSmallInteger('orden');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['solicitud_reestructura_id', 'credito_id']);
            $table->index(['empresa_id', 'credito_id']);
            $table->foreign(['empresa_id', 'solicitud_reestructura_id'])->references(['empresa_id', 'id'])->on('solicitudes_reestructura')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });

        Schema::create('historial_estado_reestructura', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_reestructura_id');
            $table->string('estado_anterior', 20)->nullable();
            $table->string('estado_nuevo', 20);
            $table->string('motivo', 1000)->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('ocurrido_en')->useCurrent();

            $table->index(['empresa_id', 'solicitud_reestructura_id', 'ocurrido_en']);
            $table->foreign(['empresa_id', 'solicitud_reestructura_id'])->references(['empresa_id', 'id'])->on('solicitudes_reestructura')->restrictOnDelete();
        });

        Schema::create('simulaciones_reestructura', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_reestructura_id');
            $table->unsignedSmallInteger('numero');
            $table->date('fecha');
            $table->jsonb('saldo_actual')->comment('Saldo por crédito y concepto a la fecha (cotización de Créditos)');
            $table->jsonb('condiciones_anteriores');
            $table->jsonb('condiciones_nuevas');
            $table->jsonb('tabla_nueva')->comment('Tabla de amortización del Motor (montos como cadena)');
            $table->decimal('total_liquidacion', 24, 2)->comment('Σ cotización de liquidación de los créditos origen');
            $table->decimal('monto_capitalizado', 24, 2)->default(0);
            $table->decimal('nuevo_principal', 24, 2)->default(0);
            $table->decimal('costo_restante_anterior', 24, 2)->comment('Lo que el cliente pagaría sin reestructurar');
            $table->decimal('costo_total_nuevo', 24, 2)->comment('Lo que pagará con las nuevas condiciones (incluye lo que queda exigible)');
            $table->decimal('diferencia', 24, 2)->comment('costo_total_nuevo − costo_restante_anterior (positivo = costo de la reestructura)');
            $table->decimal('cat_anterior', 20, 12)->nullable();
            $table->decimal('cat_nuevo', 20, 12)->nullable();
            $table->foreignId('generado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['solicitud_reestructura_id', 'numero']);
            $table->unique(['empresa_id', 'id']);
            $table->foreign(['empresa_id', 'solicitud_reestructura_id'])->references(['empresa_id', 'id'])->on('solicitudes_reestructura')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE solicitudes_reestructura ADD CONSTRAINT solicitudes_reestructura_simulacion_fk FOREIGN KEY (empresa_id, simulacion_vigente_id) REFERENCES simulaciones_reestructura (empresa_id, id)');

        Schema::create('autorizaciones_reestructura', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_reestructura_id');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 10);
            $table->string('comentario', 1000)->nullable();
            $table->decimal('monto_evaluado', 24, 2)->nullable()->comment('Monto contra el que se verificó el límite');
            $table->string('permiso', 80);
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['solicitud_reestructura_id', 'usuario_id']);
            $table->foreign(['empresa_id', 'solicitud_reestructura_id'])->references(['empresa_id', 'id'])->on('solicitudes_reestructura')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE autorizaciones_reestructura ADD CONSTRAINT autorizaciones_reestructura_chk CHECK (decision IN ('autorizar','rechazar'))");

        Schema::create('relaciones_creditos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_origen_id');
            $table->unsignedBigInteger('credito_destino_id');
            $table->string('tipo', 20);
            $table->unsignedBigInteger('solicitud_reestructura_id')->nullable()->comment('NULL = renovación/refinanciamiento originado en Originación y liquidado por Desembolsos');
            $table->date('fecha');
            $table->decimal('monto_cotizado', 24, 2)->comment('Liquidación cotizada a la fecha (0 en reestructura del mismo crédito)');
            $table->decimal('monto_trasladado', 24, 2)->default(0)->comment('Reestructura: capital + capitalizado que pasa a la nueva versión');
            $table->decimal('monto_liquidado', 24, 2)->nullable()->comment('Importe aplicado por la liquidación (Desembolsos)');
            $table->uuid('movimiento_liquidacion_uuid')->nullable();
            $table->timestampTz('liquidado_en')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['solicitud_reestructura_id', 'credito_origen_id']);
            $table->index(['empresa_id', 'credito_origen_id']);
            $table->index(['empresa_id', 'credito_destino_id']);
            $table->foreign(['empresa_id', 'credito_origen_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'credito_destino_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'solicitud_reestructura_id'])->references(['empresa_id', 'id'])->on('solicitudes_reestructura')->restrictOnDelete();
        });
        DB::statement('CREATE UNIQUE INDEX relaciones_creditos_directa_uq ON relaciones_creditos (empresa_id, credito_origen_id, credito_destino_id) WHERE solicitud_reestructura_id IS NULL');
        DB::statement("ALTER TABLE relaciones_creditos ADD CONSTRAINT relaciones_creditos_chk CHECK (
            tipo IN ('renovacion','reestructura','refinanciamiento','unificacion')
            AND ((tipo = 'reestructura') = (credito_origen_id = credito_destino_id))
            AND (solicitud_reestructura_id IS NOT NULL OR tipo <> 'reestructura')
            AND monto_cotizado >= 0 AND monto_trasladado >= 0 AND (monto_liquidado IS NULL OR monto_liquidado > 0))");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reestructuras_proteger_relacion() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las relaciones entre créditos no se eliminan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                -- Solo se completa la liquidación, una vez.
                IF (to_jsonb(NEW) - 'monto_liquidado' - 'movimiento_liquidacion_uuid' - 'liquidado_en')
                   IS DISTINCT FROM (to_jsonb(OLD) - 'monto_liquidado' - 'movimiento_liquidacion_uuid' - 'liquidado_en')
                   OR OLD.liquidado_en IS NOT NULL THEN
                    RAISE EXCEPTION 'La relación entre créditos % es inmutable', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER relaciones_creditos_proteger BEFORE UPDATE OR DELETE ON relaciones_creditos FOR EACH ROW EXECUTE FUNCTION reestructuras_proteger_relacion();
        SQL);

        Schema::create('registros_reestructura', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->unsignedBigInteger('solicitud_reestructura_id');
            $table->string('tipo', 20);
            $table->unsignedSmallInteger('numero')->comment('n-ésima reestructura/renovación del crédito');
            $table->date('fecha');
            $table->string('estado_credito_previo', 25);
            $table->unsignedInteger('dias_atraso_previo')->default(0);
            $table->decimal('saldo_previo', 24, 2);
            $table->boolean('cartera_vencida_al_reestructurar')->default(false);
            $table->unsignedSmallInteger('pagos_sostenidos_requeridos')->default(3);
            $table->uuid('version_condiciones_uuid')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['credito_id', 'solicitud_reestructura_id']);
            $table->index(['empresa_id', 'fecha']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'solicitud_reestructura_id'])->references(['empresa_id', 'id'])->on('solicitudes_reestructura')->restrictOnDelete();
        });

        foreach (['historial_estado_reestructura', 'simulaciones_reestructura', 'autorizaciones_reestructura', 'registros_reestructura', 'solicitudes_reestructura_creditos'] as $tabla) {
            DB::unprepared("CREATE TRIGGER {$tabla}_inmutable BEFORE UPDATE OR DELETE ON {$tabla} FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('registros_reestructura');
        Schema::dropIfExists('relaciones_creditos');
        Schema::dropIfExists('autorizaciones_reestructura');
        DB::statement('ALTER TABLE IF EXISTS solicitudes_reestructura DROP CONSTRAINT IF EXISTS solicitudes_reestructura_simulacion_fk');
        Schema::dropIfExists('simulaciones_reestructura');
        Schema::dropIfExists('historial_estado_reestructura');
        Schema::dropIfExists('solicitudes_reestructura_creditos');
        Schema::dropIfExists('solicitudes_reestructura');
        Schema::dropIfExists('politicas_reestructura');
        DB::statement('DROP FUNCTION IF EXISTS reestructuras_proteger_solicitud()');
        DB::statement('DROP FUNCTION IF EXISTS reestructuras_proteger_relacion()');
    }
};
