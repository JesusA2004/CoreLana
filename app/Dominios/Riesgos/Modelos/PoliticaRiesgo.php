<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Modelos;

use App\Dominios\Riesgos\Enums\EstadoPolitica;
use App\Dominios\Riesgos\Enums\ResultadoRiesgo;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Versión de una política de riesgo (empresa, clave, versión). Solo una versión publicada por clave.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $clave
 * @property int $version
 * @property string $nombre
 * @property string|null $descripcion
 * @property int|null $producto_crediticio_id
 * @property EstadoPolitica $estado
 * @property ResultadoRiesgo $resultado_dato_faltante
 * @property CarbonInterface|null $publicada_en
 * @property int|null $publicada_por
 * @property CarbonInterface|null $retirada_en
 * @property int|null $creado_por
 * @property-read Collection<int, ReglaPoliticaRiesgo> $reglas
 */
class PoliticaRiesgo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'politicas_riesgo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoPolitica::class,
            'resultado_dato_faltante' => ResultadoRiesgo::class,
            'publicada_en' => 'datetime',
            'retirada_en' => 'datetime',
        ];
    }

    /** @return HasMany<ReglaPoliticaRiesgo, $this> */
    public function reglas(): HasMany
    {
        return $this->hasMany(ReglaPoliticaRiesgo::class)->orderBy('orden')->orderBy('id');
    }
}
