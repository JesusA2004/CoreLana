<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Riesgos — buró de crédito.
 *
 * - proveedores_buro: catálogo de PLATAFORMA (sin empresa_id) con los hosts permitidos por proveedor
 *   (allowlist anti-SSRF: una empresa nunca puede apuntar las credenciales a una URL arbitraria).
 * - configuraciones_buro_empresa: credenciales cifradas (cast encrypted:array) por empresa/proveedor/ambiente.
 * - consultas_buro: nacen 'pendiente' (tx corta) y pasan UNA vez a su estado final tras la llamada al
 *   proveedor, que ocurre FUERA de toda transacción (ADR 0006); después son inmutables (trigger). Resumen normalizado en columnas; la respuesta cruda del proveedor vive
 *   CIFRADA en el almacenamiento (empresas/{uuid}/buro/...) con su SHA-256, nunca en JSON en claro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proveedores_buro', function (Blueprint $table) {
            $table->id();
            $table->string('clave', 30)->unique()->comment('buro_de_credito | circulo_de_credito | simulador');
            $table->string('nombre', 120);
            $table->jsonb('hosts_permitidos')->comment('Hosts HTTPS permitidos por ambiente: {"sandbox": [...], "produccion": [...]}');
            $table->boolean('requiere_credenciales')->default(true);
            $table->boolean('activo')->default(true);
            $table->timestampsTz();
        });

        $ahora = now();
        DB::table('proveedores_buro')->insert([
            [
                'clave' => 'buro_de_credito',
                'nombre' => 'Buró de Crédito (Trans Union de México)',
                // TODO-verificar con el proveedor: hosts definitivos de su API Gateway por ambiente.
                'hosts_permitidos' => json_encode(['sandbox' => ['apigateway.burodecredito.com.mx'], 'produccion' => ['apigateway.burodecredito.com.mx']]),
                'requiere_credenciales' => true,
                'activo' => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ],
            [
                'clave' => 'circulo_de_credito',
                'nombre' => 'Círculo de Crédito',
                // TODO-verificar con el proveedor: hosts definitivos (API Hub) por ambiente.
                'hosts_permitidos' => json_encode(['sandbox' => ['services.circulodecredito.com.mx'], 'produccion' => ['services.circulodecredito.com.mx']]),
                'requiere_credenciales' => true,
                'activo' => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ],
            [
                'clave' => 'simulador',
                'nombre' => 'Simulador sandbox (sin datos reales)',
                'hosts_permitidos' => json_encode(['sandbox' => [], 'produccion' => []]),
                'requiere_credenciales' => false,
                'activo' => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ],
        ]);

        Schema::create('configuraciones_buro_empresa', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('proveedor_buro_id')->constrained('proveedores_buro')->restrictOnDelete();
            $table->string('ambiente', 12)->comment('sandbox | produccion');
            $table->text('credenciales_cifradas')->nullable()->comment('Cast encrypted:array (usuario, contrasena, api_key, referencias a certificados). Nunca se expone.');
            $table->string('endpoint_base', 300)->nullable()->comment('https://<host permitido>/... validado contra proveedores_buro.hosts_permitidos');
            $table->boolean('activo')->default(true);
            $table->unsignedInteger('limite_consultas_dia')->default(100);
            $table->decimal('costo_consulta', 24, 2)->default(0);
            $table->unsignedSmallInteger('ventana_reutilizacion_dias')->default(30)->comment('Reutiliza una consulta válida de la misma persona dentro de N días');
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('actualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'proveedor_buro_id', 'ambiente']);
            $table->index(['empresa_id', 'activo']);
        });
        DB::statement("ALTER TABLE configuraciones_buro_empresa ADD CONSTRAINT config_buro_ambiente_chk CHECK (ambiente IN ('sandbox','produccion'))");
        DB::statement("ALTER TABLE configuraciones_buro_empresa ADD CONSTRAINT config_buro_endpoint_chk CHECK (endpoint_base IS NULL OR endpoint_base ~ '^https://')");
        DB::statement('ALTER TABLE configuraciones_buro_empresa ADD CONSTRAINT config_buro_costo_chk CHECK (costo_consulta >= 0)');

        Schema::create('consultas_buro', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('folio', 20)->comment('Folios serie consulta_buro');
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->foreignId('solicitud_credito_id')->nullable()->constrained('solicitudes_credito')->restrictOnDelete();
            $table->foreignId('proveedor_buro_id')->constrained('proveedores_buro')->restrictOnDelete();
            $table->foreignId('configuracion_buro_empresa_id')->constrained('configuraciones_buro_empresa')->restrictOnDelete();
            $table->string('ambiente', 12);
            $table->string('tipo', 20)->comment('prospector | informe_completo | score');
            $table->foreignId('consentimiento_id')->constrained('consentimientos')->restrictOnDelete()
                ->comment('Consentimiento consulta_buro vigente y otorgado ANTES de la consulta (obligatorio)');
            $table->foreignId('solicitada_por')->constrained('users')->restrictOnDelete();
            $table->boolean('forzada')->default(false)->comment('Se omitió la ventana de reutilización (permiso riesgos.consulta.forzar)');
            $table->string('estado', 12)->default('pendiente')->comment('pendiente | exitosa | sin_hit | fallida');
            $table->unsignedSmallInteger('intentos')->default(1)->comment('Llamadas al proveedor (reintento de pendiente vencida)');
            $table->timestampTz('intento_iniciado_en')->nullable()->comment('Inicio del último intento: una pendiente más antigua que N minutos se puede reintentar');
            $table->string('codigo_error', 40)->nullable();
            $table->string('mensaje_error', 300)->nullable()->comment('Sin PII ni cuerpo del proveedor');
            $table->string('folio_proveedor', 80)->nullable();
            // Resumen normalizado (columnas; no JSON con datos del reporte).
            $table->smallInteger('score')->nullable();
            $table->unsignedSmallInteger('num_cuentas_abiertas')->nullable();
            $table->decimal('saldo_total', 24, 2)->nullable();
            $table->unsignedInteger('peor_atraso_dias')->nullable();
            $table->string('mop_maximo', 2)->nullable()->comment('Manera de pago máxima (01..99)');
            $table->unsignedSmallInteger('consultas_6m')->nullable();
            $table->jsonb('alertas')->default('[]')->comment('Solo códigos de alerta normalizados (p. ej. consultas_excesivas)');
            $table->boolean('hit_pld')->default(false);
            // Respuesta cruda cifrada en almacenamiento de objetos.
            $table->string('reporte_disco', 30)->nullable();
            $table->string('reporte_ruta', 300)->nullable()->comment('empresas/{uuid}/buro/{yyyy}/{mm}/{consulta_uuid}.enc');
            $table->char('reporte_sha256', 64)->nullable()->comment('SHA-256 del contenido en claro (verificación tras descifrar)');
            $table->unsignedInteger('reporte_bytes')->nullable();
            $table->string('reporte_tipo_contenido', 60)->nullable();
            $table->decimal('costo', 24, 2)->default(0);
            $table->unsignedInteger('duracion_ms')->nullable();
            $table->timestampTz('solicitada_en');
            $table->timestampTz('respondida_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'folio']);
            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'persona_id', 'estado', 'respondida_en']);
            $table->index(['empresa_id', 'solicitada_en']);
            $table->index(['empresa_id', 'solicitud_credito_id']);
        });
        DB::statement("ALTER TABLE consultas_buro ADD CONSTRAINT consultas_buro_tipo_chk CHECK (tipo IN ('prospector','informe_completo','score'))");
        DB::statement("ALTER TABLE consultas_buro ADD CONSTRAINT consultas_buro_estado_chk CHECK (estado IN ('pendiente','exitosa','sin_hit','fallida'))");
        DB::statement("ALTER TABLE consultas_buro ADD CONSTRAINT consultas_buro_error_chk CHECK ((estado = 'fallida') = (codigo_error IS NOT NULL))");
        DB::statement('ALTER TABLE consultas_buro ADD CONSTRAINT consultas_buro_reporte_chk CHECK ((reporte_ruta IS NULL) = (reporte_sha256 IS NULL))');
        DB::statement('ALTER TABLE consultas_buro ADD CONSTRAINT consultas_buro_score_chk CHECK (score IS NULL OR score BETWEEN 0 AND 1000)');
        DB::statement("ALTER TABLE consultas_buro ADD CONSTRAINT consultas_buro_respuesta_chk CHECK ((estado = 'pendiente') = (respondida_en IS NULL))");
        DB::statement("CREATE INDEX consultas_buro_pendientes ON consultas_buro (empresa_id, intento_iniciado_en) WHERE estado = 'pendiente'");
        // Solo se actualiza mientras está pendiente (reintento o resultado) y sin cambiar su identidad; nunca se borra.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION riesgos_consultas_buro_transicion() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'consultas_buro no se borra' USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.estado <> 'pendiente' THEN
                    RAISE EXCEPTION 'consulta de buró % concluida: inmutable', OLD.folio USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.uuid <> OLD.uuid OR NEW.empresa_id <> OLD.empresa_id OR NEW.folio <> OLD.folio OR NEW.persona_id <> OLD.persona_id
                   OR NEW.consentimiento_id <> OLD.consentimiento_id OR NEW.tipo <> OLD.tipo OR NEW.solicitada_en <> OLD.solicitada_en THEN
                    RAISE EXCEPTION 'No se puede cambiar la identidad de la consulta de buró' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$ LANGUAGE plpgsql;
            CREATE TRIGGER consultas_buro_transicion BEFORE UPDATE OR DELETE ON consultas_buro
                FOR EACH ROW EXECUTE FUNCTION riesgos_consultas_buro_transicion();
        SQL);

        // FK hacia atrás (patrón acordado): evaluaciones_crediticias (Originación, 2026_01_08) se crea antes
        // que consultas_buro; la restricción la agrega el dominio referenciado. Compuesta por empresa.
        DB::statement('ALTER TABLE evaluaciones_crediticias ADD CONSTRAINT evaluaciones_crediticias_consulta_buro_fk
            FOREIGN KEY (empresa_id, consulta_buro_id) REFERENCES consultas_buro (empresa_id, id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE IF EXISTS evaluaciones_crediticias DROP CONSTRAINT IF EXISTS evaluaciones_crediticias_consulta_buro_fk');
        Schema::dropIfExists('consultas_buro');
        DB::unprepared('DROP FUNCTION IF EXISTS riesgos_consultas_buro_transicion()');
        Schema::dropIfExists('configuraciones_buro_empresa');
        Schema::dropIfExists('proveedores_buro');
    }
};
