<?php

namespace App\Models;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Seguridad\Modelos\AsignacionOrganizacional;
use App\Nucleo\Identificadores\TieneUuidPublico;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Contracts\HasAbilities;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Traits\HasRoles;

/**
 * Usuario de la plataforma. Puede pertenecer a varias empresas mediante
 * asignaciones_organizacionales; sus roles spatie son por empresa (teams).
 *
 * `es_superadministrador` NO es asignable masivamente: solo por comando/consola auditada.
 *
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property bool $es_superadministrador
 * @property Carbon|null $bloqueado_en
 * @property string|null $motivo_bloqueo
 * @property Carbon|null $ultimo_acceso_en
 * @property int|null $persona_id
 * @property int|null $empresa_id
 * @property string $tipo_usuario
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasApiTokens<HasAbilities> El token actual puede ser personal (API) o transitorio (sesión SPA). */
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, TieneUuidPublico;

    /** Los permisos se registran y evalúan con el guard web también para tokens Sanctum. */
    protected string $guard_name = 'web';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'es_superadministrador' => 'boolean',
            'bloqueado_en' => 'datetime',
            'ultimo_acceso_en' => 'datetime',
        ];
    }

    public function esSuperadministrador(): bool
    {
        return (bool) $this->atributoSeguridad('es_superadministrador');
    }

    public function estaBloqueado(): bool
    {
        return $this->atributoSeguridad('bloqueado_en') !== null;
    }

    /**
     * Lee una bandera de seguridad; si el modelo no la trae cargada (p. ej. recién creado
     * con valores por defecto de la BD) se consulta la base en lugar de suponer un valor.
     */
    private function atributoSeguridad(string $columna): mixed
    {
        $atributos = $this->getAttributes();

        if (array_key_exists($columna, $atributos)) {
            return $atributos[$columna];
        }

        return $this->exists ? DB::table('users')->where('id', $this->getKey())->value($columna) : null;
    }

    /**
     * @return HasMany<AsignacionOrganizacional, $this>
     */
    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionOrganizacional::class, 'usuario_id');
    }

    /**
     * Tokens Sanctum persistidos del usuario (tipado concreto; `tokens()` queda para Sanctum).
     *
     * @return MorphMany<PersonalAccessToken, $this>
     */
    public function tokensPersonales(): MorphMany
    {
        return $this->morphMany(PersonalAccessToken::class, 'tokenable');
    }

    /**
     * @return HasMany<Dispositivo, $this>
     */
    public function dispositivos(): HasMany
    {
        return $this->hasMany(Dispositivo::class, 'usuario_id');
    }
}
