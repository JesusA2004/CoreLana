<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Modelos;

use App\Dominios\Riesgos\Enums\EstadoAlerta;
use App\Dominios\Riesgos\Enums\SeveridadAlerta;
use App\Dominios\Riesgos\Enums\TipoAlertaRiesgo;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Alerta temprana de riesgo generada por corelana:riesgos:alertas.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property TipoAlertaRiesgo $tipo
 * @property SeveridadAlerta $severidad
 * @property int|null $persona_id
 * @property string $huella
 * @property string $descripcion
 * @property array<string, mixed>|null $datos
 * @property EstadoAlerta $estado
 * @property CarbonInterface $detectada_en
 * @property CarbonInterface|null $atendida_en
 * @property int|null $atendida_por
 * @property string|null $comentario_atencion
 */
class AlertaRiesgo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'alertas_riesgo';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'tipo' => TipoAlertaRiesgo::class,
            'severidad' => SeveridadAlerta::class,
            'estado' => EstadoAlerta::class,
            'datos' => 'array',
            'detectada_en' => 'datetime',
            'atendida_en' => 'datetime',
        ];
    }
}
