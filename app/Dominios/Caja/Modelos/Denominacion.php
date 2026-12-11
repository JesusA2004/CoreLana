<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\TipoDenominacion;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;

/**
 * Denominación de billete o moneda por moneda (catálogo por empresa).
 *
 * @property int $id
 * @property int $empresa_id
 * @property string $moneda
 * @property TipoDenominacion $tipo
 * @property BigDecimal $valor
 * @property bool $activa
 * @property int $orden
 */
class Denominacion extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'denominaciones';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoDenominacion::class,
            'valor' => CastDecimal::class.':2',
            'activa' => 'boolean',
            'orden' => 'integer',
        ];
    }

    /** Clave pública estable de la denominación: "billete:500.00". */
    public function clave(): string
    {
        return $this->tipo->value.':'.$this->valor;
    }
}
