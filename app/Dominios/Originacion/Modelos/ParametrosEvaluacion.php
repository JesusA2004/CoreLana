<?php

namespace App\Dominios\Originacion\Modelos;

use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Parámetros de la fórmula de capacidad de pago (producto NULL = general de la empresa).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $producto_crediticio_id
 * @property BigDecimal $ratio_maximo_cuota_ingreso
 * @property bool $incluir_deudas_en_egresos
 * @property int $puntaje_minimo_sugerir_aprobar
 * @property BigDecimal $distancia_maxima_visita_metros
 * @property int|null $actualizado_por
 */
class ParametrosEvaluacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    /** Valores por defecto (documentados) si la empresa no configuró parámetros. */
    public const RATIO_MAXIMO_POR_DEFECTO = '0.40';

    public const DISTANCIA_MAXIMA_POR_DEFECTO = '500.00';

    protected $table = 'parametros_evaluacion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'ratio_maximo_cuota_ingreso' => CastDecimal::class.':12',
            'incluir_deudas_en_egresos' => 'boolean',
            'puntaje_minimo_sugerir_aprobar' => 'integer',
            'distancia_maxima_visita_metros' => CastDecimal::class.':2',
        ];
    }

    /**
     * Parámetros del producto, o los generales de la empresa, o null (usar valores por defecto).
     */
    public static function aplicables(int $productoId): ?self
    {
        /** @var self|null */
        return self::query()
            ->where(fn ($q) => $q->where('producto_crediticio_id', $productoId)->orWhereNull('producto_crediticio_id'))
            ->orderByRaw('producto_crediticio_id IS NULL')
            ->first();
    }
}
