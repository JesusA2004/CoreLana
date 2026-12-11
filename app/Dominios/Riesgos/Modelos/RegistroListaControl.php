<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Modelos;

use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro de una lista de control. CURP/RFC solo como hash HMAC por empresa.
 *
 * @property int $id
 * @property int $empresa_id
 * @property int $lista_control_id
 * @property string $nombre
 * @property string $nombre_normalizado
 * @property CarbonInterface|null $fecha_nacimiento
 * @property string|null $curp_hash
 * @property string|null $rfc_hash
 * @property string|null $referencia_externa
 * @property array<string, mixed>|null $datos
 * @property-read ListaControl $lista
 */
class RegistroListaControl extends Model
{
    use PerteneceAEmpresa;

    public const UPDATED_AT = null;

    protected $table = 'registros_lista_control';

    protected $guarded = ['id', 'empresa_id'];

    protected $hidden = ['curp_hash', 'rfc_hash'];

    protected function casts(): array
    {
        return ['fecha_nacimiento' => 'date', 'datos' => 'array'];
    }

    /** @return BelongsTo<ListaControl, $this> */
    public function lista(): BelongsTo
    {
        return $this->belongsTo(ListaControl::class, 'lista_control_id');
    }
}
