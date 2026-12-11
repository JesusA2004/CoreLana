<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Gastos (egresos / OPEX). Ver docs/gastos.md.
 *
 *  - clasificaciones_gasto: catálogo configurable de clasificación KPI (tipo_kpi + banderas
 *    cuenta_para_opex / cuenta_para_ebitda) que usa Reportes para OPEX/EBITDA (sección D.5 del análisis Lendus).
 *  - categorias_gasto: jerárquica (padre), cuenta contable, comprobante obligatorio, umbrales de
 *    autorización simple y dual, IVA, nombre equivalente en Lendus.
 *  - proveedores_gasto: RFC cifrado + hash HMAC (sal por empresa) + máscara.
 *  - gastos: solicitud de gasto con máquina de estados reforzada por trigger, CHECK total = subtotal + iva,
 *    parte empleado/empresa, referencia al movimiento de caja o a la cuenta bancaria.
 *  - gastos.corte_id: corte en que se reporta el gasto aplicado (pagado/comprobado/reversado); el
 *    trigger solo permite asignarlo una vez (NULL → valor) sin otros cambios (ADR 0005).
 *  - autorizaciones_gasto, historial_estados_gasto, comprobantes_gasto: INMUTABLES.
 *  - plantillas_gasto_recurrente: generación de borradores idempotente por (plantilla, periodo)
 *    garantizada por índice único parcial en gastos.
 *  - Atribución para estadísticas («cuánto me cuesta este gestor»): gastos.alcance_atribucion
 *    (individual | ruta | sucursal | zona | region | empresa) + colaborador/ruta atribuidos, o
 *    prorrateo (prorrateos_gasto) cuya suma = 100 % y = monto_empresa, verificada por trigger de
 *    restricción DIFERIDO (se valida al COMMIT o con SET CONSTRAINTS ... IMMEDIATE).
 */
return new class extends Migration
{
    private const INMUTABLES = ['autorizaciones_gasto', 'historial_estados_gasto', 'comprobantes_gasto'];

    private const ESTADOS = "'borrador','solicitado','autorizado','pagado','comprobado','rechazado','cancelado','reversado'";

    private const MEDIOS = "'efectivo_caja','transferencia','cheque','tarjeta_empresa'";

    private const ALCANCES = "'individual','ruta','sucursal','zona','region','empresa'";

    public function up(): void
    {
        Schema::create('clasificaciones_gasto', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40);
            $table->string('nombre', 150);
            $table->string('tipo_kpi', 30)->comment('opex | nomina_empleado | nomina_cubierta_noi | fondeo_intersucursal | excedente_corporativo | polizas | otro_excluido');
            $table->boolean('cuenta_para_opex')->default(true);
            $table->boolean('cuenta_para_ebitda')->default(true);
            $table->boolean('activa')->default(true);
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
            $table->unique(['empresa_id', 'id']);
        });
        DB::statement("ALTER TABLE clasificaciones_gasto ADD CONSTRAINT clasificaciones_gasto_tipo_chk CHECK (tipo_kpi IN ('opex','nomina_empleado','nomina_cubierta_noi','fondeo_intersucursal','excedente_corporativo','polizas','otro_excluido'))");
        DB::statement("ALTER TABLE clasificaciones_gasto ADD CONSTRAINT clasificaciones_gasto_clave_chk CHECK (clave ~ '^[a-z][a-z0-9_]{1,39}$')");

        Schema::create('categorias_gasto', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('padre_id')->nullable();
            $table->string('clave', 40);
            $table->string('nombre', 150);
            $table->unsignedBigInteger('clasificacion_id')->nullable()->comment('NULL = hereda la del padre');
            $table->foreignId('cuenta_contable_id')->nullable()->constrained('cuentas_contables')->restrictOnDelete()->comment('NULL = hereda la del padre');
            $table->boolean('requiere_comprobante')->default(true);
            $table->decimal('requiere_autorizacion_desde', 24, 2)->nullable()->comment('Total desde el cual se exige autorización; NULL = siempre');
            $table->decimal('autorizacion_dual_desde', 24, 2)->nullable()->comment('Total desde el cual se exigen dos autorizadores; NULL = solo si la política de Seguridad lo exige');
            $table->boolean('iva_aplicable')->default(true);
            $table->decimal('tasa_iva', 20, 12)->default('0.16')->comment('Fracción (0.16 = 16 %)');
            $table->string('nombre_lendus', 150)->nullable()->comment('Texto de categoría/concepto en la exportación compatible Lendus');
            $table->string('alcance_por_omision', 10)->nullable()->comment('Atribución sugerida (gasolina → individual, renta → sucursal); NULL = hereda del padre');
            $table->boolean('activa')->default(true);
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'padre_id']);
            $table->foreign(['empresa_id', 'padre_id'])->references(['empresa_id', 'id'])->on('categorias_gasto')->restrictOnDelete();
            $table->foreign(['empresa_id', 'clasificacion_id'])->references(['empresa_id', 'id'])->on('clasificaciones_gasto')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE categorias_gasto ADD CONSTRAINT categorias_gasto_raiz_chk CHECK (padre_id IS NOT NULL OR (clasificacion_id IS NOT NULL))');
        DB::statement('ALTER TABLE categorias_gasto ADD CONSTRAINT categorias_gasto_padre_chk CHECK (padre_id IS NULL OR padre_id <> id)');
        DB::statement('ALTER TABLE categorias_gasto ADD CONSTRAINT categorias_gasto_alcance_chk CHECK (alcance_por_omision IS NULL OR alcance_por_omision IN ('.self::ALCANCES.'))');
        DB::statement('ALTER TABLE categorias_gasto ADD CONSTRAINT categorias_gasto_montos_chk CHECK (coalesce(requiere_autorizacion_desde, 0) >= 0 AND coalesce(autorizacion_dual_desde, 0) >= 0 AND tasa_iva >= 0 AND tasa_iva < 1)');

        Schema::create('proveedores_gasto', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('nombre', 250);
            $table->text('rfc_cifrado')->nullable();
            $table->char('rfc_hash', 64)->nullable()->comment('HMAC-SHA256 con sal por empresa (búsqueda exacta y unicidad)');
            $table->string('rfc_mascara', 20)->nullable();
            $table->boolean('activo')->default(true);
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'nombre']);
        });
        DB::statement('ALTER TABLE proveedores_gasto ADD CONSTRAINT proveedores_gasto_rfc_chk CHECK ((rfc_cifrado IS NULL) = (rfc_hash IS NULL))');
        DB::statement('CREATE UNIQUE INDEX proveedores_gasto_rfc_unico ON proveedores_gasto (empresa_id, rfc_hash) WHERE rfc_hash IS NOT NULL');

        Schema::create('plantillas_gasto_recurrente', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('nombre', 150);
            $table->unsignedBigInteger('categoria_id');
            $table->unsignedBigInteger('proveedor_id')->nullable();
            $table->unsignedBigInteger('sucursal_id');
            $table->unsignedBigInteger('nodo_operativo_id')->nullable();
            $table->foreignId('centro_costo_id')->nullable()->constrained('centros_costos')->restrictOnDelete();
            $table->string('concepto', 300);
            $table->decimal('subtotal', 24, 2);
            $table->decimal('iva', 24, 2)->default(0);
            $table->decimal('total', 24, 2);
            $table->char('moneda', 3)->default('MXN');
            $table->string('medio_pago', 20);
            $table->unsignedBigInteger('cuenta_bancaria_id')->nullable();
            $table->foreignId('responsable_id')->constrained('users')->restrictOnDelete()->comment('Usuario que figura como solicitante del borrador generado');
            $table->string('alcance_atribucion', 10)->nullable()->comment('NULL = el de la categoría');
            $table->foreignId('atribuido_usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('atribuido_ruta_id')->nullable();
            $table->string('periodicidad', 15)->comment('semanal | quincenal | mensual | bimestral | trimestral | semestral | anual');
            $table->unsignedSmallInteger('dia')->default(1)->comment('Día del mes (1-31, se ajusta al último día) o de la semana ISO (1-7) en semanal');
            $table->date('vigente_desde');
            $table->date('vigente_hasta')->nullable();
            $table->string('ultimo_periodo_generado', 12)->nullable();
            $table->boolean('activa')->default(true);
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'activa']);
            $table->foreign(['empresa_id', 'categoria_id'])->references(['empresa_id', 'id'])->on('categorias_gasto')->restrictOnDelete();
            $table->foreign(['empresa_id', 'proveedor_id'])->references(['empresa_id', 'id'])->on('proveedores_gasto')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'nodo_operativo_id'])->references(['empresa_id', 'id'])->on('nodos_operativos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cuenta_bancaria_id'])->references(['empresa_id', 'id'])->on('cuentas_bancarias')->restrictOnDelete();
            $table->foreign(['empresa_id', 'atribuido_ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE plantillas_gasto_recurrente ADD CONSTRAINT plantillas_gasto_alcance_chk CHECK (alcance_atribucion IS NULL OR alcance_atribucion IN ('.self::ALCANCES.'))');
        DB::statement('ALTER TABLE plantillas_gasto_recurrente ADD CONSTRAINT plantillas_gasto_montos_chk CHECK (subtotal >= 0 AND iva >= 0 AND total > 0 AND total = subtotal + iva)');
        DB::statement("ALTER TABLE plantillas_gasto_recurrente ADD CONSTRAINT plantillas_gasto_periodicidad_chk CHECK (periodicidad IN ('semanal','quincenal','mensual','bimestral','trimestral','semestral','anual'))");
        DB::statement('ALTER TABLE plantillas_gasto_recurrente ADD CONSTRAINT plantillas_gasto_medio_chk CHECK (medio_pago IN ('.self::MEDIOS.'))');
        DB::statement("ALTER TABLE plantillas_gasto_recurrente ADD CONSTRAINT plantillas_gasto_dia_chk CHECK (dia BETWEEN 1 AND 31 AND (periodicidad <> 'semanal' OR dia BETWEEN 1 AND 7))");
        DB::statement('ALTER TABLE plantillas_gasto_recurrente ADD CONSTRAINT plantillas_gasto_vigencia_chk CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)');

        Schema::create('gastos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 40);
            $table->unsignedBigInteger('sucursal_id');
            $table->unsignedBigInteger('nodo_operativo_id')->nullable();
            $table->foreignId('centro_costo_id')->nullable()->constrained('centros_costos')->restrictOnDelete();
            $table->unsignedBigInteger('categoria_id');
            $table->unsignedBigInteger('clasificacion_id')->comment('Clasificación KPI efectiva (fotografía al registrar/editar)');
            $table->foreignId('cuenta_contable_id')->nullable()->constrained('cuentas_contables')->restrictOnDelete()->comment('Cuenta de gasto efectiva (fotografía)');
            $table->unsignedBigInteger('proveedor_id')->nullable();
            $table->unsignedBigInteger('plantilla_id')->nullable();
            $table->string('periodo_recurrente', 12)->nullable();
            $table->unsignedBigInteger('zona_id')->nullable()->comment('Fotografía de la zona de la sucursal (estadísticas)');
            $table->unsignedBigInteger('region_id')->nullable()->comment('Fotografía de la región de la sucursal (estadísticas)');
            $table->string('alcance_atribucion', 10)->default('sucursal')->comment('individual | ruta | sucursal | zona | region | empresa');
            $table->foreignId('atribuido_usuario_id')->nullable()->constrained('users')->restrictOnDelete()->comment('Colaborador beneficiario (obligatorio en individual sin prorrateo)');
            $table->unsignedBigInteger('atribuido_ruta_id')->nullable()->comment('Ruta beneficiaria (obligatoria en ruta sin prorrateo)');
            $table->boolean('prorrateado')->default(false)->comment('true = la atribución está en prorrateos_gasto');
            $table->unsignedBigInteger('sucursal_destino_id')->nullable()->comment('Préstamos intersucursales');
            $table->string('concepto', 300);
            $table->string('observacion', 1000)->nullable();
            $table->string('justificacion', 1000)->nullable();
            $table->decimal('subtotal', 24, 2);
            $table->decimal('iva', 24, 2)->default(0);
            $table->decimal('total', 24, 2);
            $table->decimal('monto_empleado', 24, 2)->default(0)->comment('Parte que absorbe el empleado (Lendus: Monto pagado empleado)');
            $table->decimal('monto_empresa', 24, 2)->comment('Parte que paga la empresa (Lendus: Monto pagado empresa)');
            $table->char('moneda', 3)->default('MXN');
            $table->date('fecha_gasto')->comment('Fecha de negocio (zona de la empresa)');
            $table->timestampTz('registrado_en');
            $table->unsignedBigInteger('corte_id')->nullable()->comment('Corte en que se reporta el gasto aplicado (Reportes lo asigna al cerrar, ADR 0005; solo NULL → valor)');
            $table->string('medio_pago', 20);
            $table->unsignedBigInteger('cuenta_bancaria_id')->nullable();
            $table->string('referencia_pago', 100)->nullable()->comment('Referencia bancaria / número de cheque / últimos 4 de la tarjeta');
            $table->foreignId('caja_id')->nullable()->constrained('cajas')->restrictOnDelete()->comment('Caja propia del pagador (efectivo)');
            $table->foreignId('sesion_caja_id')->nullable()->constrained('sesiones_caja')->restrictOnDelete();
            $table->foreignId('movimiento_caja_id')->nullable()->constrained('movimientos_caja')->restrictOnDelete();
            $table->string('estado', 15)->default('borrador');
            $table->unsignedSmallInteger('aprobaciones_requeridas')->default(1);
            $table->foreignId('solicitado_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('solicitado_en')->nullable();
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->restrictOnDelete()->comment('Último autorizador');
            $table->timestampTz('autorizado_en')->nullable();
            $table->foreignId('pagado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('pagado_en')->nullable();
            $table->date('fecha_pago')->nullable();
            $table->foreignId('comprobado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('comprobado_en')->nullable();
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->restrictOnDelete()->comment('Quien rechazó, canceló o reversó');
            $table->timestampTz('cerrado_en')->nullable();
            $table->string('motivo_cierre', 500)->nullable();
            $table->foreignId('poliza_reconocimiento_id')->nullable()->constrained('polizas')->restrictOnDelete();
            $table->foreignId('poliza_pago_id')->nullable()->constrained('polizas')->restrictOnDelete();
            $table->foreignId('creado_por')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'fecha_gasto']);
            $table->index(['empresa_id', 'sucursal_id', 'fecha_gasto']);
            $table->index(['empresa_id', 'estado']);
            $table->index(['empresa_id', 'categoria_id']);
            $table->index(['empresa_id', 'clasificacion_id', 'fecha_gasto']);
            $table->index(['empresa_id', 'cuenta_bancaria_id', 'fecha_pago']);
            $table->index(['empresa_id', 'solicitado_por']);
            $table->index(['empresa_id', 'atribuido_usuario_id', 'fecha_gasto']);
            $table->index(['empresa_id', 'atribuido_ruta_id', 'fecha_gasto']);
            $table->index(['empresa_id', 'caja_id']);
            $table->index(['empresa_id', 'corte_id']);
            $table->foreign(['empresa_id', 'corte_id'])->references(['empresa_id', 'id'])->on('cortes')->restrictOnDelete();
            $table->foreign(['empresa_id', 'atribuido_ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'zona_id'])->references(['empresa_id', 'id'])->on('zonas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'region_id'])->references(['empresa_id', 'id'])->on('regiones')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_destino_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'nodo_operativo_id'])->references(['empresa_id', 'id'])->on('nodos_operativos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'categoria_id'])->references(['empresa_id', 'id'])->on('categorias_gasto')->restrictOnDelete();
            $table->foreign(['empresa_id', 'clasificacion_id'])->references(['empresa_id', 'id'])->on('clasificaciones_gasto')->restrictOnDelete();
            $table->foreign(['empresa_id', 'proveedor_id'])->references(['empresa_id', 'id'])->on('proveedores_gasto')->restrictOnDelete();
            $table->foreign(['empresa_id', 'plantilla_id'])->references(['empresa_id', 'id'])->on('plantillas_gasto_recurrente')->restrictOnDelete();
            $table->foreign(['empresa_id', 'cuenta_bancaria_id'])->references(['empresa_id', 'id'])->on('cuentas_bancarias')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE gastos ADD CONSTRAINT gastos_montos_chk CHECK (subtotal >= 0 AND iva >= 0 AND total > 0 AND total = subtotal + iva)');
        DB::statement('ALTER TABLE gastos ADD CONSTRAINT gastos_reparto_chk CHECK (monto_empleado >= 0 AND monto_empresa >= 0 AND monto_empleado + monto_empresa = total)');
        DB::statement('ALTER TABLE gastos ADD CONSTRAINT gastos_estado_chk CHECK (estado IN ('.self::ESTADOS.'))');
        DB::statement('ALTER TABLE gastos ADD CONSTRAINT gastos_medio_chk CHECK (medio_pago IN ('.self::MEDIOS.'))');
        DB::statement("ALTER TABLE gastos ADD CONSTRAINT gastos_moneda_chk CHECK (moneda ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE gastos ADD CONSTRAINT gastos_segregacion_chk CHECK (autorizado_por IS NULL OR autorizado_por <> solicitado_por)');
        DB::statement('ALTER TABLE gastos ADD CONSTRAINT gastos_aprobaciones_chk CHECK (aprobaciones_requeridas BETWEEN 0 AND 5)');
        DB::statement('ALTER TABLE gastos ADD CONSTRAINT gastos_recurrente_chk CHECK ((plantilla_id IS NULL) = (periodo_recurrente IS NULL))');
        DB::statement("ALTER TABLE gastos ADD CONSTRAINT gastos_pago_chk CHECK (
            estado NOT IN ('pagado','comprobado','reversado')
            OR (pagado_en IS NOT NULL AND pagado_por IS NOT NULL AND fecha_pago IS NOT NULL
                AND (medio_pago <> 'efectivo_caja' OR movimiento_caja_id IS NOT NULL)
                AND (medio_pago = 'efectivo_caja' OR cuenta_bancaria_id IS NOT NULL)))");
        DB::statement("ALTER TABLE gastos ADD CONSTRAINT gastos_cierre_chk CHECK (estado NOT IN ('rechazado','cancelado','reversado') OR (cerrado_por IS NOT NULL AND cerrado_en IS NOT NULL AND motivo_cierre IS NOT NULL))");
        DB::statement('ALTER TABLE gastos ADD CONSTRAINT gastos_alcance_chk CHECK (alcance_atribucion IN ('.self::ALCANCES.'))');
        DB::statement("ALTER TABLE gastos ADD CONSTRAINT gastos_atribucion_chk CHECK (
            (alcance_atribucion <> 'individual' OR prorrateado OR atribuido_usuario_id IS NOT NULL)
            AND (alcance_atribucion <> 'ruta' OR prorrateado OR atribuido_ruta_id IS NOT NULL)
            AND (alcance_atribucion = 'individual' OR atribuido_usuario_id IS NULL)
            AND (alcance_atribucion IN ('individual','ruta') OR atribuido_ruta_id IS NULL)
            AND (NOT prorrateado OR (atribuido_usuario_id IS NULL AND atribuido_ruta_id IS NULL)))");
        DB::statement('ALTER TABLE gastos ADD CONSTRAINT gastos_caja_chk CHECK ((movimiento_caja_id IS NULL) OR (caja_id IS NOT NULL AND sesion_caja_id IS NOT NULL))');
        DB::statement('CREATE UNIQUE INDEX gastos_recurrente_unico ON gastos (empresa_id, plantilla_id, periodo_recurrente) WHERE plantilla_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX gastos_movimiento_caja_unico ON gastos (movimiento_caja_id) WHERE movimiento_caja_id IS NOT NULL');

        // Máquina de estados e inmutabilidad de importes en PostgreSQL (garantía final, además del Enum).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION gastos_validar_cambio() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.estado <> 'borrador' THEN
                        RAISE EXCEPTION 'gastos: solo se elimina un gasto en borrador (estado %)', OLD.estado;
                    END IF;
                    RETURN OLD;
                END IF;

                -- Asignación de corte (ADR 0005): solo NULL → valor, solo en gastos aplicados y sin ningún
                -- otro cambio en la misma sentencia. Un corte asignado ya no cambia.
                IF NEW.corte_id IS DISTINCT FROM OLD.corte_id THEN
                    IF OLD.corte_id IS NOT NULL OR NEW.corte_id IS NULL
                       OR OLD.estado NOT IN ('pagado','comprobado','reversado')
                       OR (to_jsonb(NEW) - 'corte_id') <> (to_jsonb(OLD) - 'corte_id') THEN
                        RAISE EXCEPTION 'gastos: corte_id solo se asigna una vez (NULL -> valor) a un gasto aplicado y sin otros cambios';
                    END IF;
                    RETURN NEW;
                END IF;

                IF NEW.empresa_id <> OLD.empresa_id OR NEW.folio <> OLD.folio OR NEW.uuid <> OLD.uuid
                   OR NEW.solicitado_por <> OLD.solicitado_por OR NEW.registrado_en <> OLD.registrado_en THEN
                    RAISE EXCEPTION 'gastos: empresa, folio, uuid, solicitante y registro son inmutables';
                END IF;

                IF OLD.estado <> 'borrador' AND (
                    NEW.subtotal <> OLD.subtotal OR NEW.iva <> OLD.iva OR NEW.total <> OLD.total
                    OR NEW.monto_empleado <> OLD.monto_empleado OR NEW.monto_empresa <> OLD.monto_empresa
                    OR NEW.categoria_id <> OLD.categoria_id OR NEW.sucursal_id <> OLD.sucursal_id
                    OR NEW.medio_pago <> OLD.medio_pago OR NEW.fecha_gasto <> OLD.fecha_gasto OR NEW.moneda <> OLD.moneda
                    OR NEW.clasificacion_id <> OLD.clasificacion_id
                    OR NEW.alcance_atribucion <> OLD.alcance_atribucion OR NEW.prorrateado <> OLD.prorrateado
                    OR NEW.atribuido_usuario_id IS DISTINCT FROM OLD.atribuido_usuario_id
                    OR NEW.atribuido_ruta_id IS DISTINCT FROM OLD.atribuido_ruta_id) THEN
                    RAISE EXCEPTION 'gastos: los importes y datos de negocio solo cambian en borrador (estado %)', OLD.estado;
                END IF;

                IF OLD.movimiento_caja_id IS NOT NULL AND NEW.movimiento_caja_id IS DISTINCT FROM OLD.movimiento_caja_id THEN
                    RAISE EXCEPTION 'gastos: el movimiento de caja del pago es inmutable';
                END IF;

                IF NEW.estado <> OLD.estado AND NOT (
                    (OLD.estado = 'borrador'   AND NEW.estado IN ('solicitado','autorizado','cancelado')) OR
                    (OLD.estado = 'solicitado' AND NEW.estado IN ('autorizado','rechazado','cancelado')) OR
                    (OLD.estado = 'autorizado' AND NEW.estado IN ('pagado','cancelado')) OR
                    (OLD.estado = 'pagado'     AND NEW.estado IN ('comprobado','reversado')) OR
                    (OLD.estado = 'comprobado' AND NEW.estado IN ('reversado'))
                ) THEN
                    RAISE EXCEPTION 'gastos: transición de estado no permitida % -> %', OLD.estado, NEW.estado;
                END IF;

                IF OLD.estado IN ('rechazado','cancelado','reversado') THEN
                    RAISE EXCEPTION 'gastos: un gasto % es definitivo', OLD.estado;
                END IF;

                RETURN NEW;
            END $$;

            CREATE TRIGGER gastos_validar BEFORE UPDATE OR DELETE ON gastos
                FOR EACH ROW EXECUTE FUNCTION gastos_validar_cambio();
        SQL);

        Schema::create('autorizaciones_gasto', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('gasto_id');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 10)->comment('aprobado | rechazado');
            $table->unsignedSmallInteger('nivel')->default(1);
            $table->decimal('monto', 24, 2)->comment('Total del gasto al momento de la decisión');
            $table->string('comentario', 500)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['gasto_id', 'usuario_id']);
            $table->index(['empresa_id', 'usuario_id']);
            $table->foreign(['empresa_id', 'gasto_id'])->references(['empresa_id', 'id'])->on('gastos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE autorizaciones_gasto ADD CONSTRAINT autorizaciones_gasto_chk CHECK (decision IN ('aprobado','rechazado') AND monto > 0)");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION autorizaciones_gasto_segregacion() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM gastos g WHERE g.id = NEW.gasto_id AND (g.solicitado_por = NEW.usuario_id OR g.empresa_id <> NEW.empresa_id)) THEN
                    RAISE EXCEPTION 'autorizaciones_gasto: segregación de funciones (nadie autoriza su propio gasto)';
                END IF;
                RETURN NEW;
            END $$;

            CREATE TRIGGER autorizaciones_gasto_segregacion BEFORE INSERT ON autorizaciones_gasto
                FOR EACH ROW EXECUTE FUNCTION autorizaciones_gasto_segregacion();
        SQL);

        Schema::create('historial_estados_gasto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('gasto_id');
            $table->string('estado_anterior', 15)->nullable();
            $table->string('estado_nuevo', 15);
            $table->foreignId('usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('motivo', 500)->nullable();
            $table->jsonb('datos')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['empresa_id', 'gasto_id']);
            $table->foreign(['empresa_id', 'gasto_id'])->references(['empresa_id', 'id'])->on('gastos')->restrictOnDelete();
        });

        Schema::create('comprobantes_gasto', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('gasto_id');
            $table->string('tipo', 15)->comment('cfdi_xml | cfdi_pdf | ticket | foto | otro');
            $table->string('disco', 40);
            $table->string('ruta', 500);
            $table->string('nombre_original', 255)->nullable();
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('tamano_bytes');
            $table->char('hash_sha256', 64);
            $table->uuid('uuid_fiscal')->nullable()->comment('Folio fiscal (TimbreFiscalDigital) del CFDI');
            $table->string('version_cfdi', 5)->nullable();
            $table->text('rfc_emisor_cifrado')->nullable();
            $table->string('rfc_emisor_mascara', 20)->nullable();
            $table->char('rfc_emisor_hash', 64)->nullable();
            $table->string('nombre_emisor', 300)->nullable();
            $table->decimal('subtotal_cfdi', 24, 2)->nullable();
            $table->decimal('iva_cfdi', 24, 2)->nullable();
            $table->decimal('total_cfdi', 24, 2)->nullable();
            $table->char('moneda_cfdi', 3)->nullable();
            $table->timestampTz('fecha_emision')->nullable();
            $table->foreignId('subido_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['gasto_id', 'hash_sha256']);
            $table->index(['empresa_id', 'gasto_id']);
            $table->index(['empresa_id', 'rfc_emisor_hash']);
            $table->foreign(['empresa_id', 'gasto_id'])->references(['empresa_id', 'id'])->on('gastos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE comprobantes_gasto ADD CONSTRAINT comprobantes_gasto_tipo_chk CHECK (tipo IN ('cfdi_xml','cfdi_pdf','ticket','foto','otro'))");
        DB::statement("ALTER TABLE comprobantes_gasto ADD CONSTRAINT comprobantes_gasto_cfdi_chk CHECK (tipo <> 'cfdi_xml' OR (uuid_fiscal IS NOT NULL AND total_cfdi IS NOT NULL))");
        DB::statement('CREATE UNIQUE INDEX comprobantes_gasto_uuid_fiscal_unico ON comprobantes_gasto (empresa_id, uuid_fiscal) WHERE uuid_fiscal IS NOT NULL');

        Schema::create('prorrateos_gasto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('gasto_id');
            $table->string('destino_tipo', 10)->comment('usuario | ruta | sucursal');
            $table->foreignId('usuario_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('ruta_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->decimal('porcentaje', 9, 6)->comment('0 < p <= 100; Σ por gasto = 100');
            $table->decimal('monto', 24, 2)->comment('Parte de monto_empresa; Σ por gasto = monto_empresa');
            $table->timestampsTz();

            $table->index(['empresa_id', 'gasto_id']);
            $table->index(['empresa_id', 'usuario_id']);
            $table->index(['empresa_id', 'ruta_id']);
            $table->index(['empresa_id', 'sucursal_id']);
            $table->foreign(['empresa_id', 'gasto_id'])->references(['empresa_id', 'id'])->on('gastos')->cascadeOnDelete();
            $table->foreign(['empresa_id', 'ruta_id'])->references(['empresa_id', 'id'])->on('rutas')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE prorrateos_gasto ADD CONSTRAINT prorrateos_gasto_destino_chk CHECK (
            (destino_tipo = 'usuario'  AND usuario_id IS NOT NULL AND ruta_id IS NULL AND sucursal_id IS NULL) OR
            (destino_tipo = 'ruta'     AND ruta_id IS NOT NULL AND usuario_id IS NULL AND sucursal_id IS NULL) OR
            (destino_tipo = 'sucursal' AND sucursal_id IS NOT NULL AND usuario_id IS NULL AND ruta_id IS NULL))");
        DB::statement('ALTER TABLE prorrateos_gasto ADD CONSTRAINT prorrateos_gasto_montos_chk CHECK (porcentaje > 0 AND porcentaje <= 100 AND monto >= 0)');
        DB::statement('CREATE UNIQUE INDEX prorrateos_gasto_destino_unico ON prorrateos_gasto (gasto_id, destino_tipo, coalesce(usuario_id, ruta_id, sucursal_id))');

        DB::unprepared(<<<'SQL'
            -- El prorrateo solo se modifica mientras el gasto está en borrador.
            CREATE OR REPLACE FUNCTION prorrateos_gasto_editable() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE v_estado text;
            BEGIN
                SELECT estado INTO v_estado FROM gastos WHERE id = COALESCE(NEW.gasto_id, OLD.gasto_id);
                IF v_estado IS NOT NULL AND v_estado <> 'borrador' THEN
                    RAISE EXCEPTION 'prorrateos_gasto: el prorrateo solo cambia con el gasto en borrador (estado %)', v_estado;
                END IF;
                RETURN COALESCE(NEW, OLD);
            END $$;
            CREATE TRIGGER prorrateos_gasto_editable BEFORE INSERT OR UPDATE OR DELETE ON prorrateos_gasto
                FOR EACH ROW EXECUTE FUNCTION prorrateos_gasto_editable();

            -- Σ porcentaje = 100 y Σ monto = monto_empresa; prorrateado ⇔ existen renglones.
            CREATE OR REPLACE FUNCTION gastos_verificar_prorrateo() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                v_id bigint; v_prorrateado boolean; v_empresa numeric; v_n integer; v_pct numeric; v_monto numeric;
            BEGIN
                IF TG_TABLE_NAME = 'gastos' THEN
                    v_id := NEW.id;
                ELSIF TG_OP = 'DELETE' THEN
                    v_id := OLD.gasto_id;
                ELSE
                    v_id := NEW.gasto_id;
                END IF;
                SELECT prorrateado, monto_empresa INTO v_prorrateado, v_empresa FROM gastos WHERE id = v_id;
                IF NOT FOUND THEN RETURN NULL; END IF;
                SELECT count(*), coalesce(sum(porcentaje), 0), coalesce(sum(monto), 0) INTO v_n, v_pct, v_monto
                  FROM prorrateos_gasto WHERE gasto_id = v_id;
                IF v_prorrateado AND (v_n = 0 OR v_pct <> 100 OR v_monto <> v_empresa) THEN
                    RAISE EXCEPTION 'prorrateos_gasto: el prorrateo del gasto % no suma 100%% / monto_empresa (%: %, monto % de %)', v_id, v_n, v_pct, v_monto, v_empresa;
                END IF;
                IF NOT v_prorrateado AND v_n > 0 THEN
                    RAISE EXCEPTION 'prorrateos_gasto: el gasto % tiene prorrateo pero no está marcado como prorrateado', v_id;
                END IF;
                RETURN NULL;
            END $$;
            CREATE CONSTRAINT TRIGGER prorrateos_gasto_suma AFTER INSERT OR UPDATE OR DELETE ON prorrateos_gasto
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION gastos_verificar_prorrateo();
            CREATE CONSTRAINT TRIGGER gastos_prorrateo_suma AFTER INSERT OR UPDATE OF monto_empresa, prorrateado ON gastos
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION gastos_verificar_prorrateo();
        SQL);

        foreach (self::INMUTABLES as $tabla) {
            DB::statement("CREATE TRIGGER {$tabla}_inmutable BEFORE UPDATE OR DELETE ON {$tabla} FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('prorrateos_gasto');
        DB::unprepared('DROP FUNCTION IF EXISTS gastos_verificar_prorrateo() CASCADE; DROP FUNCTION IF EXISTS prorrateos_gasto_editable() CASCADE;');
        Schema::dropIfExists('comprobantes_gasto');
        Schema::dropIfExists('historial_estados_gasto');
        Schema::dropIfExists('autorizaciones_gasto');
        Schema::dropIfExists('gastos');
        DB::unprepared('DROP FUNCTION IF EXISTS gastos_validar_cambio() CASCADE; DROP FUNCTION IF EXISTS autorizaciones_gasto_segregacion() CASCADE;');
        Schema::dropIfExists('plantillas_gasto_recurrente');
        Schema::dropIfExists('proveedores_gasto');
        Schema::dropIfExists('categorias_gasto');
        Schema::dropIfExists('clasificaciones_gasto');
    }
};
