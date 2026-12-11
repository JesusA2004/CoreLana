<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Originación (1/4): prospectos, solicitudes de crédito, historial de estados,
 * verificaciones (bloqueos, conflictos, elegibilidad, exposición), avales y garantías.
 *
 * Decisiones (docs/originacion.md):
 *  - La solicitud fija producto_crediticio_id + version_producto_id al capturarse; un trigger
 *    impide cambiarlos (y folio, cliente, empresa). Monto/plazo/frecuencia solo se editan en captura
 *    o devuelta_a_promotor (mesa de control la regresa con observaciones).
 *  - Integridad multiempresa con FK compuestas (id, empresa_id) entre la solicitud y sus hijos
 *    y hacia versiones_producto.
 *  - El historial de estados es inmutable (trigger) y sus marcas de tiempo alimentan los reportes de SLA.
 *  - FK hacia tablas de dominios con migraciones POSTERIORES (patrón acordado de FK hacia atrás): la
 *    restricción la agrega la migración del dominio referenciado con ALTER TABLE solicitudes_credito:
 *    fuente_fondeo_id (Fondeo 2026_01_20_000100), grupo_id (Grupos 2026_01_20_000200), ruta_id (Rutas 2026_01_13_000100).
 */
return new class extends Migration
{
    private const ESTADOS_SOLICITUD = ['captura', 'en_mesa_control', 'en_investigacion', 'en_analisis', 'dictaminada', 'en_comite',
        'aprobada', 'rechazada', 'contrapropuesta', 'aceptada_por_cliente', 'rechazada_por_cliente', 'contrato_generado', 'contrato_firmado',
        'lista_para_desembolso', 'cancelada', 'expirada', 'devuelta_a_promotor'];

    public function up(): void
    {
        Schema::create('prospectos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('nombre_completo', 250);
            $table->text('telefono_cifrado')->nullable();
            $table->text('correo_cifrado')->nullable();
            $table->text('curp_cifrado')->nullable()->comment('Para verificar bloqueos antes de existir la persona');
            $table->string('origen', 20)->comment('referido, campana, visita_campo, sucursal, web, app, telefono, otro');
            $table->string('estado', 20)->default('nuevo');
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->restrictOnDelete();
            $table->foreignId('nodo_id')->nullable()->constrained('nodos_operativos')->restrictOnDelete();
            $table->foreignId('asignado_usuario_id')->nullable()->constrained('users')->nullOnDelete()->comment('Ejecutivo o gestor responsable');
            $table->foreignId('producto_crediticio_id')->nullable()->constrained('productos_crediticios')->restrictOnDelete();
            $table->decimal('monto_interes', 24, 2)->nullable();
            $table->text('notas')->nullable();
            $table->foreignId('persona_id')->nullable()->constrained('personas')->restrictOnDelete();
            $table->foreignId('cliente_id')->nullable()->constrained('clientes')->restrictOnDelete();
            $table->timestampTz('convertido_en')->nullable();
            $table->string('motivo_descarte', 300)->nullable();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'estado', 'created_at']);
            $table->index(['empresa_id', 'asignado_usuario_id', 'estado']);
            $table->index(['empresa_id', 'sucursal_id']);
        });
        DB::statement("ALTER TABLE prospectos ADD CONSTRAINT prospectos_estado_chk CHECK (estado IN ('nuevo','contactado','calificado','convertido','descartado'))");
        DB::statement("ALTER TABLE prospectos ADD CONSTRAINT prospectos_origen_chk CHECK (origen IN ('referido','campana','visita_campo','sucursal','web','app','telefono','otro'))");
        DB::statement('ALTER TABLE prospectos ADD CONSTRAINT prospectos_monto_chk CHECK (monto_interes IS NULL OR monto_interes > 0)');
        DB::statement("ALTER TABLE prospectos ADD CONSTRAINT prospectos_conversion_chk CHECK ((estado = 'convertido') = (cliente_id IS NOT NULL AND convertido_en IS NOT NULL))");

        Schema::create('solicitudes_credito', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 40);
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete()->comment('Titular (persona del cliente)');
            $table->foreignId('prospecto_id')->nullable()->constrained('prospectos')->restrictOnDelete();
            $table->unsignedBigInteger('producto_crediticio_id');
            $table->unsignedBigInteger('version_producto_id')->comment('Versión vigente al capturar; inmutable');
            $table->foreignId('sucursal_id')->constrained('sucursales')->restrictOnDelete();
            $table->foreignId('nodo_id')->nullable()->constrained('nodos_operativos')->restrictOnDelete();
            $table->foreignId('ejecutivo_usuario_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('gestor_usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('analista_usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('capturado_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('promotor_usuario_id')->constrained('users')->restrictOnDelete()
                ->comment('Promotor/originador (clave de promotor visible en colaboradores); por defecto el ejecutivo');
            $table->foreignId('coordinador_usuario_id')->nullable()->constrained('users')->restrictOnDelete()->comment('Coordinador (grupos/comisionistas)');
            $table->string('origen_credito', 20)->default('nuevo')->comment('nuevo, renovacion, reestructura, refinanciamiento, unificacion');
            $table->unsignedBigInteger('fuente_fondeo_id')->nullable()->comment('FK compuesta (empresa_id, fuente_fondeo_id) → fuentes_fondeo; la agrega 2026_01_20_000100 (Fondeo)');
            $table->unsignedBigInteger('grupo_id')->nullable()->comment('FK compuesta (empresa_id, grupo_id) → grupos_solidarios; la agrega 2026_01_20_000200 (Grupos)');
            $table->unsignedBigInteger('ruta_id')->nullable()->comment('FK compuesta (empresa_id, ruta_id) → rutas; la agrega 2026_01_13_000100 (Rutas)');
            $table->string('medio_divulgacion', 40)->nullable()->comment('Código del medio por el que se enteró el cliente (catálogo libre)');
            $table->string('subestatus', 40)->nullable()->comment('Código de catálogo libre por empresa; complementa (no sustituye) la máquina de estados');
            $table->decimal('monto_solicitado', 24, 2);
            $table->unsignedSmallInteger('plazo')->comment('Número de cuotas');
            $table->string('frecuencia', 20);
            $table->unsignedSmallInteger('periodos_gracia')->default(0);
            $table->string('destino', 40)->comment('capital_trabajo, activo_fijo, consumo, vivienda, educacion, salud, pago_deudas, otro');
            $table->string('destino_detalle', 500)->nullable();
            $table->string('canal', 20)->comment('sucursal, campo, app, web, telefono');
            $table->date('fecha_solicitud');
            $table->date('fecha_desembolso_estimada');
            $table->date('fecha_primer_pago_estimada')->nullable();
            $table->string('estado', 30)->default('captura');
            $table->timestampTz('estado_cambiado_en');
            $table->string('instancia_aprobacion', 40)->nullable()->comment('Nivel requerido según niveles_autorizacion_producto (p. ej. gerente_sucursal, comite)');
            $table->unsignedSmallInteger('aprobaciones_requeridas')->nullable();
            $table->unsignedSmallInteger('ronda_aprobacion')->default(1)->comment('2 tras aceptar una contrapropuesta');
            $table->timestampsTz();

            $table->unique(['id', 'empresa_id']);
            $table->unique(['empresa_id', 'folio']);
            $table->index(['empresa_id', 'estado', 'estado_cambiado_en']);
            $table->index(['empresa_id', 'sucursal_id', 'estado']);
            $table->index(['empresa_id', 'ejecutivo_usuario_id', 'estado']);
            $table->index(['empresa_id', 'cliente_id']);
            $table->index(['empresa_id', 'fuente_fondeo_id']);
            $table->index(['empresa_id', 'grupo_id']);
            $table->index(['empresa_id', 'ruta_id']);
            $table->foreign(['producto_crediticio_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('productos_crediticios')->restrictOnDelete();
            $table->foreign(['version_producto_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('versiones_producto')->restrictOnDelete();
        });
        $estados = "'".implode("','", self::ESTADOS_SOLICITUD)."'";
        DB::statement("ALTER TABLE solicitudes_credito ADD CONSTRAINT solicitudes_credito_estado_chk CHECK (estado IN ({$estados}))");
        DB::statement("ALTER TABLE solicitudes_credito ADD CONSTRAINT solicitudes_credito_frecuencia_chk CHECK (frecuencia IN ('diaria','semanal','catorcenal','quincenal','mensual','bimestral','trimestral','semestral','anual'))");
        DB::statement("ALTER TABLE solicitudes_credito ADD CONSTRAINT solicitudes_credito_canal_chk CHECK (canal IN ('sucursal','campo','app','web','telefono'))");
        DB::statement("ALTER TABLE solicitudes_credito ADD CONSTRAINT solicitudes_credito_destino_chk CHECK (destino IN ('capital_trabajo','activo_fijo','consumo','vivienda','educacion','salud','pago_deudas','otro'))");
        DB::statement("ALTER TABLE solicitudes_credito ADD CONSTRAINT solicitudes_credito_origen_chk CHECK (origen_credito IN ('nuevo','renovacion','reestructura','refinanciamiento','unificacion'))");
        DB::statement("ALTER TABLE solicitudes_credito ADD CONSTRAINT solicitudes_credito_codigos_chk CHECK ((subestatus IS NULL OR subestatus ~ '^[a-z0-9][a-z0-9_-]{0,39}$') AND (medio_divulgacion IS NULL OR medio_divulgacion ~ '^[a-z0-9][a-z0-9_-]{0,39}$'))");
        DB::statement('CREATE INDEX solicitudes_credito_promotor_idx ON solicitudes_credito (empresa_id, promotor_usuario_id, estado)');
        DB::statement('CREATE INDEX solicitudes_credito_subestatus_idx ON solicitudes_credito (empresa_id, subestatus) WHERE subestatus IS NOT NULL');
        DB::statement('ALTER TABLE solicitudes_credito ADD CONSTRAINT solicitudes_credito_montos_chk CHECK (monto_solicitado > 0 AND plazo > 0 AND periodos_gracia < plazo AND ronda_aprobacion >= 1)');
        DB::statement('ALTER TABLE solicitudes_credito ADD CONSTRAINT solicitudes_credito_fechas_chk CHECK (fecha_desembolso_estimada >= fecha_solicitud AND (fecha_primer_pago_estimada IS NULL OR fecha_primer_pago_estimada > fecha_desembolso_estimada))');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION originacion_proteger_solicitud() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las solicitudes de crédito no se eliminan: se cancelan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.empresa_id IS DISTINCT FROM OLD.empresa_id
                   OR NEW.folio IS DISTINCT FROM OLD.folio
                   OR NEW.cliente_id IS DISTINCT FROM OLD.cliente_id
                   OR NEW.persona_id IS DISTINCT FROM OLD.persona_id
                   OR NEW.producto_crediticio_id IS DISTINCT FROM OLD.producto_crediticio_id
                   OR NEW.version_producto_id IS DISTINCT FROM OLD.version_producto_id
                   OR NEW.capturado_por IS DISTINCT FROM OLD.capturado_por
                   OR (OLD.estado <> 'captura' AND NEW.origen_credito IS DISTINCT FROM OLD.origen_credito)
                   OR NEW.fecha_solicitud IS DISTINCT FROM OLD.fecha_solicitud THEN
                    RAISE EXCEPTION 'Solicitud %: folio, cliente, producto y versión de producto son inmutables', OLD.folio
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado NOT IN ('captura','devuelta_a_promotor') AND (
                       NEW.monto_solicitado IS DISTINCT FROM OLD.monto_solicitado
                    OR NEW.plazo IS DISTINCT FROM OLD.plazo
                    OR NEW.frecuencia IS DISTINCT FROM OLD.frecuencia
                    OR NEW.periodos_gracia IS DISTINCT FROM OLD.periodos_gracia
                    OR NEW.sucursal_id IS DISTINCT FROM OLD.sucursal_id) THEN
                    RAISE EXCEPTION 'Solicitud %: las condiciones solicitadas solo se editan en captura o devuelta al promotor', OLD.folio
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF OLD.estado IN ('rechazada','rechazada_por_cliente','cancelada','expirada','lista_para_desembolso')
                   AND NEW.estado IS DISTINCT FROM OLD.estado THEN
                    RAISE EXCEPTION 'Solicitud %: estado final %', OLD.folio, OLD.estado USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER solicitudes_credito_proteger
                BEFORE UPDATE OR DELETE ON solicitudes_credito
                FOR EACH ROW EXECUTE FUNCTION originacion_proteger_solicitud();
        SQL);

        // Etiquetas: tabla hija (no text[]) para indexar/filtrar por etiqueta entre solicitudes,
        // registrar quién y cuándo la puso, y que Créditos herede/reporte etiquetas por contrato.
        Schema::create('etiquetas_solicitud', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->string('etiqueta', 60);
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->nullable();

            $table->unique(['solicitud_credito_id', 'etiqueta']);
            $table->index(['empresa_id', 'etiqueta']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE etiquetas_solicitud ADD CONSTRAINT etiquetas_solicitud_chk CHECK (etiqueta ~ '^[a-z0-9][a-z0-9_-]{0,59}$')");

        Schema::create('historial_estado_solicitud', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->string('estado_anterior', 30)->nullable();
            $table->string('estado_nuevo', 30);
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo', 1000)->nullable();
            $table->jsonb('metadatos')->nullable()->comment('Referencias (uuid de dictamen, sesión, contrato...); sin PII');
            $table->timestampTz('ocurrido_en');

            $table->index(['empresa_id', 'solicitud_credito_id', 'ocurrido_en']);
            $table->index(['empresa_id', 'estado_nuevo', 'ocurrido_en']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER historial_estado_solicitud_inmutable
                BEFORE UPDATE OR DELETE ON historial_estado_solicitud
                FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();
        SQL);

        Schema::create('verificaciones_solicitud', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id')->nullable()->comment('NULL si la captura fue rechazada por la verificación');
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete()->comment('Persona verificada (titular o aval)');
            $table->string('tipo', 30)->comment('bloqueos, conflicto_interes, elegibilidad, rangos_producto, exposicion, garantias, capacidad_pago');
            $table->string('momento', 20)->comment('captura, aprobacion, lista_desembolso');
            $table->string('resultado', 20)->comment('aprobada, observada, rechazada');
            $table->jsonb('detalle')->nullable()->comment('Mensajes y tipos de bloqueo; sin PII ni motivos de otras empresas');
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('verificado_en');

            $table->index(['empresa_id', 'solicitud_credito_id', 'tipo']);
            $table->index(['empresa_id', 'persona_id', 'verificado_en']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE verificaciones_solicitud ADD CONSTRAINT verificaciones_solicitud_chk CHECK (
            tipo IN ('bloqueos','conflicto_interes','elegibilidad','rangos_producto','exposicion','garantias','capacidad_pago')
            AND momento IN ('captura','aprobacion','lista_desembolso')
            AND resultado IN ('aprobada','observada','rechazada'))");
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER verificaciones_solicitud_inmutable
                BEFORE UPDATE OR DELETE ON verificaciones_solicitud
                FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();
        SQL);

        Schema::create('avales_solicitud', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete()->comment('Aval / obligado solidario');
            $table->foreignId('relacion_persona_id')->constrained('relaciones_personas')->restrictOnDelete()->comment('Relación vigente titular → aval (Personas)');
            $table->string('tipo', 30)->comment('aval, obligado_solidario');
            $table->boolean('vigente')->default(true);
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'solicitud_credito_id']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE avales_solicitud ADD CONSTRAINT avales_solicitud_tipo_chk CHECK (tipo IN ('aval','obligado_solidario'))");
        DB::statement('CREATE UNIQUE INDEX avales_solicitud_vigente_uq ON avales_solicitud (empresa_id, solicitud_credito_id, persona_id) WHERE vigente');

        Schema::create('garantias', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->string('tipo', 20)->comment('prendaria, hipotecaria, liquida, fiduciaria, otra');
            $table->string('descripcion', 1000);
            $table->decimal('valor_estimado', 24, 2);
            $table->decimal('valor_avaluo', 24, 2)->nullable();
            $table->char('moneda', 3)->default('MXN');
            $table->foreignId('propietario_persona_id')->nullable()->constrained('personas')->restrictOnDelete();
            $table->boolean('vigente')->default(true);
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'solicitud_credito_id']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE garantias ADD CONSTRAINT garantias_chk CHECK (tipo IN ('prendaria','hipotecaria','liquida','fiduciaria','otra') AND valor_estimado > 0 AND (valor_avaluo IS NULL OR valor_avaluo > 0))");

        Schema::create('garantias_documentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('garantia_id')->constrained('garantias')->restrictOnDelete();
            $table->foreignId('documento_id')->constrained('documentos')->restrictOnDelete()->comment('Documento (Personas): factura, escritura, avalúo...');
            $table->timestampTz('created_at')->nullable();

            $table->unique(['garantia_id', 'documento_id']);
            $table->index(['empresa_id', 'garantia_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('garantias_documentos');
        Schema::dropIfExists('garantias');
        Schema::dropIfExists('avales_solicitud');
        Schema::dropIfExists('verificaciones_solicitud');
        Schema::dropIfExists('historial_estado_solicitud');
        Schema::dropIfExists('etiquetas_solicitud');
        Schema::dropIfExists('solicitudes_credito');
        DB::unprepared('DROP FUNCTION IF EXISTS originacion_proteger_solicitud()');
        Schema::dropIfExists('prospectos');
    }
};
