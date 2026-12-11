<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Acciones;

use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Dominios\Fondeo\Excepciones\ErrorFondeo;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Instala (idempotente) en la empresa en contexto las reglas de contabilización de los eventos de
 * Fondeo, que la plantilla base de Contabilidad no trae. Usa los modelos públicos de Contabilidad
 * (reglas_contabilizacion / lineas_reglas_contabilizacion) sin modificar la plantilla base.
 *
 * ⚠ PLANTILLA (es_plantilla = true): el contador debe validar cuentas y tipos de póliza.
 * Requiere el catálogo vigente con 2.1.01 (Préstamos de fondeo) y 5.4.01 (Intereses por préstamos
 * de fondeo), presentes en InstalarCatalogoBase.
 *
 * Variables aportadas por el evento: @banco (cuenta contable del banco donde se recibe / desde donde se
 * paga). Terceros: `fuente_fondeo` (auxiliar del pasivo 2.1.01) y `banco` (cuenta bancaria; si no se
 * informa, el motor usa `principal` = la fuente).
 *
 * Interés: el devengado se reconoce como pasivo en 2.1.01 (`fondeo.interes_pasivo_devengado`); al
 * pagar, la parte ya devengada cancela ese pasivo (`interes_devengado`) y el excedente va directo a gasto
 * (`interes`). Así nunca se duplica el gasto financiero.
 */
final class InstalarReglasFondeo
{
    public const PASIVO = '2.1.01';

    public const GASTO_INTERES = '5.4.01';

    /**
     * evento => [tipo póliza, descripción, [concepto => [cargo, abono, tercero cargo, tercero abono]]].
     * Cuentas que empiezan con @ son variables del evento.
     *
     * @var array<string, array{0: TipoPoliza, 1: string, 2: array<string, array{0: string, 1: string, 2: string|null, 3: string|null}>}>
     */
    public const REGLAS = [
        'fondeo.disposicion' => [TipoPoliza::Ingreso, 'Disposición de línea de fondeo', [
            'capital' => ['@banco', self::PASIVO, null, 'fuente_fondeo'],
            'comision' => [self::GASTO_INTERES, '@banco', null, null],
        ]],
        'fondeo.pago_pasivo' => [TipoPoliza::Egreso, 'Pago de pasivo de fondeo', [
            'capital' => [self::PASIVO, '@banco', 'fuente_fondeo', null],
            'interes_devengado' => [self::PASIVO, '@banco', 'fuente_fondeo', null],
            'interes' => [self::GASTO_INTERES, '@banco', null, null],
            'comision' => [self::GASTO_INTERES, '@banco', null, null],
        ]],
        'fondeo.interes_pasivo_devengado' => [TipoPoliza::Diario, 'Devengo de intereses de pasivo de fondeo', [
            'interes' => [self::GASTO_INTERES, self::PASIVO, null, 'fuente_fondeo'],
        ]],
    ];

    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @return list<string> eventos instalados en esta llamada
     */
    public function ejecutar(string $vigenteDesde = '2000-01-01'): array
    {
        return DB::transaction(function () use ($vigenteDesde) {
            $catalogo = CatalogoContable::query()->where('vigente', true)->first()
                ?? throw new ErrorFondeo('sin_catalogo_contable', 'La empresa no tiene catálogo contable vigente; instálelo antes de las reglas de fondeo.');

            $instalados = [];
            foreach (self::REGLAS as $evento => [$tipo, $descripcion, $lineas]) {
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
                    'descripcion' => $descripcion.' (plantilla Fondeo)',
                    'vigente_desde' => $vigenteDesde,
                    'activa' => true,
                    'es_plantilla' => true,
                ]);

                $orden = 0;
                foreach ($lineas as $concepto => [$cargo, $abono, $terceroCargo, $terceroAbono]) {
                    LineaReglaContabilizacion::query()->create([
                        'regla_id' => $regla->id,
                        'concepto' => $concepto,
                        'cuenta_cargo_id' => self::cuenta($cargo, $catalogo->id),
                        'variable_cargo' => str_starts_with($cargo, '@') ? substr($cargo, 1) : null,
                        'tercero_cargo' => $terceroCargo,
                        'cuenta_abono_id' => self::cuenta($abono, $catalogo->id),
                        'variable_abono' => str_starts_with($abono, '@') ? substr($abono, 1) : null,
                        'tercero_abono' => $terceroAbono,
                        'orden' => $orden++,
                    ]);
                }
                $instalados[] = $evento;
            }

            if ($instalados !== []) {
                $this->auditoria->registrar('fondeo.reglas_contables.instalar', null, null, ['eventos' => $instalados, 'plantilla' => true]);
            }

            return $instalados;
        });
    }

    private static function cuenta(string $codigo, int $catalogoId): ?int
    {
        if (str_starts_with($codigo, '@')) {
            return null;
        }

        $id = CuentaContable::query()->where('catalogo_id', $catalogoId)->where('codigo', $codigo)->value('id');
        if ($id === null) {
            throw new ErrorFondeo('cuenta_contable_faltante', "El catálogo vigente no tiene la cuenta {$codigo} requerida por las reglas de fondeo.", ['cuenta' => $codigo]);
        }

        return (int) $id;
    }
}
