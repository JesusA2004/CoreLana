<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo de sesiones: historial durable de accesos (las filas de `sessions` y de
 * `personal_access_tokens` desaparecen al cerrar/revocar; aquí queda el rastro).
 *
 * - Tabla de PLATAFORMA (como users/personal_access_tokens): las sesiones web no pertenecen a una
 *   empresa (el usuario cambia de empresa activa dentro de la misma sesión), por eso empresa_id es
 *   NULL en web y obligatorio en app (CHECK). Los listados de administración filtran por empresa.
 * - uuid = personal_access_tokens.uuid para sesiones app; para web, el uuid guardado en la sesión.
 * - Datos minimizados: IP truncada (IPv4 /24, IPv6 /48) y navegador/SO ya analizados; nunca el
 *   user-agent completo, el id de sesión ni el token.
 * - Los registros CERRADOS los puede eliminar su titular o un administrador (no es bitácora
 *   inmutable: la bitácora de auditoría conserva el rastro del cierre y de la eliminación).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('historial_sesiones', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('usuario_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->cascadeOnDelete()
                ->comment('Empresa del token (app). NULL en sesiones web (multiempresa)');
            $table->string('tipo', 5)->comment('web | app');
            $table->string('estado', 10)->default('activa')->comment('activa | cerrada | revocada | expirada');
            $table->foreignId('dispositivo_id')->nullable()->constrained('dispositivos')->nullOnDelete();
            $table->string('dispositivo_nombre', 120)->nullable();
            $table->string('dispositivo_modelo', 120)->nullable();
            $table->string('plataforma', 20)->nullable();
            $table->string('version_app', 40)->nullable();
            $table->string('navegador', 60)->nullable();
            $table->string('sistema_operativo', 60)->nullable();
            $table->ipAddress('ip_minimizada')->nullable()->comment('IPv4 /24 o IPv6 /48');
            $table->timestampTz('iniciada_en');
            $table->timestampTz('ultima_actividad_en')->nullable();
            $table->timestampTz('expira_en')->nullable();
            $table->timestampTz('cerrada_en')->nullable();
            $table->foreignId('cerrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_cierre', 40)->nullable();
            $table->timestampsTz();

            $table->index(['usuario_id', 'iniciada_en', 'id'], 'historial_sesiones_usuario_cursor_idx');
            $table->index(['empresa_id', 'usuario_id']);
        });

        DB::statement("ALTER TABLE historial_sesiones ADD CONSTRAINT historial_sesiones_tipo_chk CHECK (tipo IN ('web','app'))");
        DB::statement("ALTER TABLE historial_sesiones ADD CONSTRAINT historial_sesiones_estado_chk CHECK (estado IN ('activa','cerrada','revocada','expirada'))");
        DB::statement("ALTER TABLE historial_sesiones ADD CONSTRAINT historial_sesiones_cierre_chk CHECK ((estado = 'activa') = (cerrada_en IS NULL))");
        DB::statement("ALTER TABLE historial_sesiones ADD CONSTRAINT historial_sesiones_empresa_chk CHECK (tipo = 'web' OR empresa_id IS NOT NULL)");
        DB::statement("CREATE INDEX historial_sesiones_activas_idx ON historial_sesiones (usuario_id) WHERE estado = 'activa'");

        // Cualquier borrado de un token (cierre, revocación, dispositivo bloqueado, prune de Sanctum,
        // borrado masivo desde otro dominio) cierra su sesión en el historial. El código de Seguridad
        // marca antes el estado/motivo precisos; el trigger solo actúa si la sesión sigue activa.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION seguridad_cerrar_historial_token() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.uuid IS NOT NULL THEN
                    UPDATE historial_sesiones
                       SET estado = CASE WHEN OLD.expires_at IS NOT NULL AND OLD.expires_at <= now() THEN 'expirada' ELSE 'revocada' END,
                           motivo_cierre = CASE WHEN OLD.expires_at IS NOT NULL AND OLD.expires_at <= now() THEN 'token_vencido' ELSE 'token_eliminado' END,
                           cerrada_en = now(),
                           ultima_actividad_en = COALESCE(OLD.last_used_at, ultima_actividad_en),
                           updated_at = now()
                     WHERE uuid = OLD.uuid AND estado = 'activa';
                END IF;
                RETURN OLD;
            END;
            $$;
            CREATE TRIGGER personal_access_tokens_cierra_historial
                AFTER DELETE ON personal_access_tokens
                FOR EACH ROW EXECUTE FUNCTION seguridad_cerrar_historial_token();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS personal_access_tokens_cierra_historial ON personal_access_tokens');
        DB::unprepared('DROP FUNCTION IF EXISTS seguridad_cerrar_historial_token()');
        Schema::dropIfExists('historial_sesiones');
    }
};
