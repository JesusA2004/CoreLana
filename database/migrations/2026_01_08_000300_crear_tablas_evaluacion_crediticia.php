<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Originación (2/4): evaluación crediticia.
 *
 *  - parametros_evaluacion: parámetros de la fórmula de capacidad de pago por empresa
 *    (producto NULL = valor general de la empresa) o por producto.
 *  - reglas_evaluacion: reglas de pre-scoring VERSIONADAS e inmutables (editar = nueva versión).
 *    Su resultado es SIEMPRE una sugerencia sujeta a revisión humana: nunca aprueba.
 *  - evaluaciones_crediticias + resultados_reglas_evaluacion: resultado inmutable con la
 *    versión de cada regla y los parámetros usados.
 *  - estudios_socioeconomicos: datos declarados (1:1 con la solicitud).
 *  - visitas_investigacion: geography(Point,4326) + distancia PostGIS al domicilio declarado.
 *  - Integración con Riesgos (docs/riesgos.md): cada evaluación guarda el resultado del motor de políticas
 *    de riesgo (EvaluacionRiesgoCredito): evaluacion_riesgo_id, política aplicada (id, clave, versión),
 *    resultado_riesgo, motivos_riesgo (explicados), score_buro y consulta_buro_id usada. decision_reglas es
 *    el pre-scoring propio; decision_sugerida = la más severa de ambas (sigue siendo SOLO sugerencia).
 *    Las FK compuestas hacia consultas_buro / politicas_riesgo / evaluaciones_riesgo (2026_01_15, posteriores)
 *    las agregan las migraciones de Riesgos con ALTER TABLE evaluaciones_crediticias (patrón de FK hacia atrás).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parametros_evaluacion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('producto_crediticio_id')->nullable()->constrained('productos_crediticios')->restrictOnDelete();
            $table->decimal('ratio_maximo_cuota_ingreso', 20, 12)->comment('Fracción máxima del ingreso disponible comprometible en la cuota mensual (0.40 = 40 %)');
            $table->boolean('incluir_deudas_en_egresos')->default(true);
            $table->integer('puntaje_minimo_sugerir_aprobar')->default(0);
            $table->decimal('distancia_maxima_visita_metros', 12, 2)->default(500);
            $table->foreignId('actualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'producto_crediticio_id']);
        });
        DB::statement('CREATE UNIQUE INDEX parametros_evaluacion_producto_uq ON parametros_evaluacion (empresa_id, producto_crediticio_id) NULLS NOT DISTINCT');
        DB::statement('ALTER TABLE parametros_evaluacion ADD CONSTRAINT parametros_evaluacion_chk CHECK (ratio_maximo_cuota_ingreso > 0 AND ratio_maximo_cuota_ingreso <= 1 AND distancia_maxima_visita_metros >= 0)');

        Schema::create('reglas_evaluacion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('producto_crediticio_id')->nullable()->constrained('productos_crediticios')->restrictOnDelete()->comment('NULL = todas');
            $table->string('clave', 60);
            $table->unsignedInteger('version');
            $table->string('nombre', 200);
            $table->string('variable', 40);
            $table->string('operador', 4);
            $table->decimal('valor', 30, 12);
            $table->integer('puntaje')->default(0)->comment('Se suma si la condición se cumple');
            $table->string('decision_sugerida', 20)->nullable()->comment('rechazar, revisar; NULL = solo puntaje');
            $table->unsignedInteger('prioridad')->default(100);
            $table->boolean('activa')->default(true);
            $table->timestampTz('retirada_en')->nullable();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave', 'version']);
            $table->index(['empresa_id', 'activa', 'producto_crediticio_id']);
        });
        DB::statement("ALTER TABLE reglas_evaluacion ADD CONSTRAINT reglas_evaluacion_chk CHECK (
            variable IN ('ratio_cuota_ingreso','ingreso_disponible','ingreso_total','monto_solicitado','plazo','ciclo_cliente','edad','antiguedad_negocio_meses','anios_residencia','dependientes_economicos','distancia_visita_metros','visitas_negativas')
            AND operador IN ('lt','lte','gt','gte','eq','neq')
            AND (decision_sugerida IS NULL OR decision_sugerida IN ('rechazar','revisar'))
            AND clave ~ '^[a-z][a-z0-9_]{1,59}$' AND version >= 1)");
        DB::statement('CREATE UNIQUE INDEX reglas_evaluacion_activa_uq ON reglas_evaluacion (empresa_id, clave) WHERE activa');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION originacion_proteger_regla_evaluacion() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Las reglas de evaluación no se eliminan: se retiran' USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                -- Solo se permite retirar (activa true -> false) una vez; la condición es inmutable.
                IF (to_jsonb(NEW) - 'activa' - 'retirada_en' - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'activa' - 'retirada_en' - 'updated_at')
                   OR (OLD.activa = false) THEN
                    RAISE EXCEPTION 'Regla de evaluación %/v%: inmutable (cree una nueva versión)', OLD.clave, OLD.version
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER reglas_evaluacion_proteger
                BEFORE UPDATE OR DELETE ON reglas_evaluacion
                FOR EACH ROW EXECUTE FUNCTION originacion_proteger_regla_evaluacion();
        SQL);

        Schema::create('estudios_socioeconomicos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->decimal('ingreso_principal_mensual', 24, 2);
            $table->decimal('otros_ingresos_mensuales', 24, 2)->default(0);
            $table->decimal('gastos_familiares_mensuales', 24, 2)->default(0);
            $table->decimal('renta_vivienda_mensual', 24, 2)->default(0);
            $table->decimal('pagos_deudas_mensuales', 24, 2)->default(0);
            $table->decimal('otros_egresos_mensuales', 24, 2)->default(0);
            $table->string('fuente_ingresos', 30)->comment('empleo, negocio_propio, pension, remesas, mixto, otro');
            $table->string('ocupacion', 120)->nullable();
            $table->string('giro_negocio', 120)->nullable();
            $table->unsignedSmallInteger('antiguedad_negocio_meses')->nullable();
            $table->unsignedSmallInteger('antiguedad_empleo_meses')->nullable();
            $table->string('tipo_vivienda', 20)->nullable()->comment('propia, rentada, familiar, hipotecada, otra');
            $table->unsignedSmallInteger('anios_residencia')->nullable();
            $table->unsignedSmallInteger('dependientes_economicos')->nullable();
            $table->string('escolaridad', 30)->nullable();
            $table->text('observaciones')->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'solicitud_credito_id']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE estudios_socioeconomicos ADD CONSTRAINT estudios_socioeconomicos_chk CHECK (
            ingreso_principal_mensual >= 0 AND otros_ingresos_mensuales >= 0 AND gastos_familiares_mensuales >= 0
            AND renta_vivienda_mensual >= 0 AND pagos_deudas_mensuales >= 0 AND otros_egresos_mensuales >= 0
            AND fuente_ingresos IN ('empleo','negocio_propio','pension','remesas','mixto','otro')
            AND (tipo_vivienda IS NULL OR tipo_vivienda IN ('propia','rentada','familiar','hipotecada','otra')))");

        Schema::create('evaluaciones_crediticias', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->unsignedSmallInteger('numero')->comment('Consecutivo por solicitud');
            $table->foreignId('evaluado_por')->constrained('users')->restrictOnDelete();
            $table->foreignId('parametros_evaluacion_id')->nullable()->constrained('parametros_evaluacion')->restrictOnDelete()->comment('NULL = valores por defecto documentados');
            // Datos declarados (copia del estudio socioeconómico en el momento de evaluar)
            $table->decimal('ingreso_total_mensual', 24, 2);
            $table->decimal('egreso_total_mensual', 24, 2);
            $table->decimal('ingreso_disponible_mensual', 24, 2);
            // Cuota simulada por el Motor con la versión de la solicitud
            $table->string('frecuencia', 20);
            $table->decimal('cuota_periodica', 24, 2)->comment('Máximo total de cuota de la tabla simulada');
            $table->decimal('cuota_mensual_equivalente', 24, 2)->comment('cuota_periodica × periodos por año / 12');
            $table->decimal('ratio_maximo_cuota_ingreso', 20, 12);
            $table->boolean('incluir_deudas_en_egresos');
            $table->decimal('capacidad_pago_mensual', 24, 2)->comment('max(0, ingreso disponible) × ratio máximo');
            $table->decimal('ratio_cuota_ingreso', 20, 12)->nullable()->comment('cuota mensual / ingreso disponible; NULL si no hay ingreso disponible');
            $table->boolean('cumple_capacidad');
            $table->integer('puntaje_total');
            $table->integer('puntaje_minimo_sugerir_aprobar');
            $table->string('decision_reglas', 20)->comment('Sugerencia del pre-scoring propio (reglas_evaluacion + capacidad de pago)');
            $table->string('decision_sugerida', 20)->comment('La más severa entre decision_reglas y resultado_riesgo; SIEMPRE sujeta a revisión humana');
            // Resultado del motor de políticas de Riesgos (instantánea inmutable para dictamen y comité).
            $table->unsignedBigInteger('evaluacion_riesgo_id')->comment('FK compuesta → evaluaciones_riesgo (la agrega 2026_01_15_000200)');
            $table->unsignedBigInteger('politica_riesgo_id')->comment('FK compuesta → politicas_riesgo (la agrega 2026_01_15_000200)');
            $table->string('politica_riesgo_clave', 60);
            $table->unsignedInteger('politica_riesgo_version');
            $table->string('resultado_riesgo', 10)->comment('aprobar | revisar | rechazar (motor de políticas de riesgo)');
            $table->jsonb('motivos_riesgo')->default('[]')->comment('Reglas incumplidas: clave, variable, operador, umbral, observado, resultado, explicacion (sin PII)');
            $table->smallInteger('score_buro')->nullable()->comment('Score de la consulta usada (NULL = sin consulta válida o sin hit)');
            $table->unsignedBigInteger('consulta_buro_id')->nullable()->comment('Consulta de buró usada por el motor; FK compuesta → consultas_buro (la agrega 2026_01_15_000100)');
            $table->timestampTz('evaluado_en');

            $table->unique(['empresa_id', 'solicitud_credito_id', 'numero']);
            $table->unique(['id', 'empresa_id']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE evaluaciones_crediticias ADD CONSTRAINT evaluaciones_crediticias_chk CHECK (decision_sugerida IN ('aprobar','revisar','rechazar') AND cuota_periodica >= 0 AND capacidad_pago_mensual >= 0)");
        DB::statement("ALTER TABLE evaluaciones_crediticias ADD CONSTRAINT evaluaciones_crediticias_riesgo_chk CHECK (
            decision_reglas IN ('aprobar','revisar','rechazar') AND resultado_riesgo IN ('aprobar','revisar','rechazar')
            AND jsonb_typeof(motivos_riesgo) = 'array'
            AND (resultado_riesgo = 'aprobar') = (jsonb_array_length(motivos_riesgo) = 0)
            AND decision_sugerida = CASE WHEN 'rechazar' IN (decision_reglas, resultado_riesgo) THEN 'rechazar'
                                         WHEN 'revisar' IN (decision_reglas, resultado_riesgo) THEN 'revisar' ELSE 'aprobar' END)");
        DB::statement('CREATE INDEX evaluaciones_crediticias_riesgo_idx ON evaluaciones_crediticias (empresa_id, evaluacion_riesgo_id)');
        DB::statement('CREATE INDEX evaluaciones_crediticias_consulta_idx ON evaluaciones_crediticias (empresa_id, consulta_buro_id) WHERE consulta_buro_id IS NOT NULL');

        Schema::create('resultados_reglas_evaluacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('evaluacion_crediticia_id');
            $table->foreignId('regla_evaluacion_id')->constrained('reglas_evaluacion')->restrictOnDelete();
            $table->string('clave', 60);
            $table->unsignedInteger('version');
            $table->decimal('valor_observado', 30, 12)->nullable()->comment('NULL = dato no disponible: la regla no se cumple');
            $table->boolean('cumplida');
            $table->integer('puntaje_aplicado');
            $table->string('decision_sugerida', 20)->nullable();

            $table->unique(['evaluacion_crediticia_id', 'regla_evaluacion_id']);
            $table->foreign(['evaluacion_crediticia_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('evaluaciones_crediticias')->restrictOnDelete();
        });

        foreach (['evaluaciones_crediticias', 'resultados_reglas_evaluacion'] as $tabla) {
            DB::unprepared("CREATE TRIGGER {$tabla}_inmutable BEFORE UPDATE OR DELETE ON {$tabla} FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();");
        }

        Schema::create('visitas_investigacion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->string('tipo', 20)->comment('domicilio, negocio');
            $table->string('estado', 20)->default('programada');
            $table->timestampTz('programada_para');
            $table->foreignId('investigador_usuario_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('domicilio_id')->nullable()->constrained('domicilios')->restrictOnDelete()->comment('Domicilio declarado a verificar (Personas)');
            $table->timestampTz('realizada_en')->nullable();
            $table->string('resultado', 20)->nullable()->comment('positiva, negativa, no_localizado');
            $table->text('observaciones')->nullable();
            $table->geography('ubicacion', 'point', 4326)->nullable();
            $table->decimal('precision_metros', 10, 2)->nullable();
            $table->string('origen_ubicacion', 20)->nullable()->comment('gps_dispositivo, captura_manual');
            $table->decimal('distancia_domicilio_metros', 12, 2)->nullable()->comment('ST_Distance(geography) al domicilio declarado');
            $table->foreignId('programada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'solicitud_credito_id']);
            $table->index(['empresa_id', 'investigador_usuario_id', 'estado']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::statement('CREATE INDEX visitas_investigacion_ubicacion_gist ON visitas_investigacion USING gist (ubicacion)');
        DB::statement("ALTER TABLE visitas_investigacion ADD CONSTRAINT visitas_investigacion_chk CHECK (
            tipo IN ('domicilio','negocio') AND estado IN ('programada','realizada','cancelada')
            AND (resultado IS NULL OR resultado IN ('positiva','negativa','no_localizado'))
            AND ((estado = 'realizada') = (realizada_en IS NOT NULL AND resultado IS NOT NULL))
            AND (ubicacion IS NULL OR (precision_metros IS NOT NULL AND origen_ubicacion IN ('gps_dispositivo','captura_manual'))))");

        Schema::create('evidencias_visita', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('visita_investigacion_id')->constrained('visitas_investigacion')->restrictOnDelete();
            $table->string('tipo', 20)->comment('fotografia, documento, firma, audio, otro');
            $table->string('disco', 30);
            $table->string('ruta', 500);
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano_bytes');
            $table->char('hash_sha256', 64);
            $table->timestampTz('capturada_en');
            $table->string('descripcion', 300)->nullable();
            $table->timestampTz('created_at')->nullable();

            $table->index(['empresa_id', 'visita_investigacion_id']);
        });
        DB::statement("ALTER TABLE evidencias_visita ADD CONSTRAINT evidencias_visita_chk CHECK (tipo IN ('fotografia','documento','firma','audio','otro') AND hash_sha256 ~ '^[0-9a-f]{64}$' AND ruta LIKE 'empresas/%')");
        DB::unprepared('CREATE TRIGGER evidencias_visita_inmutable BEFORE UPDATE OR DELETE ON evidencias_visita FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();');
    }

    public function down(): void
    {
        Schema::dropIfExists('evidencias_visita');
        Schema::dropIfExists('visitas_investigacion');
        Schema::dropIfExists('resultados_reglas_evaluacion');
        Schema::dropIfExists('evaluaciones_crediticias');
        Schema::dropIfExists('estudios_socioeconomicos');
        Schema::dropIfExists('reglas_evaluacion');
        DB::unprepared('DROP FUNCTION IF EXISTS originacion_proteger_regla_evaluacion()');
        Schema::dropIfExists('parametros_evaluacion');
    }
};
