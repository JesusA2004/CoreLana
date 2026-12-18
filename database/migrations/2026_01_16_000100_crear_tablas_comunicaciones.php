<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Comunicaciones: dispositivos push, preferencias, plantillas versionadas,
 * bandeja in-app, envíos por canal (idempotentes) y recordatorios programables.
 * Ver docs/comunicaciones.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispositivos_push', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('dispositivo_id')->nullable()->comment('Dispositivo autorizado (Organización) del token de sesión');
            $table->text('token_cifrado')->comment('Token FCM cifrado (APP_KEY)');
            $table->char('token_hash', 64)->comment('HMAC-SHA256 del token para unicidad y búsqueda');
            $table->string('plataforma', 10);
            $table->string('app', 15)->comment('gestor | cliente | ejecutivo | supervisor');
            $table->string('identificador_dispositivo', 120)->nullable()->comment('Id de instalación que envía la app (rotación de token por equipo)');
            $table->string('version_app', 30)->nullable();
            $table->boolean('activo')->default(true);
            $table->timestampTz('ultima_actualizacion');
            $table->timestampTz('desactivado_en')->nullable();
            $table->string('motivo_desactivacion', 40)->nullable()->comment('baja_usuario, rotacion, token_invalido, reasignado');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'token_hash']);
            $table->index(['empresa_id', 'usuario_id', 'activo']);
            $table->index(['empresa_id', 'usuario_id', 'identificador_dispositivo']);
            $table->foreign(['empresa_id', 'dispositivo_id'])->references(['empresa_id', 'id'])->on('dispositivos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE dispositivos_push ADD CONSTRAINT dispositivos_push_plataforma_chk CHECK (plataforma IN ('android','ios','web'))");
        DB::statement("ALTER TABLE dispositivos_push ADD CONSTRAINT dispositivos_push_app_chk CHECK (app IN ('gestor','cliente','ejecutivo','supervisor'))");
        DB::statement('ALTER TABLE dispositivos_push ADD CONSTRAINT dispositivos_push_desactivado_chk CHECK (activo OR desactivado_en IS NOT NULL)');

        Schema::create('preferencias_notificacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->cascadeOnDelete();
            $table->string('categoria', 30);
            $table->string('canal', 10);
            $table->boolean('habilitado');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'usuario_id', 'categoria', 'canal']);
        });
        DB::statement("ALTER TABLE preferencias_notificacion ADD CONSTRAINT preferencias_notificacion_canal_chk CHECK (canal IN ('push','email','sms','in_app'))");
        // Las categorías obligatorias no pueden deshabilitarse (también lo valida el servicio).
        DB::statement("ALTER TABLE preferencias_notificacion ADD CONSTRAINT preferencias_notificacion_obligatoria_chk CHECK (habilitado OR categoria NOT IN ('seguridad','transaccional'))");

        Schema::create('horarios_silencio_notificacion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->cascadeOnDelete();
            $table->time('inicio')->comment('Hora local de la empresa');
            $table->time('fin');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'usuario_id']);
        });
        DB::statement('ALTER TABLE horarios_silencio_notificacion ADD CONSTRAINT horarios_silencio_distintos_chk CHECK (inicio <> fin)');

        Schema::create('plantillas_mensaje', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('clave', 80);
            $table->string('canal', 10);
            $table->string('idioma', 5)->default('es');
            $table->unsignedInteger('version');
            $table->string('categoria', 30);
            $table->string('asunto', 200)->nullable();
            $table->text('cuerpo');
            $table->boolean('activa')->default(true);
            $table->foreignId('creada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave', 'canal', 'idioma', 'version']);
            $table->index(['empresa_id', 'clave']);
        });
        DB::statement("ALTER TABLE plantillas_mensaje ADD CONSTRAINT plantillas_mensaje_canal_chk CHECK (canal IN ('push','email','sms','in_app'))");
        DB::statement("ALTER TABLE plantillas_mensaje ADD CONSTRAINT plantillas_mensaje_clave_chk CHECK (clave ~ '^[a-z][a-z0-9_.]*$')");
        DB::statement("ALTER TABLE plantillas_mensaje ADD CONSTRAINT plantillas_mensaje_asunto_chk CHECK (canal <> 'email' OR asunto IS NOT NULL)");
        DB::statement('CREATE UNIQUE INDEX plantillas_mensaje_activa_unica ON plantillas_mensaje (empresa_id, clave, canal, idioma) WHERE activa');

        Schema::create('programaciones_recordatorio', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('nombre', 150);
            $table->boolean('activa')->default(true);
            $table->string('plantilla_clave', 80);
            $table->jsonb('canales')->comment('Lista validada de canales (push, email, sms, in_app)');
            $table->jsonb('audiencia')->comment('Filtros de audiencia (FiltroAudienciaRecordatorio): conjunto flexible y validado');
            $table->string('periodicidad', 10)->comment('diaria | semanal | mensual');
            $table->time('hora')->comment('Hora local de la empresa');
            $table->unsignedSmallInteger('dia_semana')->nullable()->comment('ISO 1=lunes..7=domingo (semanal)');
            $table->unsignedSmallInteger('dia_mes')->nullable()->comment('1..31; si el mes es más corto, último día (mensual)');
            $table->time('ventana_inicio');
            $table->time('ventana_fin');
            $table->unsignedSmallInteger('limite_por_cliente_dia')->default(1);
            $table->date('vigente_desde');
            $table->date('vigente_hasta')->nullable();
            $table->timestampTz('pausada_en')->nullable();
            $table->timestampTz('ultima_ejecucion_en')->nullable();
            $table->foreignId('creada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('actualizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'activa']);
        });
        DB::statement("ALTER TABLE programaciones_recordatorio ADD CONSTRAINT programaciones_periodicidad_chk CHECK (
            (periodicidad = 'diaria' AND dia_semana IS NULL AND dia_mes IS NULL)
            OR (periodicidad = 'semanal' AND dia_semana BETWEEN 1 AND 7 AND dia_mes IS NULL)
            OR (periodicidad = 'mensual' AND dia_mes BETWEEN 1 AND 31 AND dia_semana IS NULL))");
        DB::statement('ALTER TABLE programaciones_recordatorio ADD CONSTRAINT programaciones_ventana_chk CHECK (ventana_inicio < ventana_fin AND hora >= ventana_inicio AND hora < ventana_fin)');
        DB::statement('ALTER TABLE programaciones_recordatorio ADD CONSTRAINT programaciones_limite_chk CHECK (limite_por_cliente_dia BETWEEN 1 AND 20)');
        DB::statement('ALTER TABLE programaciones_recordatorio ADD CONSTRAINT programaciones_vigencia_chk CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)');

        Schema::create('ejecuciones_recordatorio', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('programacion_id');
            $table->timestampTz('programada_para')->comment('Ocurrencia programada (instante); llave de idempotencia de la corrida');
            $table->boolean('es_prueba')->default(false);
            $table->string('estado', 15)->default('en_proceso');
            $table->timestampTz('iniciada_en');
            $table->timestampTz('finalizada_en')->nullable();
            $table->unsignedInteger('candidatos')->default(0);
            $table->unsignedInteger('encoladas')->default(0);
            $table->unsignedInteger('duplicadas')->default(0);
            $table->unsignedInteger('omitidas_filtro')->default(0);
            $table->unsignedInteger('omitidas_limite')->default(0);
            $table->unsignedInteger('omitidas_consentimiento')->default(0);
            $table->unsignedInteger('errores')->default(0);
            $table->string('detalle', 1000)->nullable();
            $table->foreignId('solicitada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->foreign(['empresa_id', 'programacion_id'])->references(['empresa_id', 'id'])->on('programaciones_recordatorio')->restrictOnDelete();
            $table->index(['empresa_id', 'programacion_id', 'programada_para']);
        });
        DB::statement("ALTER TABLE ejecuciones_recordatorio ADD CONSTRAINT ejecuciones_estado_chk CHECK (estado IN ('en_proceso','completada','fallida','omitida'))");
        // Una sola corrida real por ocurrencia: reintentos o varios servidores no duplican envíos.
        DB::statement('CREATE UNIQUE INDEX ejecuciones_recordatorio_ocurrencia_unica ON ejecuciones_recordatorio (programacion_id, programada_para) WHERE NOT es_prueba');

        Schema::create('notificaciones', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->cascadeOnDelete()->comment('Destinatario con usuario (bandeja/push)');
            $table->foreignId('persona_id')->nullable()->constrained('personas')->restrictOnDelete()->comment('Destinatario persona (correo/consentimiento)');
            $table->string('categoria', 30);
            $table->string('prioridad', 10)->default('normal');
            $table->string('titulo', 200);
            $table->text('cuerpo');
            $table->jsonb('datos')->nullable()->comment('Carga de enlace profundo para la app (pantalla, uuid); sin PII');
            $table->string('plantilla_clave', 80)->nullable();
            $table->boolean('visible_en_bandeja')->default(false);
            $table->timestampTz('leida_en')->nullable();
            $table->string('clave_idempotencia', 200);
            $table->string('origen', 60)->nullable()->comment('evento outbox, programación, prueba, manual');
            $table->unsignedBigInteger('programacion_id')->nullable();
            $table->date('fecha_local')->comment('Día local de la empresa en que se generó (límite diario de recordatorios)');
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave_idempotencia']);
            $table->index(['empresa_id', 'usuario_id', 'visible_en_bandeja', 'id']);
            $table->index(['empresa_id', 'programacion_id', 'persona_id', 'fecha_local']);
            $table->unique(['empresa_id', 'id']);
            $table->index('created_at'); // retención por lotes (config/retencion.php)
            $table->foreign(['empresa_id', 'programacion_id'])->references(['empresa_id', 'id'])->on('programaciones_recordatorio')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE notificaciones ADD CONSTRAINT notificaciones_destinatario_chk CHECK (usuario_id IS NOT NULL OR persona_id IS NOT NULL)');
        DB::statement("ALTER TABLE notificaciones ADD CONSTRAINT notificaciones_prioridad_chk CHECK (prioridad IN ('baja','normal','alta'))");
        DB::statement('ALTER TABLE notificaciones ADD CONSTRAINT notificaciones_bandeja_chk CHECK (NOT visible_en_bandeja OR usuario_id IS NOT NULL)');
        // Contador de no leídas de la bandeja (BandejaControlador) sin recorrer las leídas.
        DB::statement('CREATE INDEX notificaciones_no_leidas ON notificaciones (empresa_id, usuario_id) WHERE visible_en_bandeja AND leida_en IS NULL');

        Schema::create('envios_notificacion', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('notificacion_id');
            $table->string('canal', 10);
            $table->string('proveedor', 20);
            $table->string('estado', 12)->default('pendiente');
            $table->string('destino_enmascarado', 120)->nullable();
            $table->string('asunto', 200)->nullable();
            $table->text('cuerpo');
            $table->unsignedSmallInteger('intentos')->default(0);
            $table->string('error', 1000)->nullable();
            $table->string('motivo_descarte', 40)->nullable();
            $table->string('id_externo', 300)->nullable()->comment('Id del proveedor (FCM: projects/.../messages/...; varios tokens separados por coma)');
            $table->string('codigo_error', 60)->nullable()->comment('Código del proveedor del último intento (UNREGISTERED, QUOTA_EXCEEDED, HTTP 503...)');
            $table->timestampTz('ultimo_intento_en')->nullable();
            $table->string('clave_idempotencia', 220);
            $table->timestampTz('programado_para')->nullable()->comment('Diferido por horario de silencio');
            $table->timestampTz('bloqueado_hasta')->nullable()->comment('Reclamo del worker que envía (evita doble envío concurrente)');
            $table->timestampTz('enviado_en')->nullable();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave_idempotencia']);
            $table->unique(['notificacion_id', 'canal']);
            $table->index(['empresa_id', 'estado', 'programado_para']);
            $table->index(['empresa_id', 'canal', 'id']);
            $table->index('created_at'); // retención por lotes (config/retencion.php)
            $table->foreign(['empresa_id', 'notificacion_id'])->references(['empresa_id', 'id'])->on('notificaciones')->cascadeOnDelete();
        });
        DB::statement("ALTER TABLE envios_notificacion ADD CONSTRAINT envios_canal_chk CHECK (canal IN ('push','email','sms','in_app'))");
        DB::statement("ALTER TABLE envios_notificacion ADD CONSTRAINT envios_estado_chk CHECK (estado IN ('pendiente','enviado','fallido','descartado'))");
        DB::statement("ALTER TABLE envios_notificacion ADD CONSTRAINT envios_descarte_chk CHECK (estado <> 'descartado' OR motivo_descarte IS NOT NULL)");
    }

    public function down(): void
    {
        Schema::dropIfExists('envios_notificacion');
        Schema::dropIfExists('notificaciones');
        Schema::dropIfExists('ejecuciones_recordatorio');
        Schema::dropIfExists('programaciones_recordatorio');
        Schema::dropIfExists('plantillas_mensaje');
        Schema::dropIfExists('horarios_silencio_notificacion');
        Schema::dropIfExists('preferencias_notificacion');
        Schema::dropIfExists('dispositivos_push');
    }
};
