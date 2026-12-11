<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Acciones;

use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Instala (idempotente) en la empresa en contexto las reglas de contabilización de los eventos
 * PROPIOS de Caja que la plantilla base de Contabilidad no trae. Usa los modelos públicos de
 * Contabilidad (reglas_contabilizacion / lineas_reglas_contabilizacion); no modifica la plantilla.
 *
 * ⚠ PLANTILLA (es_plantilla = true): el contador debe validar cuentas y tipos de póliza.
 * `caja.diferencia` ya existe en la plantilla base (InstalarCatalogoBase).
 *
 * Variables de cuenta aportadas por el evento: `@caja` (cuenta de efectivo de la caja),
 * `@contrapartida` (indicada en la operación), `@caja_origen` / `@caja_destino`.
 */
final class InstalarReglasContablesCaja
{
    /**
     * evento => [tipo póliza, descripción, concepto, [cargo, rol tercero cargo], [abono, rol tercero abono]].
     *
     * @var array<string, array{0: TipoPoliza, 1: string, 2: string, 3: array{0: string, 1: string|null}, 4: array{0: string, 1: string|null}}>
     */
    public const REGLAS = [
        'caja.ingreso_otro' => [TipoPoliza::Ingreso, 'Otro ingreso en caja', 'importe', ['caja', 'caja'], ['contrapartida', null]],
        'caja.egreso_autorizado' => [TipoPoliza::Egreso, 'Egreso / retiro autorizado de caja', 'importe', ['contrapartida', null], ['caja', 'caja']],
        'caja.deposito_bancario' => [TipoPoliza::Diario, 'Depósito bancario desde caja', 'importe', ['contrapartida', 'cuenta_bancaria'], ['caja', 'caja']],
        'caja.transferencia' => [TipoPoliza::Diario, 'Transferencia de efectivo entre cajas', 'efectivo', ['caja_destino', 'caja_destino'], ['caja_origen', 'caja_origen']],
        'caja.entrega_efectivo' => [TipoPoliza::Diario, 'Entrega de efectivo de cierre a bóveda (resguardo)', 'efectivo', ['boveda', 'boveda'], ['caja', 'caja']],
    ];

    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @return list<string> eventos instalados en esta llamada
     */
    public function ejecutar(string $vigenteDesde = '2000-01-01'): array
    {
        return DB::transaction(function () use ($vigenteDesde) {
            $instalados = [];
            foreach (self::REGLAS as $evento => [$tipo, $descripcion, $concepto, $cargo, $abono]) {
                $existe = ReglaContabilizacion::query()
                    ->where('evento', $evento)
                    ->whereNull('producto_id')
                    ->whereNull('version_producto_id')
                    ->lockForUpdate()
                    ->exists();
                if ($existe) {
                    continue;
                }

                $regla = ReglaContabilizacion::query()->create([
                    'evento' => $evento,
                    'tipo_poliza' => $tipo,
                    'descripcion' => $descripcion.' (plantilla Caja)',
                    'vigente_desde' => $vigenteDesde,
                    'activa' => true,
                    'es_plantilla' => true,
                ]);

                LineaReglaContabilizacion::query()->create([
                    'regla_id' => $regla->id,
                    'concepto' => $concepto,
                    'cuenta_cargo_id' => null,
                    'variable_cargo' => $cargo[0],
                    'tercero_cargo' => $cargo[1],
                    'cuenta_abono_id' => null,
                    'variable_abono' => $abono[0],
                    'tercero_abono' => $abono[1],
                    'orden' => 0,
                ]);
                $instalados[] = $evento;
            }

            if ($instalados !== []) {
                $this->auditoria->registrar('caja.reglas_contables.instalar', null, null, ['eventos' => $instalados, 'plantilla' => true]);
            }

            return $instalados;
        });
    }
}
