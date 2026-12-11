<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Modelos;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Models\User;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Operación capturada en el dispositivo. La carga es inmutable (trigger); solo cambian las columnas de estado.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $dispositivo_id
 * @property int $usuario_id
 * @property int|null $sucursal_id
 * @property string $uuid_cliente
 * @property string $tipo
 * @property array<string, mixed> $carga
 * @property string $hash_carga
 * @property int|null $secuencia
 * @property string|null $agrupador
 * @property string|null $lote_uuid
 * @property CarbonImmutable $capturado_en
 * @property CarbonImmutable $recibido_en
 * @property int|null $desfase_reloj_segundos
 * @property EstadoOperacionOffline $estado
 * @property list<array{codigo: string, mensaje: string}> $observaciones
 * @property array<string, string> $referencias
 * @property int $intentos
 * @property string|null $ultimo_error
 * @property CarbonImmutable|null $aplicado_en
 * @property int|null $resuelto_por
 * @property CarbonImmutable|null $resuelto_en
 * @property string|null $motivo_resolucion
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $usuario
 * @property-read Dispositivo $dispositivo
 */
class OperacionOffline extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'operaciones_offline';

    protected $guarded = ['id', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'carga' => 'array',
            'estado' => EstadoOperacionOffline::class,
            'observaciones' => 'array',
            'referencias' => 'array',
            'capturado_en' => 'datetime',
            'recibido_en' => 'datetime',
            'aplicado_en' => 'datetime',
            'resuelto_en' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /**
     * @return BelongsTo<Dispositivo, $this>
     */
    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    /**
     * @return HasMany<IntentoOperacionOffline, $this>
     */
    public function intentosRegistrados(): HasMany
    {
        return $this->hasMany(IntentoOperacionOffline::class, 'operacion_offline_id');
    }

    /**
     * Hora de captura ajustada con el desfase de reloj conocido del dispositivo (servidor − dispositivo).
     */
    public function capturadoEnCorregido(): CarbonImmutable
    {
        return $this->capturado_en->addSeconds($this->desfase_reloj_segundos ?? 0);
    }

    /**
     * Operaciones anteriores del mismo agrupador (por secuencia o, sin secuencia, por hora de captura) que todavía
     * no se aplicaron (recibida o en_revision). Para manejadores que dependen del orden (p. ej. pagos de un crédito).
     *
     * @return Collection<int, OperacionOffline>
     */
    public function predecesorasSinAplicar(): Collection
    {
        if ($this->agrupador === null) {
            return new Collection;
        }

        return self::query()
            ->where('agrupador', $this->agrupador)
            ->where('id', '<>', $this->id)
            ->whereIn('estado', [EstadoOperacionOffline::Recibida->value, EstadoOperacionOffline::EnRevision->value])
            ->where(function ($q): void {
                $q->where('capturado_en', '<', $this->capturado_en);

                if ($this->secuencia !== null) {
                    $q->orWhere(fn ($s) => $s->where('dispositivo_id', $this->dispositivo_id)->where('secuencia', '<', $this->secuencia));
                }
            })
            ->orderBy('capturado_en')
            ->get();
    }

    /**
     * Respuesta del protocolo para el dispositivo (acuse por operación).
     *
     * @return array<string, mixed>
     */
    public function acuse(bool $repetida = false): array
    {
        return [
            'uuid_cliente' => $this->uuid_cliente,
            'servidor_uuid' => $this->uuid,
            'tipo' => $this->tipo,
            'estado' => $this->estado->value,
            'observaciones' => $this->observaciones,
            'referencias' => (object) $this->referencias,
            'recibido_en' => $this->recibido_en->toIso8601String(),
            'aplicado_en' => $this->aplicado_en?->toIso8601String(),
            'repetida' => $repetida,
        ];
    }
}
