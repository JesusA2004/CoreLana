<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Originación (3/4): dictamen, comités de crédito, contrapropuestas, excepciones de política
 * y aprobaciones. Dictámenes, votos, excepciones y aprobaciones son inmutables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dictamenes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->foreignId('analista_usuario_id')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('evaluacion_crediticia_id');
            $table->string('recomendacion', 20)->comment('aprobar, rechazar, contraproponer');
            $table->decimal('monto_propuesto', 24, 2)->nullable();
            $table->unsignedSmallInteger('plazo_propuesto')->nullable();
            $table->string('frecuencia_propuesta', 20)->nullable();
            $table->text('condiciones_propuestas')->nullable();
            $table->text('justificacion');
            $table->timestampTz('dictaminado_en');

            $table->unique(['empresa_id', 'solicitud_credito_id']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
            $table->foreign(['evaluacion_crediticia_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('evaluaciones_crediticias')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE dictamenes ADD CONSTRAINT dictamenes_chk CHECK (recomendacion IN ('aprobar','rechazar','contraproponer') AND (monto_propuesto IS NULL OR monto_propuesto > 0))");

        Schema::create('comites', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('sucursal_id')->nullable()->constrained('sucursales')->restrictOnDelete()->comment('NULL = comité de empresa');
            $table->string('nombre', 150);
            $table->unsignedSmallInteger('quorum')->comment('Votos mínimos para resolver');
            $table->boolean('activo')->default(true);
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['id', 'empresa_id']);
            $table->index(['empresa_id', 'sucursal_id', 'activo']);
        });
        DB::statement('ALTER TABLE comites ADD CONSTRAINT comites_quorum_chk CHECK (quorum >= 1)');

        Schema::create('miembros_comite', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('comite_id');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('rol', 20)->comment('presidente, secretario, vocal');
            $table->boolean('activo')->default(true);
            $table->timestampsTz();

            $table->unique(['comite_id', 'usuario_id']);
            $table->foreign(['comite_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('comites')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE miembros_comite ADD CONSTRAINT miembros_comite_rol_chk CHECK (rol IN ('presidente','secretario','vocal'))");

        Schema::create('sesiones_comite', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('comite_id');
            $table->timestampTz('fecha_sesion');
            $table->string('estado', 20)->default('abierta')->comment('abierta, cerrada');
            $table->unsignedSmallInteger('quorum')->comment('Copia del quórum del comité al abrir');
            $table->unsignedSmallInteger('miembros_convocados')->comment('Miembros activos al abrir');
            $table->foreignId('abierta_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cerrada_en')->nullable();
            $table->timestampsTz();

            $table->unique(['id', 'empresa_id']);
            $table->index(['empresa_id', 'comite_id', 'estado']);
            $table->foreign(['comite_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('comites')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE sesiones_comite ADD CONSTRAINT sesiones_comite_chk CHECK (estado IN ('abierta','cerrada') AND quorum >= 1 AND miembros_convocados >= quorum)");

        Schema::create('solicitudes_sesion_comite', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('sesion_comite_id');
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->unsignedSmallInteger('orden');
            $table->string('resultado', 20)->nullable()->comment('aprobada, rechazada, contrapropuesta, retirada (cancelación); NULL = pendiente');
            $table->unsignedSmallInteger('votos_favor')->default(0);
            $table->unsignedSmallInteger('votos_contra')->default(0);
            $table->unsignedSmallInteger('abstenciones')->default(0);
            $table->timestampTz('resuelta_en')->nullable();
            $table->timestampsTz();

            $table->unique(['sesion_comite_id', 'solicitud_credito_id']);
            $table->index(['empresa_id', 'solicitud_credito_id']);
            $table->foreign(['sesion_comite_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('sesiones_comite')->restrictOnDelete();
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE solicitudes_sesion_comite ADD CONSTRAINT solicitudes_sesion_comite_chk CHECK ((resultado IS NULL OR resultado IN ('aprobada','rechazada','contrapropuesta','retirada')) AND (resultado IS NULL) = (resuelta_en IS NULL))");
        DB::statement('CREATE UNIQUE INDEX solicitudes_sesion_comite_pendiente_uq ON solicitudes_sesion_comite (empresa_id, solicitud_credito_id) WHERE resultado IS NULL');

        Schema::create('votos_comite', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('solicitud_sesion_comite_id')->constrained('solicitudes_sesion_comite')->restrictOnDelete();
            $table->foreignId('miembro_comite_id')->constrained('miembros_comite')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('voto', 20)->comment('a_favor, en_contra, abstencion');
            $table->string('comentario', 1000)->nullable();
            $table->timestampTz('votado_en');

            $table->unique(['solicitud_sesion_comite_id', 'miembro_comite_id']);
            $table->index(['empresa_id', 'usuario_id']);
        });
        DB::statement("ALTER TABLE votos_comite ADD CONSTRAINT votos_comite_voto_chk CHECK (voto IN ('a_favor','en_contra','abstencion'))");

        Schema::create('contrapropuestas', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->foreignId('propuesta_por')->constrained('users')->restrictOnDelete();
            $table->decimal('monto', 24, 2);
            $table->unsignedSmallInteger('plazo');
            $table->string('frecuencia', 20);
            $table->unsignedSmallInteger('periodos_gracia')->default(0);
            $table->date('fecha_desembolso_estimada');
            $table->date('fecha_primer_pago_estimada')->nullable();
            // Resultado de la re-simulación con la versión de producto de la solicitud
            $table->decimal('tasa_anual', 20, 12);
            $table->string('regla_tasa_id', 60);
            $table->decimal('cuota_periodica', 24, 2);
            $table->decimal('total_pagos', 24, 2);
            $table->decimal('cat_porcentaje', 8, 1)->nullable();
            $table->text('motivo');
            $table->string('estado', 20)->default('pendiente')->comment('pendiente, aceptada, rechazada');
            $table->timestampTz('respondida_en')->nullable();
            $table->foreignId('respuesta_registrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['id', 'empresa_id']);
            $table->index(['empresa_id', 'solicitud_credito_id']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE contrapropuestas ADD CONSTRAINT contrapropuestas_chk CHECK (monto > 0 AND plazo > 0 AND estado IN ('pendiente','aceptada','rechazada') AND ((estado = 'pendiente') = (respondida_en IS NULL)))");
        DB::statement("CREATE UNIQUE INDEX contrapropuestas_pendiente_uq ON contrapropuestas (empresa_id, solicitud_credito_id) WHERE estado = 'pendiente'");

        Schema::create('excepciones_politica', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->unsignedSmallInteger('ronda_aprobacion');
            $table->string('tipo', 30)->comment('elegibilidad, exposicion, capacidad_pago, garantias');
            $table->string('incumplimiento', 1000)->comment('Regla de política incumplida');
            $table->text('justificacion');
            $table->foreignId('autorizada_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('autorizada_en');

            $table->unique(['empresa_id', 'solicitud_credito_id', 'ronda_aprobacion', 'tipo']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE excepciones_politica ADD CONSTRAINT excepciones_politica_chk CHECK (tipo IN ('elegibilidad','exposicion','capacidad_pago','garantias') AND length(justificacion) >= 30)");

        Schema::create('aprobaciones_credito', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->unsignedSmallInteger('ronda_aprobacion');
            $table->string('instancia', 40)->comment('Nivel de niveles_autorizacion_producto (p. ej. gerente_sucursal) o comite');
            $table->unsignedSmallInteger('nivel')->nullable();
            $table->foreignId('aprobador_usuario_id')->nullable()->constrained('users')->restrictOnDelete()->comment('NULL si resolvió un comité');
            $table->unsignedBigInteger('sesion_comite_id')->nullable();
            $table->decimal('monto', 24, 2);
            $table->string('comentario', 1000)->nullable();
            $table->timestampTz('aprobado_en');

            $table->index(['empresa_id', 'solicitud_credito_id']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
            $table->foreign(['sesion_comite_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('sesiones_comite')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE aprobaciones_credito ADD CONSTRAINT aprobaciones_credito_chk CHECK (monto > 0 AND (aprobador_usuario_id IS NOT NULL OR sesion_comite_id IS NOT NULL))');
        DB::statement('CREATE UNIQUE INDEX aprobaciones_credito_aprobador_uq ON aprobaciones_credito (empresa_id, solicitud_credito_id, ronda_aprobacion, aprobador_usuario_id) WHERE aprobador_usuario_id IS NOT NULL');

        // --- Mesa de control: catálogo de motivos de rechazo, rechazos y devoluciones ---
        Schema::create('motivos_rechazo', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 40);
            $table->string('nombre', 200);
            $table->string('categoria', 30)->comment('perfil_crediticio, documentacion, capacidad_pago, buro, pld, otro');
            $table->boolean('activo')->default(true);
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave']);
            $table->unique(['id', 'empresa_id']);
        });
        DB::statement("ALTER TABLE motivos_rechazo ADD CONSTRAINT motivos_rechazo_chk CHECK (categoria IN ('perfil_crediticio','documentacion','capacidad_pago','buro','pld','otro') AND clave ~ '^[a-z][a-z0-9_]{1,39}$')");

        // Rechazos (inmutables): quién, cuándo, motivo de catálogo (copiado) + texto libre.
        // persona_id permite consultar el historial de rechazos cuando la persona vuelve a solicitar.
        Schema::create('rechazos_solicitud', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->foreignId('persona_id')->constrained('personas')->restrictOnDelete();
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->unsignedBigInteger('motivo_rechazo_id')->nullable()->comment('NULL solo en rechazo por votación de comité');
            $table->string('motivo_clave', 40)->nullable()->comment('Copia de la clave del catálogo al rechazar');
            $table->string('categoria', 30);
            $table->text('comentario');
            $table->string('instancia', 20)->comment('mesa_control, analisis, comite');
            $table->string('estado_al_rechazar', 30);
            $table->foreignId('rechazado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('rechazado_en');

            $table->unique(['solicitud_credito_id']);
            $table->index(['empresa_id', 'persona_id', 'rechazado_en']);
            $table->index(['empresa_id', 'categoria', 'rechazado_en']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
            $table->foreign(['motivo_rechazo_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('motivos_rechazo')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE rechazos_solicitud ADD CONSTRAINT rechazos_solicitud_chk CHECK (
            categoria IN ('perfil_crediticio','documentacion','capacidad_pago','buro','pld','otro')
            AND instancia IN ('mesa_control','analisis','comite')
            AND (motivo_rechazo_id IS NOT NULL OR instancia = 'comite')
            AND (rechazado_por IS NOT NULL OR instancia = 'comite')
            AND length(trim(comentario)) >= 5)");

        // Devoluciones al promotor (inmutables) con observaciones de mesa de control/análisis.
        Schema::create('devoluciones_solicitud', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitud_credito_id');
            $table->string('estado_origen', 30);
            $table->text('observaciones');
            $table->foreignId('devuelto_por')->constrained('users')->restrictOnDelete();
            $table->timestampTz('devuelto_en');

            $table->index(['empresa_id', 'solicitud_credito_id']);
            $table->foreign(['solicitud_credito_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('solicitudes_credito')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE devoluciones_solicitud ADD CONSTRAINT devoluciones_solicitud_chk CHECK (length(trim(observaciones)) >= 5)');

        foreach (['dictamenes', 'votos_comite', 'excepciones_politica', 'aprobaciones_credito', 'rechazos_solicitud', 'devoluciones_solicitud'] as $tabla) {
            DB::unprepared("CREATE TRIGGER {$tabla}_inmutable BEFORE UPDATE OR DELETE ON {$tabla} FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();");
        }
    }

    public function down(): void
    {
        foreach (['devoluciones_solicitud', 'rechazos_solicitud', 'motivos_rechazo', 'aprobaciones_credito', 'excepciones_politica', 'contrapropuestas', 'votos_comite', 'solicitudes_sesion_comite', 'sesiones_comite', 'miembros_comite', 'comites', 'dictamenes'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
