<?php

use App\Dominios\Reportes\Enums\TipoColumna;
use App\Dominios\Reportes\Lendus\LayoutsLendus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cortes y reportes (2/3): definiciones de KPI versionadas, cortes (ADR 0005) y snapshots por corte.
 *
 *  - definiciones_kpi: (clave, version) con fórmula documentada y parámetros JSON; publicada = inmutable
 *    (solo se retira); vigencias publicadas sin traslape por clave (EXCLUDE gist).
 *  - cortes: abierto → cerrando → cerrado; cerrado = inmutable (trigger) y nunca se reabre. Guarda el
 *    instante de cierre (cerrado_en) con el que se asignan los movimientos y la versión de KPI usada.
 *  - historial_estados_corte: bitácora inmutable de transiciones.
 *  - snapshots_corte: encabezado por corte × proveedor (filas y sumas de control).
 *  - snapshots_cartera: foto por corte × crédito con TODAS las columnas del Analítico de Saldos de
 *    Lendus (LayoutsLendus::saldos) + llaves de agrupación. PARTICIONADA POR MES de fecha_corte:
 *    con cortes semanales ≈ 4-5 cortes/mes × N créditos por partición (1 M de créditos ≈ 5 M filas por
 *    partición), poda de particiones en consultas por fecha de corte y archivo/retención por mes; anual
 *    produciría particiones de ~50 M+ filas difíciles de mantener (VACUUM, índices).
 *  - agregados_corte_cartera: corte × sucursal × gestor × producto × bucket (cuadre global = Σ partes).
 * Todo lo ligado a un corte cerrado es inmutable (reportes_proteger_corte_cerrado).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('definiciones_kpi', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 60)->comment('recuperacion, ingreso_base, colocacion, cartera, cartera_vencida, mora, buckets, efectividad…');
            $table->unsignedInteger('version');
            $table->string('nombre', 150);
            $table->text('descripcion')->nullable();
            $table->text('formula')->comment('Fórmula documentada en lenguaje de negocio');
            $table->jsonb('parametros')->default('{}');
            $table->string('estado', 12)->default('borrador');
            $table->date('vigente_desde');
            $table->date('vigente_hasta')->nullable();
            $table->foreignId('creada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('publicada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('publicada_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'clave', 'version']);
            $table->index(['empresa_id', 'clave', 'estado']);
        });
        DB::statement("ALTER TABLE definiciones_kpi ADD CONSTRAINT definiciones_kpi_chk CHECK (
            estado IN ('borrador','publicada','retirada') AND version >= 1
            AND (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)
            AND ((estado = 'borrador') = (publicada_en IS NULL)))");
        DB::statement("ALTER TABLE definiciones_kpi ADD CONSTRAINT definiciones_kpi_vigencia_excl EXCLUDE USING gist (
            empresa_id WITH =, clave WITH =, daterange(vigente_desde, vigente_hasta, '[]') WITH &&) WHERE (estado = 'publicada')");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reportes_definiciones_kpi_validar() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.estado <> 'borrador' THEN
                        RAISE EXCEPTION 'La definición KPI %/v% ya se publicó: no se elimina', OLD.clave, OLD.version USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                IF OLD.estado <> 'borrador' THEN
                    IF OLD.estado = 'retirada' AND NEW.estado <> 'retirada' THEN
                        RAISE EXCEPTION 'Una definición KPI retirada no vuelve a publicarse' USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.clave <> OLD.clave OR NEW.version <> OLD.version OR NEW.formula <> OLD.formula
                       OR NEW.parametros <> OLD.parametros OR NEW.vigente_desde <> OLD.vigente_desde OR NEW.nombre <> OLD.nombre
                       OR NEW.publicada_en IS DISTINCT FROM OLD.publicada_en OR NEW.empresa_id <> OLD.empresa_id THEN
                        RAISE EXCEPTION 'La definición KPI %/v% publicada es inmutable (cree una nueva versión)', OLD.clave, OLD.version USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER definiciones_kpi_validar BEFORE UPDATE OR DELETE ON definiciones_kpi
                FOR EACH ROW EXECUTE FUNCTION reportes_definiciones_kpi_validar();
        SQL);

        Schema::create('cortes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 12);
            $table->unsignedInteger('secuencia')->comment('Consecutivo por empresa y tipo');
            $table->date('fecha_corte')->comment('Fecha de negocio (zona de la empresa) del corte');
            $table->date('desde')->nullable()->comment('Inicio del rango de negocio que cubre (día siguiente al corte anterior)');
            $table->unsignedBigInteger('calendario_id')->nullable();
            $table->unsignedBigInteger('periodo_id')->nullable();
            $table->string('estado', 10)->default('abierto');
            $table->timestampTz('abierto_en')->useCurrent();
            $table->timestampTz('cerrado_en')->nullable()->comment('Instante de cierre: movimientos con registrado_en <= cerrado_en y sin corte se asignan aquí');
            $table->timestampTz('finalizado_en')->nullable()->comment('Cuándo terminó el cierre (asignación + snapshots)');
            $table->foreignId('cerrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('corte_corrige_id')->nullable()->comment('Corte correctivo: referencia al corte cerrado que corrige (nunca se reabre)');
            $table->jsonb('versiones_kpi')->nullable()->comment('{clave: version} de definiciones_kpi vigentes al cerrar');
            $table->jsonb('resumen')->nullable()->comment('Movimientos asignados por fuente, filas por proveedor de snapshot');
            $table->string('observaciones', 1000)->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'tipo', 'fecha_corte']);
            $table->unique(['empresa_id', 'tipo', 'secuencia']);
            $table->index(['empresa_id', 'tipo', 'estado']);
            $table->foreign(['empresa_id', 'calendario_id'])->references(['empresa_id', 'id'])->on('calendarios_reporte')->restrictOnDelete();
            $table->foreign(['empresa_id', 'periodo_id'])->references(['empresa_id', 'id'])->on('periodos_reporte')->restrictOnDelete();
            $table->foreign(['empresa_id', 'corte_corrige_id'])->references(['empresa_id', 'id'])->on('cortes')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE cortes ADD CONSTRAINT cortes_chk CHECK (
            tipo IN ('cartera','cobranza','caja','contable') AND estado IN ('abierto','cerrando','cerrado')
            AND (estado = 'abierto') = (cerrado_en IS NULL)
            AND (estado <> 'cerrado' OR finalizado_en IS NOT NULL)
            AND (desde IS NULL OR desde <= fecha_corte))");
        // Un solo corte en proceso (abierto o cerrando) por empresa y tipo.
        DB::statement("CREATE UNIQUE INDEX cortes_un_activo ON cortes (empresa_id, tipo) WHERE estado IN ('abierto','cerrando')");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reportes_cortes_validar() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.estado <> 'abierto' THEN
                        RAISE EXCEPTION 'El corte % (%) no se elimina en estado %', OLD.id, OLD.tipo, OLD.estado USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                IF OLD.estado = 'cerrado' THEN
                    RAISE EXCEPTION 'El corte % está cerrado: es inmutable y no se reabre (use un corte correctivo)', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.estado <> OLD.estado AND NOT (
                    (OLD.estado = 'abierto' AND NEW.estado = 'cerrando') OR (OLD.estado = 'cerrando' AND NEW.estado = 'cerrado')) THEN
                    RAISE EXCEPTION 'Transición de corte inválida: % → %', OLD.estado, NEW.estado USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.estado = 'cerrando' AND (NEW.cerrado_en <> OLD.cerrado_en OR NEW.fecha_corte <> OLD.fecha_corte OR NEW.tipo <> OLD.tipo) THEN
                    RAISE EXCEPTION 'El instante y la fecha de un corte en cierre no cambian' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER cortes_validar BEFORE UPDATE OR DELETE ON cortes
                FOR EACH ROW EXECUTE FUNCTION reportes_cortes_validar();

            -- Protección genérica: nada ligado a un corte cerrado se inserta, modifica ni elimina.
            CREATE OR REPLACE FUNCTION reportes_proteger_corte_cerrado() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                id_corte bigint;
            BEGIN
                id_corte := CASE WHEN TG_OP = 'DELETE' THEN OLD.corte_id ELSE NEW.corte_id END;
                IF EXISTS (SELECT 1 FROM cortes WHERE id = id_corte AND estado = 'cerrado') THEN
                    RAISE EXCEPTION 'El corte % está cerrado: % es inmutable', id_corte, TG_TABLE_NAME USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'UPDATE' AND OLD.corte_id IS DISTINCT FROM NEW.corte_id
                   AND EXISTS (SELECT 1 FROM cortes WHERE id = OLD.corte_id AND estado = 'cerrado') THEN
                    RAISE EXCEPTION 'No se mueven registros de un corte cerrado' USING ERRCODE = 'check_violation';
                END IF;
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$;

            -- Para tablas de movimientos inmutables de OTROS dominios que reciben corte_id: permite
            -- únicamente asignar corte_id (NULL → valor) y prohíbe cualquier otro cambio o borrado.
            -- Debe moverse a la migración del Núcleo para que Créditos/Caja/Pagos la usen (docs/cortes.md §3).
            CREATE OR REPLACE FUNCTION corelana_prohibir_modificacion_salvo_corte() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.corte_id IS NULL AND NEW.corte_id IS NOT NULL
                   AND (to_jsonb(NEW) - 'corte_id') = (to_jsonb(OLD) - 'corte_id') THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'Registro inmutable en %: solo se permite asignar corte_id una vez', TG_TABLE_NAME
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$;
        SQL);

        Schema::create('historial_estados_corte', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('corte_id');
            $table->string('estado_anterior', 10)->nullable();
            $table->string('estado_nuevo', 10);
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('datos')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['empresa_id', 'corte_id']);
            $table->foreign(['empresa_id', 'corte_id'])->references(['empresa_id', 'id'])->on('cortes')->restrictOnDelete();
        });
        DB::statement('CREATE TRIGGER historial_estados_corte_inmutable BEFORE UPDATE OR DELETE ON historial_estados_corte FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');

        Schema::create('snapshots_corte', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('corte_id');
            $table->string('proveedor', 80)->comment('Clave del ProveedorSnapshotCorte');
            $table->unsignedBigInteger('filas')->default(0);
            $table->jsonb('sumas_control')->nullable()->comment('Sumas de control (cadenas decimales) para verificar reproducibilidad');
            $table->timestampTz('generado_en')->useCurrent();

            $table->unique(['corte_id', 'proveedor']);
            $table->index(['empresa_id', 'corte_id']);
            $table->foreign(['empresa_id', 'corte_id'])->references(['empresa_id', 'id'])->on('cortes')->restrictOnDelete();
        });
        DB::statement('CREATE TRIGGER snapshots_corte_proteger BEFORE INSERT OR UPDATE OR DELETE ON snapshots_corte FOR EACH ROW EXECUTE FUNCTION reportes_proteger_corte_cerrado()');

        $this->crearSnapshotsCartera();

        Schema::create('agregados_corte_cartera', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('corte_id');
            $table->date('fecha_corte');
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('gestor_colaborador_id')->nullable();
            $table->unsignedBigInteger('producto_id')->nullable();
            $table->string('bucket', 12);
            $table->unsignedInteger('contratos');
            $table->decimal('saldo_capital', 24, 2);
            $table->decimal('saldo_actual', 24, 2);
            $table->decimal('cartera_vencida', 24, 2);
            $table->decimal('capital_atrasado', 24, 2);
            $table->decimal('total_atrasado', 24, 2);

            $table->index(['empresa_id', 'corte_id', 'sucursal_id']);
            $table->foreign(['empresa_id', 'corte_id'])->references(['empresa_id', 'id'])->on('cortes')->restrictOnDelete();
        });
        DB::statement('CREATE TRIGGER agregados_corte_cartera_proteger BEFORE INSERT OR UPDATE OR DELETE ON agregados_corte_cartera FOR EACH ROW EXECUTE FUNCTION reportes_proteger_corte_cerrado()');
    }

    private function crearSnapshotsCartera(): void
    {
        $columnas = [];
        foreach (LayoutsLendus::columnasSnapshotCartera() as $nombre => $tipo) {
            $columnas[] = $nombre.' '.match ($tipo) {
                TipoColumna::Monto => 'NUMERIC(24,2) NOT NULL DEFAULT 0',
                TipoColumna::Decimal, TipoColumna::Porcentaje => 'NUMERIC(20,12)',
                TipoColumna::Entero => 'INTEGER',
                TipoColumna::Fecha => 'DATE',
                TipoColumna::SiNo => 'BOOLEAN',
                default => 'TEXT',
            };
        }
        $lendus = implode(",\n                ", $columnas);

        // Varias sentencias con columnas generadas del layout Lendus (constantes del código): se ejecutan por PDO.
        DB::connection()->getPdo()->exec(<<<SQL
            CREATE TABLE snapshots_cartera (
                id BIGINT GENERATED ALWAYS AS IDENTITY,
                empresa_id BIGINT NOT NULL REFERENCES empresas (id) ON DELETE RESTRICT,
                corte_id BIGINT NOT NULL,
                fecha_corte DATE NOT NULL,
                credito_id BIGINT NOT NULL,
                credito_uuid UUID,
                cliente_id BIGINT,
                region_id BIGINT,
                zona_id BIGINT,
                sucursal_id BIGINT,
                nodo_id BIGINT,
                producto_id BIGINT,
                promotor_colaborador_id BIGINT,
                gestor_colaborador_id BIGINT,
                fuente_fondeo_id BIGINT,
                estado_credito VARCHAR(30),
                bucket VARCHAR(12) NOT NULL DEFAULT 'vigente',
                cartera_vencida NUMERIC(24,2) NOT NULL DEFAULT 0,
                interes_devengado_acumulado NUMERIC(30,12) NOT NULL DEFAULT 0,
                moratorio_devengado_acumulado NUMERIC(30,12) NOT NULL DEFAULT 0,
                incluir_en_mora BOOLEAN NOT NULL DEFAULT TRUE,
                datos_extra JSONB,
                {$lendus},
                creado_en TIMESTAMPTZ NOT NULL DEFAULT now(),
                PRIMARY KEY (fecha_corte, id),
                UNIQUE (empresa_id, corte_id, credito_id, fecha_corte),
                FOREIGN KEY (empresa_id, corte_id) REFERENCES cortes (empresa_id, id) ON DELETE RESTRICT
            ) PARTITION BY RANGE (fecha_corte);

            CREATE INDEX snapshots_cartera_sucursal_idx ON snapshots_cartera (empresa_id, corte_id, sucursal_id);
            CREATE INDEX snapshots_cartera_gestor_idx ON snapshots_cartera (empresa_id, corte_id, gestor_colaborador_id);
            CREATE INDEX snapshots_cartera_producto_idx ON snapshots_cartera (empresa_id, corte_id, producto_id);
            CREATE INDEX snapshots_cartera_credito_idx ON snapshots_cartera (empresa_id, credito_id, fecha_corte);
            CREATE INDEX snapshots_cartera_vencido_idx ON snapshots_cartera (empresa_id, corte_id, dias_vencido);

            -- Crea (si no existe) la partición mensual que contiene la fecha.
            CREATE OR REPLACE FUNCTION reportes_crear_particion_snapshots(fecha date) RETURNS text LANGUAGE plpgsql AS \$\$
            DECLARE
                inicio date := date_trunc('month', fecha)::date;
                nombre text := 'snapshots_cartera_' || to_char(inicio, 'YYYY_MM');
            BEGIN
                IF to_regclass(nombre) IS NULL THEN
                    EXECUTE format('CREATE TABLE %I PARTITION OF snapshots_cartera FOR VALUES FROM (%L) TO (%L)',
                        nombre, inicio, (inicio + interval '1 month')::date);
                END IF;
                RETURN nombre;
            END;
            \$\$;

            CREATE TABLE snapshots_cartera_default PARTITION OF snapshots_cartera DEFAULT;

            CREATE TRIGGER snapshots_cartera_proteger BEFORE INSERT OR UPDATE OR DELETE ON snapshots_cartera
                FOR EACH ROW EXECUTE FUNCTION reportes_proteger_corte_cerrado();
        SQL);

        // Particiones mensuales iniciales (2026-01 a 2027-12); el comando corelana:reportes:particiones crea las futuras.
        for ($mes = 0; $mes < 24; $mes++) {
            DB::select('SELECT reportes_crear_particion_snapshots(?::date)', [date('Y-m-d', (int) mktime(0, 0, 0, 1 + $mes, 1, 2026))]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agregados_corte_cartera');
        DB::statement('DROP TABLE IF EXISTS snapshots_cartera CASCADE');
        DB::statement('DROP FUNCTION IF EXISTS reportes_crear_particion_snapshots(date)');
        Schema::dropIfExists('snapshots_corte');
        Schema::dropIfExists('historial_estados_corte');
        Schema::dropIfExists('cortes');
        DB::statement('DROP FUNCTION IF EXISTS reportes_proteger_corte_cerrado()');
        DB::statement('DROP FUNCTION IF EXISTS reportes_cortes_validar()');
        DB::statement('DROP FUNCTION IF EXISTS corelana_prohibir_modificacion_salvo_corte()');
        Schema::dropIfExists('definiciones_kpi');
        DB::statement('DROP FUNCTION IF EXISTS reportes_definiciones_kpi_validar()');
    }
};
