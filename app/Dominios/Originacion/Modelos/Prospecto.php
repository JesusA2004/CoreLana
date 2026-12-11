<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\Originacion\Enums\EstadoProspecto;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Persona;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Database\Factories\Originacion\ProspectoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Prospecto (lead). Teléfono, correo y CURP cifrados (cast encrypted).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $nombre_completo
 * @property string|null $telefono_cifrado
 * @property string|null $correo_cifrado
 * @property string|null $curp_cifrado
 * @property string $origen
 * @property EstadoProspecto $estado
 * @property int|null $sucursal_id
 * @property int|null $nodo_id
 * @property int|null $asignado_usuario_id
 * @property int|null $producto_crediticio_id
 * @property BigDecimal|null $monto_interes
 * @property string|null $notas
 * @property int|null $persona_id
 * @property int|null $cliente_id
 * @property CarbonImmutable|null $convertido_en
 * @property string|null $motivo_descarte
 * @property int|null $creado_por
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Prospecto extends Model
{
    /** @use HasFactory<ProspectoFactory> */
    use HasFactory, PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'prospectos';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['telefono_cifrado', 'correo_cifrado', 'curp_cifrado'];

    protected function casts(): array
    {
        return [
            'estado' => EstadoProspecto::class,
            'telefono_cifrado' => 'encrypted',
            'correo_cifrado' => 'encrypted',
            'curp_cifrado' => 'encrypted',
            'monto_interes' => CastDecimal::class.':2',
            'convertido_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }

    /** @return BelongsTo<Cliente, $this> */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    protected static function newFactory(): ProspectoFactory
    {
        return ProspectoFactory::new();
    }
}
