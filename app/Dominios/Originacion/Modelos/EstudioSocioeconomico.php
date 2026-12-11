<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Estudio socioeconómico (datos declarados, 1:1 con la solicitud).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_credito_id
 * @property BigDecimal $ingreso_principal_mensual
 * @property BigDecimal $otros_ingresos_mensuales
 * @property BigDecimal $gastos_familiares_mensuales
 * @property BigDecimal $renta_vivienda_mensual
 * @property BigDecimal $pagos_deudas_mensuales
 * @property BigDecimal $otros_egresos_mensuales
 * @property string $fuente_ingresos
 * @property string|null $ocupacion
 * @property string|null $giro_negocio
 * @property int|null $antiguedad_negocio_meses
 * @property int|null $antiguedad_empleo_meses
 * @property string|null $tipo_vivienda
 * @property int|null $anios_residencia
 * @property int|null $dependientes_economicos
 * @property string|null $escolaridad
 * @property string|null $observaciones
 * @property int|null $registrado_por
 */
class EstudioSocioeconomico extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const MONTOS = ['ingreso_principal_mensual', 'otros_ingresos_mensuales', 'gastos_familiares_mensuales',
        'renta_vivienda_mensual', 'pagos_deudas_mensuales', 'otros_egresos_mensuales'];

    public const CAMPOS = [...self::MONTOS, 'fuente_ingresos', 'ocupacion', 'giro_negocio', 'antiguedad_negocio_meses',
        'antiguedad_empleo_meses', 'tipo_vivienda', 'anios_residencia', 'dependientes_economicos', 'escolaridad', 'observaciones'];

    protected $table = 'estudios_socioeconomicos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        $casts = [
            'antiguedad_negocio_meses' => 'integer',
            'antiguedad_empleo_meses' => 'integer',
            'anios_residencia' => 'integer',
            'dependientes_economicos' => 'integer',
        ];
        foreach (self::MONTOS as $m) {
            $casts[$m] = CastDecimal::class.':2';
        }

        return $casts;
    }
}
