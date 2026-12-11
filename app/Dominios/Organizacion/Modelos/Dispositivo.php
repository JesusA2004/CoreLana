<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Modelos;

use App\Dominios\Organizacion\Enums\EstadoDispositivo;
use App\Dominios\Organizacion\Enums\PlataformaDispositivo;
use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dispositivo (app móvil / terminal) autorizado en una empresa.
 * El identificador del equipo NUNCA se guarda en claro: solo su HMAC.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $identificador_hash
 * @property PlataformaDispositivo $plataforma
 * @property string|null $nombre
 * @property string|null $modelo
 * @property string|null $version_app
 * @property int|null $usuario_id
 * @property EstadoDispositivo $estado
 * @property CarbonImmutable|null $ultima_conexion_en
 * @property CarbonImmutable|null $revocado_en
 * @property int|null $revocado_por
 * @property string|null $motivo_revocacion
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $usuario
 */
class Dispositivo extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'dispositivos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['identificador_hash'];

    protected function casts(): array
    {
        return [
            'plataforma' => PlataformaDispositivo::class,
            'estado' => EstadoDispositivo::class,
            'ultima_conexion_en' => 'datetime',
            'revocado_en' => 'datetime',
        ];
    }

    public static function hashIdentificador(string $identificador): string
    {
        return hash_hmac('sha256', trim($identificador), (string) config('app.key'));
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
