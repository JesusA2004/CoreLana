<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Acciones;

use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Instala (idempotente) en la empresa en contexto las reglas de contabilización de Gastos usando
 * los modelos públicos de Contabilidad (no modifica la plantilla base de Contabilidad).
 *
 * ⚠ PLANTILLA (es_plantilla = true): el contador debe validar cuentas y tipos de póliza.
 *
 * Variables de cuenta aportadas por el evento (ContabilizadorGastos):
 *  - @cuenta_gasto     cuenta de la categoría (5.3.01 en la plantilla)
 *  - @iva_acreditable  configuración `gastos.cuenta_iva_acreditable` (1.5.03)
 *  - @acreedor         cuenta puente `gastos.cuenta_acreedor` (2.3.05 Otros acreedores diversos)
 *  - @banco            cuenta contable de la cuenta bancaria (1.1.02…; requiere auxiliar cuenta_bancaria)
 *
 * El pago en efectivo lo contabiliza Caja (`caja.egreso_autorizado`: cargo @contrapartida = acreedor,
 * abono caja), así no hay doble póliza: reconocimiento (gasto+IVA / acreedor) + salida (acreedor / caja|banco).
 */
final class InstalarReglasContablesGastos
{
    public const EVENTO_RECONOCIDO = 'gastos.gasto_reconocido';

    public const EVENTO_PAGO_BANCO = 'gastos.gasto_pagado_banco';

    /**
     * evento => [tipo póliza, descripción, [concepto => [cargo, rol cargo, abono, rol abono]]].
     *
     * @var array<string, array{0: TipoPoliza, 1: string, 2: array<string, array{0: string, 1: string|null, 2: string, 3: string|null}>}>
     */
    public const REGLAS = [
        self::EVENTO_RECONOCIDO => [TipoPoliza::Diario, 'Reconocimiento de gasto operativo', [
            'subtotal' => ['cuenta_gasto', null, 'acreedor', null],
            'iva' => ['iva_acreditable', null, 'acreedor', null],
        ]],
        self::EVENTO_PAGO_BANCO => [TipoPoliza::Egreso, 'Pago bancario de gasto', [
            'importe' => ['acreedor', null, 'banco', 'cuenta_bancaria'],
        ]],
    ];

    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @return list<string> eventos instalados en esta llamada
     */
    public function ejecutar(string $vigenteDesde = '2000-01-01'): array
    {
        return DB::transaction(function () use ($vigenteDesde) {
            $instalados = [];
            foreach (self::REGLAS as $evento => [$tipo, $descripcion, $lineas]) {
                $existe = ReglaContabilizacion::query()->where('evento', $evento)
                    ->whereNull('producto_id')->whereNull('version_producto_id')
                    ->lockForUpdate()->exists();
                if ($existe) {
                    continue;
                }

                $regla = ReglaContabilizacion::query()->create([
                    'evento' => $evento,
                    'tipo_poliza' => $tipo,
                    'descripcion' => $descripcion.' (plantilla Gastos)',
                    'vigente_desde' => $vigenteDesde,
                    'activa' => true,
                    'es_plantilla' => true,
                ]);

                $orden = 0;
                foreach ($lineas as $concepto => [$cargo, $rolCargo, $abono, $rolAbono]) {
                    LineaReglaContabilizacion::query()->create([
                        'regla_id' => $regla->id,
                        'concepto' => $concepto,
                        'cuenta_cargo_id' => null,
                        'variable_cargo' => $cargo,
                        'tercero_cargo' => $rolCargo,
                        'cuenta_abono_id' => null,
                        'variable_abono' => $abono,
                        'tercero_abono' => $rolAbono,
                        'orden' => $orden++,
                    ]);
                }
                $instalados[] = $evento;
            }

            if ($instalados !== []) {
                $this->auditoria->registrar('gastos.reglas_contables.instalar', null, null, ['eventos' => $instalados, 'plantilla' => true]);
            }

            return $instalados;
        });
    }
}
