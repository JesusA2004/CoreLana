<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Liga usuarios con personas: un usuario de la app cliente (tipo_usuario = cliente)
 * se crea SOLO mediante invitación QR; un colaborador puede tener usuario interno.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('persona_id')->nullable()->constrained('personas')->restrictOnDelete();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->restrictOnDelete()
                ->comment('Empresa del usuario cliente (los internos se asignan vía Seguridad)');
            $table->string('tipo_usuario', 15)->default('interno')->comment('interno | cliente');
        });
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_tipo_usuario_chk CHECK (tipo_usuario IN ('interno','cliente'))");
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_cliente_persona_chk CHECK (tipo_usuario <> 'cliente' OR (persona_id IS NOT NULL AND empresa_id IS NOT NULL))");
        // Un solo usuario cliente por persona.
        DB::statement("CREATE UNIQUE INDEX users_persona_cliente_unico ON users (persona_id) WHERE tipo_usuario = 'cliente'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_persona_cliente_unico');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('persona_id');
            $table->dropConstrainedForeignId('empresa_id');
            $table->dropColumn('tipo_usuario');
        });
    }
};
