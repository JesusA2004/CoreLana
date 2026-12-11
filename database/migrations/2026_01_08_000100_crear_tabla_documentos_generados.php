<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Infraestructura compartida de documentos PDF (app/Nucleo/Documentos).
 *
 * documentos_generados: registro inmutable de cada PDF generado y almacenado (contratos,
 * estados de cuenta, recibos, calendarios, convenios). Solo metadatos: el archivo vive en el
 * disco configurado bajo empresas/{uuid}/... y su integridad se verifica con hash_sha256.
 * La crea Originación (primer consumidor); la usan todos los dominios que generan PDF.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documentos_generados', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('tipo', 40)->comment('contrato, estado_cuenta, recibo, calendario_pagos, convenio, otro');
            $table->string('vista', 150)->comment('Vista Blade usada (resources/views/pdf/...)');
            $table->string('disco', 30);
            $table->string('ruta', 500)->comment('empresas/{uuid}/...');
            $table->char('hash_sha256', 64);
            $table->unsignedBigInteger('tamano_bytes');
            $table->string('referencia_tipo', 100)->nullable()->comment('Morph del recurso al que pertenece');
            $table->unsignedBigInteger('referencia_id')->nullable();
            $table->foreignId('generado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('generado_en');
            $table->timestampTz('created_at')->nullable();

            $table->unique(['empresa_id', 'disco', 'ruta']);
            $table->index(['empresa_id', 'referencia_tipo', 'referencia_id']);
            $table->index(['empresa_id', 'tipo', 'generado_en']);
        });

        DB::statement("ALTER TABLE documentos_generados ADD CONSTRAINT documentos_generados_hash_chk CHECK (hash_sha256 ~ '^[0-9a-f]{64}$')");
        DB::statement("ALTER TABLE documentos_generados ADD CONSTRAINT documentos_generados_ruta_chk CHECK (ruta LIKE 'empresas/%')");
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER documentos_generados_inmutable
                BEFORE UPDATE OR DELETE ON documentos_generados
                FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('documentos_generados');
    }
};
