<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Modelos;

use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Domicilio;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Parada planeada de una ruta (orden + ventana horaria), con referencia a cliente/domicilio.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $ruta_id
 * @property int $orden
 * @property string|null $nombre
 * @property int|null $cliente_id
 * @property int|null $domicilio_id
 * @property string|null $ventana_inicio
 * @property string|null $ventana_fin
 * @property list<int>|null $dias_semana
 * @property string|null $notas
 * @property-read Cliente|null $cliente
 * @property-read Domicilio|null $domicilio
 */
class PuntoRuta extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'puntos_ruta';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['orden' => 'integer', 'dias_semana' => 'array'];
    }

    /** @return BelongsTo<Cliente, $this> */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /** @return BelongsTo<Domicilio, $this> */
    public function domicilio(): BelongsTo
    {
        return $this->belongsTo(Domicilio::class);
    }
}
