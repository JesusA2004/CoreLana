<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Personas — modelo "party".
 *
 * Una persona existe UNA vez por empresa (dedupe por hash HMAC de CURP/RFC).
 * Cliente, colaborador, aval, referencia y representante legal son ROLES/relaciones.
 * PII cifrada (cast encrypted de Laravel, columnas text) + hash determinista para
 * dedupe/búsqueda exacta. Ver docs/adr/0004-modelo-personas.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 10)->comment('fisica | moral');
            $table->string('nombre_completo', 400)->comment('Nombre para mostrar (no es PII sensible)');
            $table->string('nombre_completo_busqueda', 400)->comment('Normalizado (minúsculas, sin acentos) para búsqueda trigram');
            $table->string('estado', 20)->default('activa');
            $table->timestampTz('fusionada_en')->nullable();
            $table->foreignId('persona_destino_id')->nullable()->constrained('personas')->restrictOnDelete()
                ->comment('Persona que absorbió a esta en una fusión');
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'estado']);
            $table->index(['empresa_id', 'tipo']);
            $table->index(['empresa_id', 'uuid']); // listados por cursor ordenados por uuid (docs/rendimiento.md)
        });
        DB::statement("ALTER TABLE personas ADD CONSTRAINT personas_tipo_chk CHECK (tipo IN ('fisica','moral'))");
        DB::statement("ALTER TABLE personas ADD CONSTRAINT personas_estado_chk CHECK (estado IN ('activa','inactiva','fusionada'))");
        DB::statement("ALTER TABLE personas ADD CONSTRAINT personas_fusion_chk CHECK ((estado = 'fusionada') = (fusionada_en IS NOT NULL AND persona_destino_id IS NOT NULL))");
        DB::statement('CREATE INDEX personas_nombre_trgm ON personas USING gin (nombre_completo_busqueda gin_trgm_ops)');

        Schema::create('personas_fisicas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->unique()->constrained('personas')->restrictOnDelete();
            $table->string('nombres', 150);
            $table->string('primer_apellido', 100);
            $table->string('segundo_apellido', 100)->nullable();
            $table->date('fecha_nacimiento')->nullable();
            $table->string('sexo', 1)->nullable()->comment('H | M | X');
            $table->text('curp_cifrado')->nullable();
            $table->char('curp_hash', 64)->nullable();
            $table->text('rfc_cifrado')->nullable();
            $table->char('rfc_hash', 64)->nullable();
            $table->char('nacionalidad', 2)->default('MX')->comment('ISO 3166-1 alfa-2');
            $table->string('pais_nacimiento', 2)->nullable();
            $table->string('entidad_nacimiento', 60)->nullable();
            $table->string('estado_civil', 20)->nullable();
            $table->string('regimen_matrimonial', 30)->nullable();
            $table->string('ocupacion', 150)->nullable();
            $table->string('actividad_economica', 150)->nullable();
            $table->decimal('ingresos_mensuales', 24, 2)->nullable();
            $table->decimal('egresos_mensuales', 24, 2)->nullable();
            $table->unsignedSmallInteger('dependientes_economicos')->nullable();
            $table->string('escolaridad', 40)->nullable();
            $table->timestampsTz();

            $table->index(['empresa_id', 'fecha_nacimiento']);
        });
        DB::statement('CREATE UNIQUE INDEX personas_fisicas_curp_unico ON personas_fisicas (empresa_id, curp_hash) WHERE curp_hash IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX personas_fisicas_rfc_unico ON personas_fisicas (empresa_id, rfc_hash) WHERE rfc_hash IS NOT NULL');
        DB::statement("ALTER TABLE personas_fisicas ADD CONSTRAINT personas_fisicas_sexo_chk CHECK (sexo IS NULL OR sexo IN ('H','M','X'))");
        DB::statement('ALTER TABLE personas_fisicas ADD CONSTRAINT personas_fisicas_montos_chk CHECK (coalesce(ingresos_mensuales,0) >= 0 AND coalesce(egresos_mensuales,0) >= 0)');

        Schema::create('personas_morales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->unique()->constrained('personas')->restrictOnDelete();
            $table->string('razon_social', 300);
            $table->string('nombre_comercial', 200)->nullable();
            $table->string('regimen_capital', 60)->nullable();
            $table->text('rfc_cifrado')->nullable();
            $table->char('rfc_hash', 64)->nullable();
            $table->date('fecha_constitucion')->nullable();
            $table->char('pais_constitucion', 2)->default('MX');
            $table->string('actividad_economica', 150)->nullable();
            $table->string('folio_mercantil', 60)->nullable();
            $table->decimal('ingresos_mensuales', 24, 2)->nullable();
            $table->decimal('egresos_mensuales', 24, 2)->nullable();
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX personas_morales_rfc_unico ON personas_morales (empresa_id, rfc_hash) WHERE rfc_hash IS NOT NULL');

        Schema::create('identificaciones', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->string('tipo', 30)->comment('ine, pasaporte, cedula_profesional, licencia, forma_migratoria, otra');
            $table->text('numero_cifrado');
            $table->char('numero_hash', 64);
            $table->string('emisor', 120)->nullable();
            $table->date('emitida_en')->nullable();
            $table->date('vigente_hasta')->nullable();
            $table->boolean('principal')->default(false);
            $table->timestampTz('verificada_en')->nullable();
            $table->foreignId('verificada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'persona_id']);
            $table->index(['empresa_id', 'numero_hash']);
        });

        Schema::create('domicilios', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->string('tipo', 20)->comment('particular, laboral, negocio, fiscal, correspondencia, otro');
            $table->string('calle', 200);
            $table->string('numero_exterior', 30)->nullable();
            $table->string('numero_interior', 30)->nullable();
            $table->string('colonia', 150)->nullable();
            $table->string('codigo_postal', 10)->nullable();
            $table->string('localidad', 150)->nullable();
            $table->string('municipio', 150)->nullable();
            $table->string('estado', 100)->nullable();
            $table->char('pais', 2)->default('MX');
            $table->string('entre_calles', 300)->nullable();
            $table->string('referencias', 500)->nullable();
            $table->geography('ubicacion', 'point', 4326)->nullable();
            $table->decimal('precision_metros', 10, 2)->nullable();
            $table->string('origen_ubicacion', 20)->nullable()->comment('gps_dispositivo, geocodificacion, captura_manual');
            $table->foreignId('consentimiento_id')->nullable()->comment('Consentimiento de geolocalización (FK abajo)');
            $table->string('tipo_vivienda', 30)->nullable();
            $table->unsignedSmallInteger('anios_residencia')->nullable();
            $table->boolean('vigente')->default(true);
            $table->timestampTz('verificado_en')->nullable();
            $table->foreignId('verificado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'persona_id', 'vigente']);
            $table->index(['empresa_id', 'codigo_postal']);
        });
        DB::statement('CREATE INDEX domicilios_ubicacion_gist ON domicilios USING gist (ubicacion)');
        DB::statement('ALTER TABLE domicilios ADD CONSTRAINT domicilios_ubicacion_consentimiento_chk CHECK (ubicacion IS NULL OR (consentimiento_id IS NOT NULL AND origen_ubicacion IS NOT NULL))');

        Schema::create('contactos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->string('tipo', 20)->comment('celular, telefono_fijo, correo, whatsapp, otro');
            $table->text('valor_cifrado');
            $table->char('valor_hash', 64);
            $table->string('etiqueta', 60)->nullable();
            $table->boolean('principal')->default(false);
            $table->timestampTz('verificado_en')->nullable();
            $table->boolean('vigente')->default(true);
            $table->timestampsTz();

            $table->index(['empresa_id', 'persona_id']);
            $table->index(['empresa_id', 'valor_hash']);
        });

        Schema::create('referencias', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete()->comment('Persona que da la referencia (titular)');
            $table->foreignId('persona_referencia_id')->nullable()->constrained('personas')->restrictOnDelete()
                ->comment('Si la referencia ya existe como persona');
            $table->string('tipo', 20)->comment('personal, familiar, laboral, comercial');
            $table->string('nombre', 250);
            $table->string('parentesco', 60)->nullable();
            $table->text('telefono_cifrado')->nullable();
            $table->unsignedSmallInteger('anios_conocerse')->nullable();
            $table->string('resultado_verificacion', 20)->nullable()->comment('pendiente, positiva, negativa, no_localizada');
            $table->timestampTz('verificada_en')->nullable();
            $table->foreignId('verificada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notas')->nullable();
            $table->timestampsTz();

            $table->index(['empresa_id', 'persona_id']);
        });

        Schema::create('relaciones_personas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete()->comment('Titular');
            $table->foreignId('persona_relacionada_id')->constrained('personas')->restrictOnDelete();
            $table->string('tipo', 30)->comment('aval, obligado_solidario, representante_legal, beneficiario, conyuge, familiar, socio, apoderado, dependiente_economico');
            $table->string('detalle', 120)->nullable()->comment('Parentesco u observación');
            $table->decimal('porcentaje', 5, 2)->nullable()->comment('Beneficiarios / participación de socios');
            $table->date('vigente_desde')->nullable();
            $table->date('vigente_hasta')->nullable();
            $table->boolean('vigente')->default(true);
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'persona_id', 'tipo']);
            $table->index(['empresa_id', 'persona_relacionada_id', 'tipo']);
        });
        DB::statement('ALTER TABLE relaciones_personas ADD CONSTRAINT relaciones_personas_distintas_chk CHECK (persona_id <> persona_relacionada_id)');
        DB::statement('CREATE UNIQUE INDEX relaciones_personas_vigente_unica ON relaciones_personas (empresa_id, persona_id, persona_relacionada_id, tipo) WHERE vigente');

        Schema::create('consentimientos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->string('tipo', 30)->comment('tratamiento_datos, consulta_buro, geolocalizacion, comunicaciones, comunicaciones_comerciales');
            $table->string('version_texto', 30);
            $table->char('hash_texto', 64)->comment('SHA-256 del texto exacto aceptado');
            $table->string('medio', 20)->comment('firma_autografa, firma_electronica, app, web, verbal_grabado');
            $table->timestampTz('otorgado_en');
            $table->timestampTz('revocado_en')->nullable();
            $table->string('motivo_revocacion', 300)->nullable();
            $table->jsonb('evidencia')->nullable()->comment('ip, dispositivo, documento_uuid, geolocalización de firma; sin PII completa');
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'persona_id', 'tipo']);
        });
        DB::statement('ALTER TABLE domicilios ADD CONSTRAINT domicilios_consentimiento_fk FOREIGN KEY (consentimiento_id) REFERENCES consentimientos (id) ON DELETE RESTRICT');

        Schema::create('documentos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->string('tipo', 40)->comment('identificacion_oficial, comprobante_domicilio, curp, rfc_constancia, comprobante_ingresos, acta_constitutiva, poder_notarial, contrato, fotografia, otro');
            $table->string('disco', 30);
            $table->string('ruta', 500)->comment('empresas/{uuid}/personas/{uuid}/documentos/{uuid}.{ext}');
            $table->string('nombre_original', 255);
            $table->string('mime', 100);
            $table->unsignedBigInteger('tamano_bytes');
            $table->char('hash_sha256', 64);
            $table->string('estado', 20)->default('pendiente')->comment('pendiente, validado, rechazado');
            $table->timestampTz('validado_en')->nullable();
            $table->foreignId('validado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_rechazo', 300)->nullable();
            $table->date('vigente_hasta')->nullable();
            $table->foreignId('subido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['empresa_id', 'persona_id', 'tipo']);
            $table->index(['empresa_id', 'hash_sha256']);
        });
        DB::statement("ALTER TABLE documentos ADD CONSTRAINT documentos_estado_chk CHECK (estado IN ('pendiente','validado','rechazado'))");

        Schema::create('solicitudes_fusion_personas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('persona_origen_id')->constrained('personas')->restrictOnDelete()->comment('Persona absorbida');
            $table->foreignId('persona_destino_id')->constrained('personas')->restrictOnDelete()->comment('Persona que permanece');
            $table->string('motivo', 500);
            $table->string('estado', 20)->default('pendiente')->comment('pendiente, aplicada, rechazada');
            $table->foreignId('solicitada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('autorizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('aplicada_en')->nullable();
            $table->jsonb('resumen')->nullable()->comment('Registros re-apuntados por tabla');
            $table->timestampsTz();

            $table->index(['empresa_id', 'estado']);
        });
        DB::statement('ALTER TABLE solicitudes_fusion_personas ADD CONSTRAINT solicitudes_fusion_distintas_chk CHECK (persona_origen_id <> persona_destino_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitudes_fusion_personas');
        Schema::dropIfExists('documentos');
        DB::statement('ALTER TABLE IF EXISTS domicilios DROP CONSTRAINT IF EXISTS domicilios_consentimiento_fk');
        Schema::dropIfExists('consentimientos');
        Schema::dropIfExists('relaciones_personas');
        Schema::dropIfExists('referencias');
        Schema::dropIfExists('contactos');
        Schema::dropIfExists('domicilios');
        Schema::dropIfExists('identificaciones');
        Schema::dropIfExists('personas_morales');
        Schema::dropIfExists('personas_fisicas');
        Schema::dropIfExists('personas');
    }
};
