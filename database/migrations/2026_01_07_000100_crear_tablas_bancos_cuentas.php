<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dominio Tesorería — catálogos y cuentas.
 *
 *  - configuraciones_tesoreria: parámetros por empresa (prefijo de referencias, umbrales de
 *    autorización dual, tolerancia de conciliación).
 *  - bancos: catálogo por empresa (clave Banxico de 3 dígitos usada en la CLABE + código SPEI).
 *  - cuentas_bancarias: número y CLABE cifrados + hash HMAC + últimos 4. El SALDO NO se guarda:
 *    se deriva de movimientos_bancarios (saldo_apertura + Σ abonos − Σ cargos).
 *  - cuentas_deposito_clientes: a qué cuenta deben depositar los clientes, por alcance y vigencia.
 *    Historial: nunca se sobrescribe; una nueva versión cierra la anterior (solo se permite
 *    actualizar las columnas de cierre).
 *  - referencias_pago: referencia numérica con dígitos verificadores por crédito (polimórfica).
 *
 * Ver docs/tesoreria.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('configuraciones_tesoreria', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->unique()->constrained('empresas')->restrictOnDelete();
            $table->string('prefijo_referencia', 6)->default('')->comment('Dígitos fijos al inicio de cada referencia de pago de la empresa');
            $table->unsignedSmallInteger('longitud_secuencia_referencia')->default(8);
            $table->decimal('umbral_dual_fondeo', 24, 2)->nullable()->comment('Desde este monto un fondeo requiere dos autorizadores distintos; NULL = nunca');
            $table->decimal('umbral_dual_remesa', 24, 2)->nullable()->comment('Desde este monto una remesa requiere dos autorizadores distintos; NULL = nunca');
            $table->unsignedSmallInteger('tolerancia_dias_conciliacion')->default(2)->comment('Ventana ± días para la regla monto + fecha');
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE configuraciones_tesoreria ADD CONSTRAINT configuraciones_tesoreria_prefijo_chk CHECK (prefijo_referencia ~ '^[0-9]{0,6}$')");
        DB::statement('ALTER TABLE configuraciones_tesoreria ADD CONSTRAINT configuraciones_tesoreria_longitud_chk CHECK (longitud_secuencia_referencia BETWEEN 6 AND 12)');
        DB::statement('ALTER TABLE configuraciones_tesoreria ADD CONSTRAINT configuraciones_tesoreria_umbrales_chk CHECK (coalesce(umbral_dual_fondeo, 0) >= 0 AND coalesce(umbral_dual_remesa, 0) >= 0)');
        DB::statement('ALTER TABLE configuraciones_tesoreria ADD CONSTRAINT configuraciones_tesoreria_tolerancia_chk CHECK (tolerancia_dias_conciliacion <= 31)');

        Schema::create('bancos', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->char('clave_banxico', 3)->comment('Clave de 3 dígitos de la institución (primeros 3 dígitos de la CLABE)');
            $table->string('codigo_spei', 5)->nullable()->comment('Código de participante SPEI (5 dígitos)');
            $table->string('nombre', 150);
            $table->string('nombre_corto', 60)->nullable();
            $table->boolean('activo')->default(true);
            $table->timestampsTz();

            $table->unique(['empresa_id', 'clave_banxico']);
            $table->unique(['empresa_id', 'id']);
        });
        DB::statement("ALTER TABLE bancos ADD CONSTRAINT bancos_clave_chk CHECK (clave_banxico ~ '^[0-9]{3}$')");
        DB::statement("ALTER TABLE bancos ADD CONSTRAINT bancos_spei_chk CHECK (codigo_spei IS NULL OR codigo_spei ~ '^[0-9]{5}$')");

        Schema::create('cuentas_bancarias', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('banco_id');
            $table->string('alias', 100);
            $table->string('titular', 250)->comment('Nombre del titular/beneficiario de la cuenta');
            $table->text('numero_cuenta_cifrado');
            $table->char('numero_cuenta_hash', 64);
            $table->char('numero_cuenta_ultimos4', 4);
            $table->text('clabe_cifrada')->nullable();
            $table->char('clabe_hash', 64)->nullable();
            $table->char('clabe_ultimos4', 4)->nullable();
            $table->char('moneda', 3)->default('MXN');
            $table->string('tipo', 20)->comment('operativa | concentradora | dispersion | recaudacion | nomina');
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->foreignId('cuenta_contable_id')->nullable()->constrained('cuentas_contables')->restrictOnDelete()
                ->comment('Subcuenta de Bancos (1.1.02…) del catálogo de Contabilidad');
            $table->decimal('saldo_apertura', 24, 2)->default(0)->comment('Saldo al abrir la cuenta en el sistema; el saldo vigente se deriva de movimientos');
            $table->date('fecha_apertura')->nullable();
            $table->text('credenciales_integracion_cifradas')->nullable()->comment('API keys de integración bancaria (cifradas). Nunca contraseñas de banca en línea');
            $table->string('estado', 10)->default('activa');
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'id']);
            $table->unique(['empresa_id', 'alias']);
            $table->index(['empresa_id', 'estado', 'tipo']);
            $table->index(['empresa_id', 'sucursal_id']);
            $table->foreign(['empresa_id', 'banco_id'])->references(['empresa_id', 'id'])->on('bancos')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE cuentas_bancarias ADD CONSTRAINT cuentas_bancarias_tipo_chk CHECK (tipo IN ('operativa','concentradora','dispersion','recaudacion','nomina'))");
        DB::statement("ALTER TABLE cuentas_bancarias ADD CONSTRAINT cuentas_bancarias_estado_chk CHECK (estado IN ('activa','inactiva'))");
        DB::statement("ALTER TABLE cuentas_bancarias ADD CONSTRAINT cuentas_bancarias_moneda_chk CHECK (moneda ~ '^[A-Z]{3}$')");
        DB::statement("ALTER TABLE cuentas_bancarias ADD CONSTRAINT cuentas_bancarias_ultimos_chk CHECK (numero_cuenta_ultimos4 ~ '^[0-9]{1,4}$' AND (clabe_ultimos4 IS NULL OR clabe_ultimos4 ~ '^[0-9]{4}$'))");
        DB::statement('ALTER TABLE cuentas_bancarias ADD CONSTRAINT cuentas_bancarias_clabe_chk CHECK ((clabe_cifrada IS NULL) = (clabe_hash IS NULL) AND (clabe_hash IS NULL) = (clabe_ultimos4 IS NULL))');
        DB::statement('CREATE UNIQUE INDEX cuentas_bancarias_clabe_unico ON cuentas_bancarias (empresa_id, clabe_hash) WHERE clabe_hash IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX cuentas_bancarias_numero_unico ON cuentas_bancarias (empresa_id, banco_id, numero_cuenta_hash)');

        Schema::create('cuentas_deposito_clientes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('cuenta_bancaria_id');
            $table->string('alcance', 20)->comment('empresa | region | producto | sucursal | producto_sucursal');
            $table->unsignedBigInteger('region_id')->nullable();
            $table->unsignedBigInteger('sucursal_id')->nullable();
            $table->unsignedBigInteger('producto_id')->nullable();
            $table->string('clave_alcance', 80)->comment('Generada: alcance + ids; identifica el ámbito para el historial');
            $table->timestampTz('vigente_desde');
            $table->timestampTz('vigente_hasta')->nullable()->comment('Exclusivo. NULL = abierta');
            $table->string('beneficiario', 250);
            $table->text('instrucciones')->nullable();
            $table->string('convenio', 40)->nullable()->comment('Convenio CIE / referencia de convenio del banco');
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('reemplazada_por_id')->nullable();
            $table->foreignId('cerrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_cierre', 300)->nullable();
            $table->timestampsTz();

            $table->index(['empresa_id', 'alcance', 'vigente_desde']);
            $table->index(['empresa_id', 'sucursal_id']);
            $table->index(['empresa_id', 'producto_id']);
            $table->foreign(['empresa_id', 'cuenta_bancaria_id'])->references(['empresa_id', 'id'])->on('cuentas_bancarias')->restrictOnDelete();
            $table->foreign(['empresa_id', 'sucursal_id'])->references(['empresa_id', 'id'])->on('sucursales')->restrictOnDelete();
            $table->foreign(['empresa_id', 'region_id'])->references(['empresa_id', 'id'])->on('regiones')->restrictOnDelete();
            $table->foreign(['producto_id', 'empresa_id'])->references(['id', 'empresa_id'])->on('productos_crediticios')->restrictOnDelete();
            $table->foreign('reemplazada_por_id')->references('id')->on('cuentas_deposito_clientes')->restrictOnDelete();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE cuentas_deposito_clientes ADD CONSTRAINT cuentas_deposito_alcance_chk CHECK (
                (alcance = 'empresa'           AND region_id IS NULL     AND sucursal_id IS NULL     AND producto_id IS NULL) OR
                (alcance = 'region'            AND region_id IS NOT NULL AND sucursal_id IS NULL     AND producto_id IS NULL) OR
                (alcance = 'producto'          AND region_id IS NULL     AND sucursal_id IS NULL     AND producto_id IS NOT NULL) OR
                (alcance = 'sucursal'          AND region_id IS NULL     AND sucursal_id IS NOT NULL AND producto_id IS NULL) OR
                (alcance = 'producto_sucursal' AND region_id IS NULL     AND sucursal_id IS NOT NULL AND producto_id IS NOT NULL)
            )
        SQL);
        DB::statement('ALTER TABLE cuentas_deposito_clientes ADD CONSTRAINT cuentas_deposito_vigencia_chk CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)');
        // Una sola configuración abierta por ámbito: la nueva versión cierra la anterior.
        DB::statement('CREATE UNIQUE INDEX cuentas_deposito_abierta_unica ON cuentas_deposito_clientes (empresa_id, clave_alcance) WHERE vigente_hasta IS NULL');
        // Historial: solo se permite cerrar (vigente_hasta / cerrada_por / motivo / reemplazo), nunca editar ni borrar.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION tesoreria_cuentas_deposito_proteger() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'cuentas_deposito_clientes es histórico: no se permite borrar (id %)', OLD.id;
                END IF;
                -- Cerrada: solo se admite registrar (una vez) qué versión la reemplazó.
                IF OLD.vigente_hasta IS NOT NULL AND NOT (
                    OLD.reemplazada_por_id IS NULL AND NEW.reemplazada_por_id IS NOT NULL
                    AND (NEW.vigente_hasta, NEW.cerrada_por, NEW.motivo_cierre) IS NOT DISTINCT FROM (OLD.vigente_hasta, OLD.cerrada_por, OLD.motivo_cierre)
                ) THEN
                    RAISE EXCEPTION 'La configuración de cuenta de depósito % ya está cerrada', OLD.id;
                END IF;
                IF (NEW.empresa_id, NEW.cuenta_bancaria_id, NEW.alcance, NEW.region_id, NEW.sucursal_id, NEW.producto_id,
                    NEW.clave_alcance, NEW.vigente_desde, NEW.beneficiario, NEW.instrucciones, NEW.convenio, NEW.creado_por, NEW.uuid)
                   IS DISTINCT FROM
                   (OLD.empresa_id, OLD.cuenta_bancaria_id, OLD.alcance, OLD.region_id, OLD.sucursal_id, OLD.producto_id,
                    OLD.clave_alcance, OLD.vigente_desde, OLD.beneficiario, OLD.instrucciones, OLD.convenio, OLD.creado_por, OLD.uuid) THEN
                    RAISE EXCEPTION 'Solo se permite cerrar una configuración de cuenta de depósito; cree una nueva versión';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER cuentas_deposito_clientes_proteger BEFORE UPDATE OR DELETE ON cuentas_deposito_clientes
                FOR EACH ROW EXECUTE FUNCTION tesoreria_cuentas_deposito_proteger();
        SQL);

        Schema::create('referencias_pago', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('referenciable_tipo', 40)->comment('credito (Créditos), u otro agregado que reciba depósitos');
            $table->unsignedBigInteger('referenciable_id');
            $table->uuid('referenciable_uuid')->nullable();
            $table->string('referencia', 24);
            $table->string('algoritmo', 20)->default('mod97_10')->comment('ISO 7064 MOD 97-10, 2 dígitos verificadores');
            $table->boolean('vigente')->default(true);
            $table->timestampTz('revocada_en')->nullable();
            $table->foreignId('generada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['empresa_id', 'referencia']);
            $table->index(['empresa_id', 'referenciable_tipo', 'referenciable_id']);
        });
        DB::statement("ALTER TABLE referencias_pago ADD CONSTRAINT referencias_pago_formato_chk CHECK (referencia ~ '^[0-9]{8,24}$')");
        DB::statement('ALTER TABLE referencias_pago ADD CONSTRAINT referencias_pago_vigencia_chk CHECK (vigente = (revocada_en IS NULL))');
        DB::statement('CREATE UNIQUE INDEX referencias_pago_vigente_unica ON referencias_pago (empresa_id, referenciable_tipo, referenciable_id) WHERE vigente');
    }

    public function down(): void
    {
        Schema::dropIfExists('referencias_pago');
        Schema::dropIfExists('cuentas_deposito_clientes');
        DB::statement('DROP FUNCTION IF EXISTS tesoreria_cuentas_deposito_proteger()');
        Schema::dropIfExists('cuentas_bancarias');
        Schema::dropIfExists('bancos');
        Schema::dropIfExists('configuraciones_tesoreria');
    }
};
