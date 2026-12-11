<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Modelos;

use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Enums\PrioridadNotificacion;
use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Notificación lógica a un destinatario (una por evento de negocio y destinatario).
 * Si se pidió el canal in_app aparece en la bandeja del usuario.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $usuario_id
 * @property int|null $persona_id
 * @property CategoriaNotificacion $categoria
 * @property PrioridadNotificacion $prioridad
 * @property string $titulo
 * @property string $cuerpo
 * @property array<string, mixed>|null $datos
 * @property string|null $plantilla_clave
 * @property bool $visible_en_bandeja
 * @property CarbonImmutable|null $leida_en
 * @property string $clave_idempotencia
 * @property string|null $origen
 * @property int|null $programacion_id
 * @property CarbonImmutable $fecha_local
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Notificacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'notificaciones';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'categoria' => CategoriaNotificacion::class,
            'prioridad' => PrioridadNotificacion::class,
            'datos' => 'array',
            'visible_en_bandeja' => 'boolean',
            'leida_en' => 'datetime',
            'fecha_local' => 'date',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /** @return HasMany<EnvioNotificacion, $this> */
    public function envios(): HasMany
    {
        return $this->hasMany(EnvioNotificacion::class, 'notificacion_id');
    }
}
