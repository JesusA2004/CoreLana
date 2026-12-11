<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Tesorería — estados de cuenta y movimientos bancarios.
 *
 *  - layouts_estado_cuenta: mapeo configurable de columnas por banco (CSV/XLSX).
 *  - estados_cuenta_bancarios: cada archivo importado (idempotente por hash de archivo).
 *  - movimientos_bancarios: INMUTABLES (corelana_prohibir_modificacion). Dedupe por hash de
 *    línea único por cuenta. Correcciones = movimiento contrario que referencia al original.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('layouts_estado_cuenta', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('banco_id')->nullable();
            $table->string('nombre', 120);
            $table->string('formato', 4)->comment('csv | xlsx');
            $table->char('delimitador', 1)->default(',');
            $table->string('codificacion', 20)->default('UTF-8');
            $table->unsignedSmallInteger('filas_encabezado')->default(1)->comment('Filas a omitir antes de los datos');
            $table->string('formato_fecha', 20)->default('d/m/Y')->comment('Formato PHP (DateTime::createFromFormat)');
            $table->char('separador_decimal', 1)->default('.');
            $table->string('separador_miles', 1)->default(',');
            $table->jsonb('mapeo')->comment('campo => índice de columna (0-based): fecha_operacion, fecha_valor, concepto, referencia, cargo, abono, monto (con signo), saldo');
            $table->boolean('activo')->default(true);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'nombre']);
            $table->foreign(['empresa_id', 'banco_id'])->references(['empresa_id', 'id'])->on('bancos')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE layouts_estado_cuenta ADD CONSTRAINT layouts_estado_cuenta_formato_chk CHECK (formato IN ('csv','xlsx'))");
        DB::statement("ALTER TABLE layouts_estado_cuenta ADD CONSTRAINT layouts_estado_cuenta_decimal_chk CHECK (separador_decimal IN ('.',',') AND separador_miles IN ('', ',', '.', ' ', '''') AND separador_miles <> separador_decimal)");

        Schema::create('estados_cuenta_bancarios', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('cuenta_bancaria_id');
            $table->unsignedBigInteger('layout_id');
            $table->string('archivo_nombre', 255);
            $table->char('archivo_hash', 64)->comment('SHA-256 del archivo: re-importar el mismo archivo no duplica');
            $table->string('archivo_ruta', 500)->nullable()->comment('empresas/{uuid}/tesoreria/estados-cuenta/{uuid}.{ext}');
            $table->date('periodo_desde')->nullable();
            $table->date('periodo_hasta')->nullable();
            $table->decimal('saldo_inicial', 24, 2)->nullable()->comment('Declarado (capturado o deducido de la columna saldo)');
            $table->decimal('saldo_final', 24, 2)->nullable();
            $table->decimal('total_cargos', 24, 2)->default(0);
            $table->decimal('total_abonos', 24, 2)->default(0);
            $table->string('estado', 15)->comment('importado | rechazado');
            $table->unsignedInteger('lineas_leidas')->default(0);
            $table->unsignedInteger('lineas_importadas')->default(0);
            $table->unsignedInteger('lineas_duplicadas')->default(0);
            $table->unsignedInteger('lineas_invalidas')->default(0);
            $table->jsonb('reporte')->comment('Errores por línea, advertencias y verificación de saldos');
            $table->foreignId('importado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->index(['empresa_id', 'cuenta_bancaria_id', 'archivo_hash']);
            $table->index(['empresa_id', 'cuenta_bancaria_id', 'periodo_desde']);
            $table->foreign(['empresa_id', 'cuenta_bancaria_id'])->references(['empresa_id', 'id'])->on('cuentas_bancarias')->restrictOnDelete();
            $table->foreign(['empresa_id', 'layout_id'])->references(['empresa_id', 'id'])->on('layouts_estado_cuenta')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE estados_cuenta_bancarios ADD CONSTRAINT estados_cuenta_estado_chk CHECK (estado IN ('importado','rechazado'))");
        // Un archivo se importa una sola vez por cuenta; un archivo rechazado puede reintentarse (p. ej. tras corregir el layout).
        DB::statement("CREATE UNIQUE INDEX estados_cuenta_archivo_unico ON estados_cuenta_bancarios (empresa_id, cuenta_bancaria_id, archivo_hash) WHERE estado = 'importado'");

        Schema::create('movimientos_bancarios', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('cuenta_bancaria_id');
            $table->date('fecha_operacion');
            $table->date('fecha_valor');
            $table->timestampTz('registrado_en')->useCurrent();
            $table->decimal('cargo', 24, 2)->default(0);
            $table->decimal('abono', 24, 2)->default(0);
            $table->decimal('saldo_reportado', 24, 2)->nullable()->comment('Saldo que reporta el banco tras el movimiento (si el layout lo trae)');
            $table->string('referencia', 100)->nullable();
            $table->string('referencia_normalizada', 100)->nullable()->comment('Solo dígitos y letras en mayúsculas, para conciliación por referencia exacta');
            $table->string('concepto', 500);
            $table->string('origen', 15)->comment('estado_cuenta | manual | sistema');
            $table->unsignedBigInteger('estado_cuenta_id')->nullable();
            $table->unsignedInteger('numero_linea')->nullable();
            $table->char('hash_linea', 64);
            $table->unsignedBigInteger('movimiento_revertido_id')->nullable()->comment('Movimiento que este compensa (corrección de un manual)');
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('metadatos')->nullable();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['cuenta_bancaria_id', 'hash_linea']);
            $table->index(['empresa_id', 'cuenta_bancaria_id', 'fecha_valor', 'id']);
            $table->index(['empresa_id', 'referencia_normalizada']);
            $table->index(['empresa_id', 'estado_cuenta_id']);
            $table->foreign(['empresa_id', 'cuenta_bancaria_id'])->references(['empresa_id', 'id'])->on('cuentas_bancarias')->restrictOnDelete();
            $table->foreign(['empresa_id', 'estado_cuenta_id'])->references(['empresa_id', 'id'])->on('estados_cuenta_bancarios')->restrictOnDelete();
            $table->foreign(['empresa_id', 'movimiento_revertido_id'])->references(['empresa_id', 'id'])->on('movimientos_bancarios')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE movimientos_bancarios ADD CONSTRAINT movimientos_bancarios_importe_chk CHECK ((cargo > 0 AND abono = 0) OR (abono > 0 AND cargo = 0))');
        DB::statement("ALTER TABLE movimientos_bancarios ADD CONSTRAINT movimientos_bancarios_origen_chk CHECK (origen IN ('estado_cuenta','manual','sistema'))");
        DB::statement("ALTER TABLE movimientos_bancarios ADD CONSTRAINT movimientos_bancarios_estado_cuenta_chk CHECK ((origen = 'estado_cuenta') = (estado_cuenta_id IS NOT NULL))");
        DB::statement('CREATE UNIQUE INDEX movimientos_bancarios_reverso_unico ON movimientos_bancarios (movimiento_revertido_id) WHERE movimiento_revertido_id IS NOT NULL');
        DB::statement('CREATE TRIGGER movimientos_bancarios_inmutable BEFORE UPDATE OR DELETE ON movimientos_bancarios FOR EACH ROW EXECUTE FUNCTION corelana_prohibir_modificacion()');
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_bancarios');
        Schema::dropIfExists('estados_cuenta_bancarios');
        Schema::dropIfExists('layouts_estado_cuenta');
    }
};
