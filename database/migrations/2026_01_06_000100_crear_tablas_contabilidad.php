<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Contabilidad: libro mayor de partida doble.
 *
 * Invariantes reforzados en PostgreSQL (ver docs/reglas-contables.md):
 *  1. Póliza contabilizada cuadrada (Σcargo = Σabono por moneda y en moneda base):
 *     CONSTRAINT TRIGGER DEFERRABLE INITIALLY DEFERRED -> falla al COMMIT.
 *  2. Póliza contabilizada y sus partidas inmutables (sin UPDATE/DELETE/INSERT posterior).
 *  3. Sin pólizas en periodos cerrados (y en periodo "en_cierre" solo ajuste/cierre).
 *  4. Solo cuentas de detalle (acepta_movimientos), activas y de la misma empresa reciben partidas.
 *
 * Dimensiones sucursal_id / nodo_id / producto_id / version_producto_id: se guardan como bigint
 * indexado SIN FK porque sus tablas pertenecen a Organización (sucursales, nodos_operativos)
 * y Productos (productos_crediticios, versiones_producto). La FK se agregará cuando esas
 * migraciones sean estables (ver docs/reglas-contables.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogos_contables', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('nombre', 150);
            $table->unsignedInteger('version');
            $table->boolean('vigente')->default(false);
            $table->boolean('es_plantilla')->default(false)->comment('true = catálogo base instalado de plantilla, requiere validación de contador');
            $table->text('descripcion')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'version']);
        });
        DB::statement('CREATE UNIQUE INDEX catalogos_contables_un_vigente ON catalogos_contables (empresa_id) WHERE vigente');

        Schema::create('cuentas_contables', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('catalogo_id')->constrained('catalogos_contables')->restrictOnDelete();
            $table->string('codigo', 40)->comment('Código jerárquico por segmentos separados por punto, p. ej. 1.2.01');
            $table->string('nombre', 200);
            $table->unsignedSmallInteger('nivel')->comment('Calculado por trigger: nivel del padre + 1');
            $table->foreignId('padre_id')->nullable()->constrained('cuentas_contables')->restrictOnDelete();
            $table->string('naturaleza', 10);
            $table->string('tipo', 10);
            $table->boolean('acepta_movimientos')->default(false)->comment('Solo cuentas de detalle (hojas) reciben partidas');
            $table->boolean('requiere_auxiliar')->default(false)->comment('Exige tercero (crédito, cliente, caja, cuenta bancaria...) en cada partida');
            $table->char('moneda', 3)->nullable()->comment('NULL = acepta cualquier moneda');
            $table->string('codigo_agrupador', 20)->nullable()->comment('Código agrupador SAT / regulatorio (a validar por contador)');
            $table->boolean('activa')->default(true);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'catalogo_id', 'codigo']);
            $table->index(['empresa_id', 'padre_id']);
            $table->index(['empresa_id', 'tipo']);
        });
        DB::statement("ALTER TABLE cuentas_contables ADD CONSTRAINT cuentas_contables_naturaleza_chk CHECK (naturaleza IN ('deudora','acreedora'))");
        DB::statement("ALTER TABLE cuentas_contables ADD CONSTRAINT cuentas_contables_tipo_chk CHECK (tipo IN ('activo','pasivo','capital','ingreso','gasto','orden'))");
        DB::statement("ALTER TABLE cuentas_contables ADD CONSTRAINT cuentas_contables_codigo_chk CHECK (codigo ~ '^[0-9A-Za-z]+(\\.[0-9A-Za-z]+)*$')");

        Schema::create('centros_costos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40);
            $table->string('nombre', 150);
            $table->boolean('activo')->default(true);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
        });

        Schema::create('periodos_contables', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedSmallInteger('anio');
            $table->unsignedSmallInteger('mes');
            $table->date('fecha_inicio');
            $table->date('fecha_fin');
            $table->string('estado', 12)->default('abierto');
            $table->timestampTz('bloqueado_en')->nullable()->comment('Momento del cierre definitivo; NULL si está abierto');
            $table->foreignId('cerrado_por')->nullable()->constrained('users');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'anio', 'mes']);
            $table->index(['empresa_id', 'fecha_inicio']);
        });
        DB::statement("ALTER TABLE periodos_contables ADD CONSTRAINT periodos_contables_estado_chk CHECK (estado IN ('abierto','en_cierre','cerrado'))");
        DB::statement('ALTER TABLE periodos_contables ADD CONSTRAINT periodos_contables_mes_chk CHECK (mes BETWEEN 1 AND 12)');
        DB::statement("ALTER TABLE periodos_contables ADD CONSTRAINT periodos_contables_fechas_chk CHECK (fecha_inicio = make_date(anio, mes, 1) AND fecha_fin = (make_date(anio, mes, 1) + interval '1 month' - interval '1 day')::date)");
        DB::statement("ALTER TABLE periodos_contables ADD CONSTRAINT periodos_contables_bloqueo_chk CHECK ((estado = 'cerrado') = (bloqueado_en IS NOT NULL))");

        Schema::create('cierres_contables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('periodo_id')->constrained('periodos_contables')->restrictOnDelete();
            $table->string('accion', 20);
            $table->string('estado_anterior', 12)->nullable();
            $table->string('estado_nuevo', 12);
            $table->foreignId('usuario_id')->nullable()->constrained('users');
            $table->foreignId('autorizado_por')->nullable()->constrained('users');
            $table->text('motivo')->nullable();
            $table->jsonb('totales')->nullable()->comment('Totales de balanza al momento de la acción (montos como cadena)');
            $table->timestampTz('creado_en')->useCurrent();

            $table->index(['empresa_id', 'periodo_id']);
        });
        DB::statement("ALTER TABLE cierres_contables ADD CONSTRAINT cierres_contables_accion_chk CHECK (accion IN ('apertura','inicio_cierre','cancelacion_cierre','cierre','reapertura'))");

        Schema::create('polizas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 40)->nullable()->comment('Asignado al contabilizar (serie poliza, ámbito tipo-año)');
            $table->string('tipo', 10);
            $table->date('fecha_contable');
            $table->foreignId('periodo_id')->constrained('periodos_contables')->restrictOnDelete();
            $table->string('estado', 15)->default('borrador');
            $table->char('moneda', 3);
            $table->decimal('tipo_cambio', 20, 10)->default(1);
            $table->text('concepto');
            $table->string('evento_tipo', 100)->nullable()->comment('Origen: tipo del evento financiero (p. ej. pago.aplicado) o contabilidad.reverso');
            $table->uuid('evento_uuid')->nullable()->comment('Origen: uuid del evento/registro que generó la póliza');
            $table->char('hash_evento', 64)->nullable()->comment('SHA-256 del contenido del evento para detectar reutilización indebida del uuid');
            $table->foreignId('regla_id')->nullable()->comment('Regla de contabilización aplicada');
            $table->foreignId('poliza_reversada_id')->nullable()->unique()->constrained('polizas')->restrictOnDelete();
            $table->text('motivo_reverso')->nullable();
            $table->foreignId('autorizado_por')->nullable()->constrained('users');
            $table->foreignId('creada_por')->nullable()->constrained('users');
            $table->foreignId('contabilizada_por')->nullable()->constrained('users');
            $table->timestampTz('contabilizada_en')->nullable();
            $table->timestampsTz();

            $table->index(['empresa_id', 'fecha_contable']);
            $table->index(['empresa_id', 'periodo_id', 'estado']);
        });
        DB::statement("ALTER TABLE polizas ADD CONSTRAINT polizas_tipo_chk CHECK (tipo IN ('diario','ingreso','egreso','ajuste','cierre','reverso'))");
        DB::statement("ALTER TABLE polizas ADD CONSTRAINT polizas_estado_chk CHECK (estado IN ('borrador','contabilizada'))");
        DB::statement("ALTER TABLE polizas ADD CONSTRAINT polizas_contabilizada_chk CHECK (estado <> 'contabilizada' OR (folio IS NOT NULL AND contabilizada_en IS NOT NULL))");
        DB::statement('ALTER TABLE polizas ADD CONSTRAINT polizas_tipo_cambio_chk CHECK (tipo_cambio > 0)');
        DB::statement("ALTER TABLE polizas ADD CONSTRAINT polizas_reverso_chk CHECK ((tipo = 'reverso') = (poliza_reversada_id IS NOT NULL))");
        DB::statement('ALTER TABLE polizas ADD CONSTRAINT polizas_origen_chk CHECK ((evento_tipo IS NULL) = (evento_uuid IS NULL))');
        DB::statement('CREATE UNIQUE INDEX polizas_origen_unico ON polizas (empresa_id, evento_tipo, evento_uuid) WHERE evento_uuid IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX polizas_folio_unico ON polizas (empresa_id, folio) WHERE folio IS NOT NULL');

        Schema::create('partidas_contables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('poliza_id')->constrained('polizas')->cascadeOnDelete()->comment('CASCADE solo opera en borradores: el trigger impide borrar pólizas contabilizadas');
            $table->unsignedSmallInteger('numero_linea');
            $table->foreignId('cuenta_id')->constrained('cuentas_contables')->restrictOnDelete();
            $table->date('fecha_contable')->comment('Copiada de la póliza por trigger (para índices de mayor/balanza)');
            $table->decimal('cargo', 24, 2)->default(0);
            $table->decimal('abono', 24, 2)->default(0);
            $table->char('moneda', 3);
            $table->decimal('tipo_cambio', 20, 10)->default(1);
            $table->decimal('importe_moneda_base', 24, 2)->comment('(cargo + abono) convertido a moneda base; el lado lo da cargo/abono');
            $table->string('tercero_tipo', 40)->nullable()->comment('Auxiliar: credito, cliente, caja, cuenta_bancaria, colaborador, aseguradora...');
            $table->unsignedBigInteger('tercero_id')->nullable();
            $table->uuid('tercero_uuid')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable()->comment('FK lógica a sucursales (Organización)');
            $table->unsignedBigInteger('nodo_id')->nullable()->comment('FK lógica a nodos_operativos (Organización)');
            $table->unsignedBigInteger('producto_id')->nullable()->comment('FK lógica a productos_crediticios (Productos)');
            $table->foreignId('centro_costo_id')->nullable()->constrained('centros_costos')->restrictOnDelete();
            $table->string('descripcion', 300)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['poliza_id', 'numero_linea']);
            $table->index(['empresa_id', 'cuenta_id', 'fecha_contable']);
            $table->index(['empresa_id', 'sucursal_id', 'fecha_contable']);
            $table->index(['empresa_id', 'producto_id']);
            $table->index(['empresa_id', 'nodo_id']);
            $table->index(['empresa_id', 'centro_costo_id']);
        });
        DB::statement('ALTER TABLE partidas_contables ADD CONSTRAINT partidas_contables_importes_chk CHECK (cargo >= 0 AND abono >= 0 AND ((cargo > 0) <> (abono > 0)))');
        DB::statement('ALTER TABLE partidas_contables ADD CONSTRAINT partidas_contables_base_chk CHECK (importe_moneda_base > 0 AND tipo_cambio > 0)');
        DB::statement('ALTER TABLE partidas_contables ADD CONSTRAINT partidas_contables_tercero_chk CHECK (tercero_tipo IS NOT NULL OR (tercero_id IS NULL AND tercero_uuid IS NULL))');
        DB::statement('ALTER TABLE partidas_contables ADD CONSTRAINT partidas_contables_tercero_ident_chk CHECK (tercero_tipo IS NULL OR tercero_id IS NOT NULL OR tercero_uuid IS NOT NULL)');
        DB::statement('CREATE INDEX partidas_contables_auxiliar ON partidas_contables (empresa_id, tercero_tipo, tercero_id, cuenta_id) WHERE tercero_tipo IS NOT NULL');
        DB::statement('CREATE INDEX partidas_contables_auxiliar_uuid ON partidas_contables (empresa_id, tercero_tipo, tercero_uuid) WHERE tercero_uuid IS NOT NULL');
        DB::statement('CREATE INDEX partidas_contables_fecha_brin ON partidas_contables USING brin (fecha_contable)');

        Schema::create('reglas_contabilizacion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('evento', 100)->comment('p. ej. pago.aplicado, interes.devengado');
            $table->unsignedBigInteger('producto_id')->nullable()->comment('FK lógica a productos_crediticios; NULL = genérica');
            $table->unsignedBigInteger('version_producto_id')->nullable()->comment('FK lógica a versiones_producto');
            $table->string('tipo_poliza', 10)->default('diario');
            $table->string('descripcion', 300);
            $table->date('vigente_desde');
            $table->date('vigente_hasta')->nullable();
            $table->boolean('activa')->default(true);
            $table->boolean('es_plantilla')->default(false);
            $table->timestampsTz();

            $table->index(['empresa_id', 'evento', 'activa']);
        });
        DB::statement("ALTER TABLE reglas_contabilizacion ADD CONSTRAINT reglas_contabilizacion_tipo_chk CHECK (tipo_poliza IN ('diario','ingreso','egreso','ajuste'))");
        DB::statement('ALTER TABLE reglas_contabilizacion ADD CONSTRAINT reglas_contabilizacion_vigencia_chk CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)');
        DB::statement('ALTER TABLE reglas_contabilizacion ADD CONSTRAINT reglas_contabilizacion_version_chk CHECK (version_producto_id IS NULL OR producto_id IS NOT NULL)');
        DB::statement('ALTER TABLE polizas ADD CONSTRAINT polizas_regla_fk FOREIGN KEY (regla_id) REFERENCES reglas_contabilizacion (id) ON DELETE RESTRICT');

        Schema::create('lineas_reglas_contabilizacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('regla_id')->constrained('reglas_contabilizacion')->cascadeOnDelete();
            $table->string('concepto', 60)->comment('Concepto del evento: capital, interes, iva_interes, comision, seguro, moratorio...');
            $table->foreignId('cuenta_cargo_id')->nullable()->constrained('cuentas_contables')->restrictOnDelete();
            $table->string('variable_cargo', 40)->nullable()->comment('Si se indica, la cuenta de cargo la aporta el evento (p. ej. medio_pago)');
            $table->string('tercero_cargo', 40)->nullable()->comment('Rol del tercero para el cargo (NULL = principal)');
            $table->foreignId('cuenta_abono_id')->nullable()->constrained('cuentas_contables')->restrictOnDelete();
            $table->string('variable_abono', 40)->nullable();
            $table->string('tercero_abono', 40)->nullable();
            $table->string('descripcion', 200)->nullable();
            $table->unsignedSmallInteger('orden')->default(0);

            $table->unique(['regla_id', 'concepto']);
        });
        DB::statement('ALTER TABLE lineas_reglas_contabilizacion ADD CONSTRAINT lineas_reglas_cargo_chk CHECK (cuenta_cargo_id IS NOT NULL OR variable_cargo IS NOT NULL)');
        DB::statement('ALTER TABLE lineas_reglas_contabilizacion ADD CONSTRAINT lineas_reglas_abono_chk CHECK (cuenta_abono_id IS NOT NULL OR variable_abono IS NOT NULL)');

        $this->crearTriggers();
    }

    private function crearTriggers(): void
    {
        DB::unprepared(<<<'SQL'
            -- ---------------------------------------------------------------- cuentas
            CREATE OR REPLACE FUNCTION contabilidad_validar_cuenta() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_padre record;
            BEGIN
                IF NEW.padre_id IS NOT NULL THEN
                    SELECT empresa_id, catalogo_id, nivel, acepta_movimientos, naturaleza, tipo
                      INTO v_padre FROM cuentas_contables WHERE id = NEW.padre_id;
                    IF v_padre.empresa_id <> NEW.empresa_id OR v_padre.catalogo_id <> NEW.catalogo_id THEN
                        RAISE EXCEPTION 'La cuenta padre pertenece a otra empresa o catálogo' USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    IF v_padre.acepta_movimientos THEN
                        RAISE EXCEPTION 'La cuenta padre es de detalle (acepta movimientos) y no puede tener subcuentas' USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    IF v_padre.tipo <> NEW.tipo THEN
                        RAISE EXCEPTION 'La subcuenta debe ser del mismo tipo que su padre (%)', v_padre.tipo USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    NEW.nivel := v_padre.nivel + 1;
                ELSE
                    NEW.nivel := 1;
                END IF;

                IF TG_OP = 'UPDATE' THEN
                    IF NEW.empresa_id <> OLD.empresa_id OR NEW.catalogo_id <> OLD.catalogo_id THEN
                        RAISE EXCEPTION 'No se puede mover una cuenta de empresa o catálogo' USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    IF (NEW.codigo, NEW.naturaleza, NEW.tipo, NEW.acepta_movimientos, NEW.padre_id, NEW.moneda)
                       IS DISTINCT FROM (OLD.codigo, OLD.naturaleza, OLD.tipo, OLD.acepta_movimientos, OLD.padre_id, OLD.moneda)
                       AND EXISTS (SELECT 1 FROM partidas_contables WHERE cuenta_id = OLD.id) THEN
                        RAISE EXCEPTION 'La cuenta % ya tiene movimientos: no se puede cambiar su estructura', OLD.codigo USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    IF NEW.acepta_movimientos AND EXISTS (SELECT 1 FROM cuentas_contables WHERE padre_id = OLD.id) THEN
                        RAISE EXCEPTION 'Una cuenta con subcuentas no puede aceptar movimientos' USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER cuentas_contables_validar
                BEFORE INSERT OR UPDATE ON cuentas_contables
                FOR EACH ROW EXECUTE FUNCTION contabilidad_validar_cuenta();

            -- ---------------------------------------------------------------- periodos
            CREATE OR REPLACE FUNCTION contabilidad_validar_periodo() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Los periodos contables no se eliminan' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF (NEW.empresa_id, NEW.anio, NEW.mes) IS DISTINCT FROM (OLD.empresa_id, OLD.anio, OLD.mes) THEN
                    RAISE EXCEPTION 'No se puede cambiar la identidad de un periodo contable' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.estado <> OLD.estado AND NOT (
                       (OLD.estado = 'abierto'   AND NEW.estado = 'en_cierre')
                    OR (OLD.estado = 'en_cierre' AND NEW.estado IN ('abierto', 'cerrado'))
                    OR (OLD.estado = 'cerrado'   AND NEW.estado = 'abierto')
                ) THEN
                    RAISE EXCEPTION 'Transición de periodo no permitida: % -> %', OLD.estado, NEW.estado USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.estado = 'cerrado' AND OLD.estado = 'en_cierre' AND EXISTS (
                    SELECT 1 FROM polizas WHERE periodo_id = NEW.id AND estado <> 'contabilizada'
                ) THEN
                    RAISE EXCEPTION 'El periodo %-% tiene pólizas en borrador', NEW.anio, NEW.mes USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER periodos_contables_validar
                BEFORE UPDATE OR DELETE ON periodos_contables
                FOR EACH ROW EXECUTE FUNCTION contabilidad_validar_periodo();

            CREATE TRIGGER cierres_contables_inmutable
                BEFORE UPDATE OR DELETE ON cierres_contables
                FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();

            -- ---------------------------------------------------------------- pólizas
            CREATE OR REPLACE FUNCTION contabilidad_proteger_poliza() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_periodo record;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.estado = 'contabilizada' THEN
                        RAISE EXCEPTION 'Póliza % contabilizada: es inmutable, corrija con un reverso', OLD.folio USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF TG_OP = 'UPDATE' THEN
                    IF OLD.estado = 'contabilizada' THEN
                        RAISE EXCEPTION 'Póliza % contabilizada: es inmutable, corrija con un reverso', OLD.folio USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    IF (NEW.empresa_id, NEW.fecha_contable, NEW.periodo_id, NEW.moneda, NEW.tipo_cambio, NEW.tipo)
                       IS DISTINCT FROM (OLD.empresa_id, OLD.fecha_contable, OLD.periodo_id, OLD.moneda, OLD.tipo_cambio, OLD.tipo) THEN
                        RAISE EXCEPTION 'No se puede cambiar empresa, fecha, periodo, moneda o tipo de una póliza; elimine el borrador y cree otro' USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                END IF;

                SELECT empresa_id, anio, mes, fecha_inicio, fecha_fin, estado
                  INTO v_periodo FROM periodos_contables WHERE id = NEW.periodo_id;

                IF v_periodo.empresa_id <> NEW.empresa_id THEN
                    RAISE EXCEPTION 'El periodo contable pertenece a otra empresa' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NEW.fecha_contable NOT BETWEEN v_periodo.fecha_inicio AND v_periodo.fecha_fin THEN
                    RAISE EXCEPTION 'La fecha contable % no corresponde al periodo %-%', NEW.fecha_contable, v_periodo.anio, v_periodo.mes USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF v_periodo.estado = 'cerrado' THEN
                    RAISE EXCEPTION 'El periodo %-% está cerrado: no admite pólizas', v_periodo.anio, v_periodo.mes USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF v_periodo.estado = 'en_cierre' AND NEW.estado = 'contabilizada' AND NEW.tipo NOT IN ('ajuste', 'cierre') THEN
                    RAISE EXCEPTION 'El periodo %-% está en cierre: solo admite pólizas de ajuste o cierre', v_periodo.anio, v_periodo.mes USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER polizas_proteger
                BEFORE INSERT OR UPDATE OR DELETE ON polizas
                FOR EACH ROW EXECUTE FUNCTION contabilidad_proteger_poliza();

            -- Partida doble: se verifica al COMMIT (diferido) para permitir insertar
            -- póliza y partidas en cualquier orden dentro de la transacción.
            CREATE OR REPLACE FUNCTION contabilidad_verificar_cuadre_poliza() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_estado text;
                v_folio text;
                v_partidas integer;
                v_cargos_base numeric;
                v_abonos_base numeric;
                r record;
            BEGIN
                SELECT estado, folio INTO v_estado, v_folio FROM polizas WHERE id = NEW.id;
                IF v_estado IS DISTINCT FROM 'contabilizada' THEN
                    RETURN NULL;
                END IF;

                SELECT count(*),
                       coalesce(sum(CASE WHEN cargo > 0 THEN importe_moneda_base ELSE 0 END), 0),
                       coalesce(sum(CASE WHEN abono > 0 THEN importe_moneda_base ELSE 0 END), 0)
                  INTO v_partidas, v_cargos_base, v_abonos_base
                  FROM partidas_contables WHERE poliza_id = NEW.id;

                IF v_partidas < 2 THEN
                    RAISE EXCEPTION 'Póliza % contabilizada con menos de dos partidas', v_folio USING ERRCODE = 'check_violation';
                END IF;

                FOR r IN
                    SELECT moneda, sum(cargo) AS cargos, sum(abono) AS abonos
                      FROM partidas_contables WHERE poliza_id = NEW.id GROUP BY moneda
                LOOP
                    IF r.cargos <> r.abonos THEN
                        RAISE EXCEPTION 'Póliza % descuadrada en %: cargos % <> abonos %', v_folio, r.moneda, r.cargos, r.abonos USING ERRCODE = 'check_violation';
                    END IF;
                END LOOP;

                IF v_cargos_base <> v_abonos_base THEN
                    RAISE EXCEPTION 'Póliza % descuadrada en moneda base: cargos % <> abonos %', v_folio, v_cargos_base, v_abonos_base USING ERRCODE = 'check_violation';
                END IF;

                RETURN NULL;
            END;
            $$;

            CREATE CONSTRAINT TRIGGER polizas_cuadre
                AFTER INSERT OR UPDATE ON polizas
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW WHEN (NEW.estado = 'contabilizada')
                EXECUTE FUNCTION contabilidad_verificar_cuadre_poliza();

            -- ---------------------------------------------------------------- partidas
            CREATE OR REPLACE FUNCTION contabilidad_proteger_partida() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_poliza record;
                v_cuenta record;
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    SELECT estado, folio INTO v_poliza FROM polizas WHERE id = OLD.poliza_id;
                    IF v_poliza.estado = 'contabilizada' THEN
                        RAISE EXCEPTION 'Partida de la póliza contabilizada %: es inmutable', v_poliza.folio USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    IF TG_OP = 'DELETE' THEN
                        RETURN OLD;
                    END IF;
                END IF;

                SELECT empresa_id, estado, folio, fecha_contable INTO v_poliza FROM polizas WHERE id = NEW.poliza_id;
                IF v_poliza.estado = 'contabilizada' THEN
                    RAISE EXCEPTION 'La póliza % ya está contabilizada: no admite partidas', v_poliza.folio USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF v_poliza.empresa_id <> NEW.empresa_id THEN
                    RAISE EXCEPTION 'La partida y la póliza pertenecen a empresas distintas' USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                SELECT empresa_id, codigo, acepta_movimientos, activa, requiere_auxiliar, moneda
                  INTO v_cuenta FROM cuentas_contables WHERE id = NEW.cuenta_id;
                IF v_cuenta.empresa_id <> NEW.empresa_id THEN
                    RAISE EXCEPTION 'La cuenta contable pertenece a otra empresa' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NOT v_cuenta.acepta_movimientos THEN
                    RAISE EXCEPTION 'La cuenta % es acumulativa: solo las cuentas de detalle aceptan movimientos', v_cuenta.codigo USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF NOT v_cuenta.activa THEN
                    RAISE EXCEPTION 'La cuenta % está inactiva', v_cuenta.codigo USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF v_cuenta.requiere_auxiliar AND NEW.tercero_tipo IS NULL THEN
                    RAISE EXCEPTION 'La cuenta % requiere auxiliar (tercero)', v_cuenta.codigo USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF v_cuenta.moneda IS NOT NULL AND v_cuenta.moneda <> NEW.moneda THEN
                    RAISE EXCEPTION 'La cuenta % solo acepta moneda %', v_cuenta.codigo, v_cuenta.moneda USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                NEW.fecha_contable := v_poliza.fecha_contable;
                IF NEW.importe_moneda_base IS NULL THEN
                    NEW.importe_moneda_base := round((NEW.cargo + NEW.abono) * NEW.tipo_cambio, 2);
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER partidas_contables_proteger
                BEFORE INSERT OR UPDATE OR DELETE ON partidas_contables
                FOR EACH ROW EXECUTE FUNCTION contabilidad_proteger_partida();
        SQL);
        // Solo inserción (docs/rendimiento.md): vacuum por inserción temprano mantiene el visibility map
        // (index-only scans en balanzas y auxiliares).
        DB::statement('ALTER TABLE partidas_contables SET (autovacuum_vacuum_insert_scale_factor = 0.05)');
    }

    public function down(): void
    {
        Schema::dropIfExists('lineas_reglas_contabilizacion');
        DB::statement('ALTER TABLE IF EXISTS polizas DROP CONSTRAINT IF EXISTS polizas_regla_fk');
        Schema::dropIfExists('reglas_contabilizacion');
        Schema::dropIfExists('partidas_contables');
        Schema::dropIfExists('polizas');
        Schema::dropIfExists('cierres_contables');
        Schema::dropIfExists('periodos_contables');
        Schema::dropIfExists('centros_costos');
        Schema::dropIfExists('cuentas_contables');
        Schema::dropIfExists('catalogos_contables');
        DB::statement('DROP FUNCTION IF EXISTS contabilidad_proteger_partida()');
        DB::statement('DROP FUNCTION IF EXISTS contabilidad_verificar_cuadre_poliza()');
        DB::statement('DROP FUNCTION IF EXISTS contabilidad_proteger_poliza()');
        DB::statement('DROP FUNCTION IF EXISTS contabilidad_validar_periodo()');
        DB::statement('DROP FUNCTION IF EXISTS contabilidad_validar_cuenta()');
    }
};
