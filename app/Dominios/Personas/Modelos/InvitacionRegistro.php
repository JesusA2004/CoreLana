<?php

namespace App\Dominios\Personas\Modelos;

use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Invitación QR de registro en la app del cliente. Solo se guarda el SHA-256 del token.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $persona_id
 * @property int $cliente_id
 * @property string $token_hash
 * @property string $codigo_corto
 * @property int|null $emitido_por
 * @property Carbon $expira_en
 * @property Carbon|null $usado_en
 * @property int|null $usuario_creado_id
 * @property Carbon|null $revocado_en
 * @property int $intentos_fallidos
 * @property array<string, mixed>|null $dispositivo
 */
class InvitacionRegistro extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'invitaciones_registro';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expira_en' => 'datetime',
            'usado_en' => 'datetime',
            'revocado_en' => 'datetime',
            'intentos_fallidos' => 'integer',
            'dispositivo' => 'array',
        ];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public function estado(): string
    {
        return match (true) {
            $this->usado_en !== null => 'usada',
            $this->revocado_en !== null => 'revocada',
            $this->intentos_fallidos >= (int) config('personas.invitaciones.max_intentos_fallidos') => 'bloqueada',
            $this->expira_en->isPast() => 'expirada',
            default => 'vigente',
        };
    }

    /** @return BelongsTo<Cliente, $this> */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }
}
