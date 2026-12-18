<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Créditos (1/5): el crédito (agregado raíz del libro de cartera) y su historial de estados.
 * Ver docs/creditos.md.
 *
 * Garantías en PostgreSQL:
 *  - numero_contrato único por empresa (mismo formato que Originación) con índice trigram.
 *  - Una solicitud produce a lo más un crédito (UNIQUE empresa_id, solicitud_credito_id).
 *  - Columnas de identidad y de originación inmutables; no se borra nunca (trigger creditos_proteger).
 *    Estados finales castigado/reestructurado/cancelado; liquidado solo se reabre por reverso de pago.
 *  - Estado dentro del catálogo y coherente con sus fechas (CHECK).
 *  - historial_estado_credito inmutable (corelana_prohibir_modificacion).
 *
 * FK hacia atrás (sus tablas se crean en migraciones posteriores; la restricción compuesta por empresa la
 * agrega el dominio referenciado con ALTER TABLE creditos): ruta_id (Rutas 2026_01_13_000100),
 * fuente_fondeo_id (Fondeo 2026_01_20_000100), grupo_id (Grupos 2026_01_20_000200).
 */
return new class extends Migration
{
    public const ESTADOS = ['pendiente_desembolso', 'vigente', 'vencido', 'liquidado', 'castigado', 'reestructurado', 'cancelado'];

    public function up(): void
    {
        Schema::create('creditos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('numero_contrato', 20)->comment('Número de contrato de Originación (<PREFIJO><AA><LETRA><consecutivo>), filtro en pantallas y exportaciones; en créditos migrados, el de Lendus tal cual');
            $table->string('numero_contrato_origen', 40)->nullable()->comment('Créditos migrados: número de contrato en el sistema de origen (Lendus), sin cambios');
            $table->date('fecha_corte_migracion')->nullable()->comment('Créditos migrados: fecha de corte de los saldos de apertura (docs/creditos.md «Créditos migrados»)');
            $table->unsignedBigInteger('solicitud_credito_id')->nullable()->comment('NULL solo en créditos migrados (origen_credito = migracion)');
            $table->unsignedBigInteger('condiciones_aprobadas_id')->nullable()->comment('NULL solo en créditos migrados');
            $table->unsignedBigInteger('contrato_id')->nullable();
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete()->comment('Titular');
            $table->unsignedBigInteger('producto_crediticio_id');
            $table->unsignedBigInteger('version_producto_id')->comment('Versión de producto con la que se originó; nunca cambia');
            $table->unsignedBigInteger('sucursal_id');
            $table->unsignedBigInteger('nodo_id')->nullable()->comment('Oficina/nodo operativo');
            $table->unsignedBigInteger('zona_id')->nullable()->comment('Zona congelada al originar (reportes)');
            $table->unsignedBigInteger('ruta_id')->nullable()->comment('FK lógica a rutas (2026_01_13, posterior): sin FK física');
            $table->foreignId('promotor_usuario_id')->constrained('users')->restrictOnDelete()->comment('Promotor/originador (KPI de colocación)');
            $table->foreignId('coordinador_usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('fuente_fondeo_id')->nullable()->comment('«Fondo»: FK lógica a fuentes_fondeo (2026_01_20, posterior)');
            $table->unsignedBigInteger('grupo_id')->nullable()->comment('FK lógica a grupos_solidarios (2026_01_20, posterior)');
            $table->unsignedSmallInteger('ciclo')->default(1)->comment('Ciclo del cliente congelado al originar');
            $table->string('tipo_cliente', 20)->comment('nuevo | renovacion (congelado)');
            $table->string('origen_credito', 20)->comment('nuevo, renovacion, reestructura, refinanciamiento, unificacion');
            $table->string('estado', 25)->default('pendiente_desembolso');
            $table->string('subestatus', 40)->nullable()->comment('Código de catálogo libre por empresa (al_corriente, atrasado, en_convenio...)');
            $table->timestampTz('estado_cambiado_en');
            $table->char('moneda', 3)->default('MXN');
            $table->decimal('monto', 24, 2)->comment('Monto autorizado («Monto desembolsado» Lendus)');
            $table->decimal('principal', 24, 2)->comment('Monto + cargos financiados');
            $table->decimal('desembolso_neto', 24, 2)->comment('Monto − cargos descontados (estimado de Originación)');
            $table->decimal('tasa_anual', 20, 12);
            $table->decimal('tasa_moratoria_anual', 20, 12);
            $table->string('frecuencia', 20);
            $table->unsignedSmallInteger('plazo')->comment('Número de cuotas originales');
            $table->unsignedSmallInteger('periodos_gracia')->default(0);
            $table->string('metodo_amortizacion', 30);
            $table->string('convencion_dias', 20);
            $table->unsignedSmallInteger('dias_tolerancia')->default(0)->comment('Días de gracia para fecha_limite de cada cuota');
            $table->date('fecha_desembolso_estimada');
            $table->date('fecha_primer_pago_estimada')->nullable();
            $table->date('fecha_desembolso')->nullable()->comment('Fecha valor real (activación)');
            $table->date('fecha_primer_pago')->nullable();
            $table->date('fecha_vencimiento')->nullable()->comment('Vencimiento de la última cuota vigente');
            $table->date('fecha_liquidacion')->nullable();
            $table->date('fecha_traspaso_vencida')->nullable();
            // Pago sostenido (criterio CNBV): se exige tras una reestructura o un traspaso a cartera vencida.
            $table->boolean('pago_sostenido_requerido')->default(false)->comment('true = en observación de pago sostenido');
            $table->string('pago_sostenido_motivo', 20)->nullable()->comment('reestructura | cartera_vencida');
            $table->date('pago_sostenido_desde')->nullable()->comment('Solo cuentan cuotas con vencimiento posterior');
            $table->decimal('pago_sostenido_capital_base', 24, 2)->nullable()->comment('Saldo de capital al iniciar la observación (criterio % de capital)');
            $table->unsignedSmallInteger('pagos_sostenidos_consecutivos')->default(0)->comment('Cuotas consecutivas pagadas a tiempo desde pago_sostenido_desde');
            $table->date('pago_sostenido_alcanzado_en')->nullable();
            $table->timestampTz('castigado_en')->nullable();
            $table->uuid('desembolso_uuid')->nullable()->comment('Desembolso (dominio Desembolsos) que activó el crédito');
            $table->unsignedBigInteger('version_condiciones_vigente_id')->nullable();
            $table->unsignedBigInteger('calendario_vigente_id')->nullable();
            $table->jsonb('etiquetas')->default(DB::raw("'[]'::jsonb"))->comment('Lista de códigos de etiqueta («Etiquetas de contrato»)');
            $table->string('comentario', 1000)->nullable();
            $table->boolean('adquisicion_bienes')->default(false);
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'solicitud_credito_id']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'estado']);
            $table->index(['empresa_id', 'sucursal_id', 'estado']);
            $table->index(['empresa_id', 'fecha_desembolso']); // colocación del periodo (tablero)
            $table->index(['empresa_id', 'cliente_id']);
            $table->index(['empresa_id', 'promotor_usuario_id']);
            $table->index(['empresa_id', 'ruta_id']);
            $table->index(['empresa_id', 'fuente_fondeo_id']);
            $table->index(['empresa_id', 'grupo_id']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
            $table->foreign(['condiciones_aprobadas_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('condiciones_aprobadas')->restrictOnDelete();
            $table->foreign(['contrato_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('contratos')->restrictOnDelete();
            $table->foreign(['producto_crediticio_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('productos_crediticios')->restrictOnDelete();
            $table->foreign(['version_producto_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('versiones_producto')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'nodo_id'])->references(['empresa_id', 'id'])->on('nodos_operativos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'zona_id'])->references(['empresa_id', 'id'])->on('zonas')->restrictOnDelete();
        });

        $estados = "'".implode("','", self::ESTADOS)."'";
        DB::statement("ALTER TABLE creditos ADD CONSTRAINT creditos_estado_chk CHECK (estado IN ({$estados}))");
        DB::statement("ALTER TABLE creditos ADD CONSTRAINT creditos_origen_chk CHECK (origen_credito IN ('nuevo','renovacion','reestructura','refinanciamiento','unificacion','migracion') AND tipo_cliente IN ('nuevo','renovacion'))");
        // Créditos migrados (dominio Migración): sin solicitud/condiciones de Originación, con fecha de corte.
        DB::statement("ALTER TABLE creditos ADD CONSTRAINT creditos_migracion_chk CHECK (
            ((origen_credito = 'migracion') = (fecha_corte_migracion IS NOT NULL))
            AND (origen_credito = 'migracion' OR (solicitud_credito_id IS NOT NULL AND condiciones_aprobadas_id IS NOT NULL)))");
        // Número de contrato único por empresa. Un crédito migrado revertido (cancelado) libera su número
        // para volver a importarlo corregido.
        DB::statement("CREATE UNIQUE INDEX creditos_empresa_id_numero_contrato_unique ON creditos (empresa_id, numero_contrato) WHERE NOT (origen_credito = 'migracion' AND estado = 'cancelado')");
        DB::statement('CREATE INDEX creditos_numero_origen_idx ON creditos (empresa_id, numero_contrato_origen) WHERE numero_contrato_origen IS NOT NULL');
        DB::statement("ALTER TABLE creditos ADD CONSTRAINT creditos_frecuencia_chk CHECK (frecuencia IN ('diaria','semanal','catorcenal','quincenal','mensual','bimestral','trimestral','semestral','anual'))");
        // Los créditos migrados conservan el número de Lendus aunque no siga el formato CoreLana.
        DB::statement("ALTER TABLE creditos ADD CONSTRAINT creditos_numero_chk CHECK (numero_contrato ~ '^[A-Z]{3}[0-9]{2}[A-Z][0-9]{4,}$' OR (origen_credito = 'migracion' AND numero_contrato ~ '^[A-Za-z0-9][A-Za-z0-9/_.-]{0,19}$'))");
        DB::statement("ALTER TABLE creditos ADD CONSTRAINT creditos_montos_chk CHECK (monto > 0 AND principal >= monto AND desembolso_neto > 0 AND desembolso_neto <= monto AND plazo > 0 AND periodos_gracia < plazo AND tasa_anual >= 0 AND tasa_moratoria_anual >= 0 AND moneda ~ '^[A-Z]{3}$' AND ciclo >= 1)");
        DB::statement("ALTER TABLE creditos ADD CONSTRAINT creditos_codigos_chk CHECK (subestatus IS NULL OR subestatus ~ '^[a-z0-9][a-z0-9_-]{0,39}$')");
        DB::statement("ALTER TABLE creditos ADD CONSTRAINT creditos_etiquetas_chk CHECK (jsonb_typeof(etiquetas) = 'array')");
        DB::statement("ALTER TABLE creditos ADD CONSTRAINT creditos_pago_sostenido_chk CHECK (
            (pago_sostenido_motivo IS NULL OR pago_sostenido_motivo IN ('reestructura','cartera_vencida'))
            AND (NOT pago_sostenido_requerido OR (pago_sostenido_motivo IS NOT NULL AND pago_sostenido_desde IS NOT NULL))
            AND (pago_sostenido_alcanzado_en IS NULL OR pago_sostenido_requerido))");
        // Un crédito activo o terminado por pago/castigo ya fue desembolsado y tiene calendario.
        DB::statement("ALTER TABLE creditos ADD CONSTRAINT creditos_fechas_chk CHECK (
            (estado IN ('pendiente_desembolso','cancelado') OR (fecha_desembolso IS NOT NULL AND calendario_vigente_id IS NOT NULL AND fecha_vencimiento IS NOT NULL))
            AND (estado <> 'liquidado' OR fecha_liquidacion IS NOT NULL)
            AND (estado <> 'castigado' OR castigado_en IS NOT NULL)
            AND (fecha_primer_pago IS NULL OR fecha_desembolso IS NULL OR fecha_primer_pago > fecha_desembolso))");
        DB::statement('CREATE INDEX creditos_numero_trgm ON creditos USING gin (numero_contrato gin_trgm_ops)');
        // Búsqueda global por prefijo de contrato (LIKE 'ORI26S%') con B-tree independiente de la intercalación.
        DB::statement('CREATE INDEX creditos_numero_prefijo_idx ON creditos (empresa_id, numero_contrato text_pattern_ops)');
        DB::statement('CREATE INDEX creditos_etiquetas_gin ON creditos USING gin (etiquetas)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION creditos_proteger() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Los créditos no se eliminan: se cancelan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.empresa_id IS DISTINCT FROM OLD.empresa_id
                   OR NEW.uuid IS DISTINCT FROM OLD.uuid
                   OR NEW.numero_contrato IS DISTINCT FROM OLD.numero_contrato
                   OR NEW.solicitud_credito_id IS DISTINCT FROM OLD.solicitud_credito_id
                   OR NEW.condiciones_aprobadas_id IS DISTINCT FROM OLD.condiciones_aprobadas_id
                   OR NEW.cliente_id IS DISTINCT FROM OLD.cliente_id
                   OR NEW.persona_id IS DISTINCT FROM OLD.persona_id
                   OR NEW.producto_crediticio_id IS DISTINCT FROM OLD.producto_crediticio_id
                   OR NEW.version_producto_id IS DISTINCT FROM OLD.version_producto_id
                   OR NEW.monto IS DISTINCT FROM OLD.monto
                   OR NEW.promotor_usuario_id IS DISTINCT FROM OLD.promotor_usuario_id
                   OR NEW.origen_credito IS DISTINCT FROM OLD.origen_credito
                   OR NEW.ciclo IS DISTINCT FROM OLD.ciclo THEN
                    RAISE EXCEPTION 'Columnas de identidad/originación del crédito % son inmutables', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.fecha_desembolso IS NOT NULL AND NEW.fecha_desembolso IS DISTINCT FROM OLD.fecha_desembolso THEN
                    RAISE EXCEPTION 'La fecha de desembolso del crédito % ya no puede cambiar', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                -- liquidado solo se reabre por el reverso del pago que lo liquidó (LibroCredito/ServicioCredito).
                IF OLD.estado = 'liquidado' AND NEW.estado NOT IN ('liquidado','vigente','vencido') THEN
                    RAISE EXCEPTION 'El crédito % liquidado solo puede reabrirse por reverso', OLD.id USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado IN ('castigado','reestructurado','cancelado') AND NEW.estado IS DISTINCT FROM OLD.estado THEN
                    RAISE EXCEPTION 'El crédito % está en estado final (%)', OLD.id, OLD.estado USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER creditos_proteger BEFORE UPDATE OR DELETE ON creditos FOR EACH ROW EXECUTE FUNCTION creditos_proteger();
        SQL);

        Schema::create('historial_estado_credito', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('credito_id');
            $table->string('estado_anterior', 25)->nullable();
            $table->string('estado_nuevo', 25);
            $table->string('subestatus', 40)->nullable();
            $table->string('motivo', 500);
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('fecha_valor')->nullable();
            $table->jsonb('metadatos')->nullable();
            $table->timestampTz('ocurrido_en')->useCurrent();

            $table->index(['empresa_id', 'credito_id', 'ocurrido_en']);
            $table->foreign(['empresa_id', 'credito_id'])->references(['empresa_id', 'id'])->on('creditos')->restrictOnDelete();
        });
        DB::statement('CREATE TRIGGER historial_estado_credito_inmutable BEFORE UPDATE OR DELETE ON historial_estado_credito FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');
    }

    public function down(): void
    {
        Schema::dropIfExists('historial_estado_credito');
        Schema::dropIfExists('creditos');
        DB::statement('DROP FUNCTION IF EXISTS creditos_proteger()');
    }
};
