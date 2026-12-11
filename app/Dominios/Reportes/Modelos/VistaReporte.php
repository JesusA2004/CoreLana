<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/**
 * Diseño personalizado de un reporte (compartido si usuario_id es NULL, privado en otro caso).
 * `configuracion` se valida contra el catálogo de columnas de la definición (ValidadorDiseno).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $tipo_reporte
 * @property string $nombre
 * @property string|null $descripcion
 * @property int|null $usuario_id
 * @property array<string, mixed> $configuracion
 * @property bool $activa
 * @property int|null $creada_por
 * @property int|null $actualizada_por
 */
class VistaReporte extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'vistas_reporte';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'usuario_id' => 'integer',
            'configuracion' => 'array',
            'activa' => 'boolean',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'uuid' => $this->uuid, 'tipo_reporte' => $this->tipo_reporte, 'nombre' => $this->nombre,
            'descripcion' => $this->descripcion, 'compartida' => $this->usuario_id === null,
            'configuracion' => $this->configuracion, 'activa' => $this->activa,
        ];
    }
}
