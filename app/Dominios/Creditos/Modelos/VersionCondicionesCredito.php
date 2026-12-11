<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Versión INMUTABLE de las condiciones financieras del crédito (incluye la regla de tasa aplicada).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $credito_id
 * @property int $numero
 * @property string $motivo
 * @property CarbonImmutable $fecha_inicio
 * @property BigDecimal $monto_principal
 * @property BigDecimal $saldo_capital_inicial
 * @property BigDecimal $tasa_anual
 * @property BigDecimal $tasa_moratoria_anual
 * @property string $regla_tasa_id
 * @property string $regla_tasa_descripcion
 * @property Frecuencia $frecuencia
 * @property int $numero_cuotas
 * @property BigDecimal $plazo_meses
 * @property string $metodo_amortizacion
 * @property string $convencion_dias
 * @property string $base_moratorio
 * @property BigDecimal $iva_tasa
 * @property bool $iva_sobre_interes
 * @property bool $iva_sobre_moratorios
 * @property BigDecimal|null $cuota
 * @property BigDecimal $cuota_cargos_calendario
 * @property BigDecimal|null $cuota_total
 * @property BigDecimal|null $cuota_nivelada
 * @property BigDecimal|null $capital_por_periodo
 * @property int|null $creado_por
 * @property CarbonImmutable|null $created_at
 */
class VersionCondicionesCredito extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const UPDATED_AT = null;

    protected $table = 'versiones_condiciones_credito';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';
        $doce = CastDecimal::class.':12';

        return [
            'fecha_inicio' => 'date', 'frecuencia' => Frecuencia::class,
            'monto_principal' => $dos, 'saldo_capital_inicial' => $dos, 'cuota' => $dos, 'cuota_cargos_calendario' => $dos,
            'cuota_total' => $dos, 'cuota_nivelada' => $dos, 'capital_por_periodo' => $dos,
            'tasa_anual' => $doce, 'tasa_moratoria_anual' => $doce, 'iva_tasa' => $doce,
            'plazo_meses' => CastDecimal::class.':4',
            'numero' => 'integer', 'numero_cuotas' => 'integer',
            'iva_sobre_interes' => 'boolean', 'iva_sobre_moratorios' => 'boolean',
        ];
    }
}
