<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seguridad sobre tablas base de Laravel:
 *  - users: uuid público, bandera de superadministrador de plataforma (no es rol de empresa), bloqueo.
 *  - personal_access_tokens (Sanctum): token ligado a empresa + dispositivo, uuid público.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('es_superadministrador')->default(false)
                ->comment('Operador de plataforma. Se audita cada uso; nunca se asigna por API.');
            $table->timestampTz('bloqueado_en')->nullable();
            $table->string('motivo_bloqueo', 300)->nullable();
            $table->timestampTz('ultimo_acceso_en')->nullable();
            $table->timestampTz('dado_de_baja_en')->nullable()
                ->comment('Baja total (sin acceso a ninguna empresa). Implica bloqueado_en; solo se revierte con seguridad.usuario.reactivar');
            $table->string('motivo_baja', 300)->nullable();
        });
        DB::statement('ALTER TABLE users ADD COLUMN uuid uuid NOT NULL DEFAULT uuidv7()');
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_uuid_unique UNIQUE (uuid)');

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->uuid('uuid')->nullable()->unique();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('dispositivo_id')->nullable()->constrained('dispositivos')->cascadeOnDelete();
            $table->index(['empresa_id', 'dispositivo_id']);
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('dispositivo_id');
            $table->dropConstrainedForeignId('empresa_id');
            $table->dropColumn('uuid');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['uuid', 'es_superadministrador', 'bloqueado_en', 'motivo_bloqueo', 'ultimo_acceso_en', 'dado_de_baja_en', 'motivo_baja']);
        });
    }
};
