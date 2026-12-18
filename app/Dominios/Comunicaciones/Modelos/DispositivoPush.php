<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Modelos;

use App\Dominios\Comunicaciones\Enums\AppMovil;
use App\Dominios\Comunicaciones\Enums\PlataformaPush;
use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Token FCM de un usuario en una app. El token se guarda cifrado; la unicidad usa su HMAC.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $usuario_id
 * @property int|null $dispositivo_id
 * @property string $token_cifrado
 * @property string $token_hash
 * @property PlataformaPush $plataforma
 * @property AppMovil $app
 * @property string|null $identificador_dispositivo
 * @property string|null $version_app
 * @property bool $activo
 * @property CarbonImmutable $ultima_actualizacion
 * @property CarbonImmutable|null $desactivado_en
 * @property string|null $motivo_desactivacion
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class DispositivoPush extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'dispositivos_push';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['token_cifrado', 'token_hash'];

    protected function casts(): array
    {
        return [
            'token_cifrado' => 'encrypted',
            'plataforma' => PlataformaPush::class,
            'app' => AppMovil::class,
            'activo' => 'boolean',
            'ultima_actualizacion' => 'datetime',
            'desactivado_en' => 'datetime',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash_hmac('sha256', 'fcm|'.trim($token), (string) config('app.key'));
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }
}
