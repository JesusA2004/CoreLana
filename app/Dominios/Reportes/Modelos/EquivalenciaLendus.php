<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Equivalencia de catálogo CoreLana → texto Lendus (C.2: vocabulario en MAYÚSCULAS de Lendus).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $catalogo
 * @property string $valor_corelana
 * @property string $valor_lendus
 * @property bool $activa
 * @property int|null $actualizada_por
 */
class EquivalenciaLendus extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const CATALOGOS = [
        'estado_credito', 'subestado_credito', 'producto', 'sucursal', 'oficina', 'clase_transaccion', 'operacion', 'concepto',
        'frecuencia', 'origen_credito', 'tipo_credito', 'tipo_cliente', 'estado_pago', 'estado_gasto', 'medio_desembolso', 'puesto',
    ];

    protected $table = 'equivalencias_lendus';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'uuid' => $this->uuid, 'catalogo' => $this->catalogo, 'valor_corelana' => $this->valor_corelana,
            'valor_lendus' => $this->valor_lendus, 'activa' => $this->activa,
        ];
    }
}
