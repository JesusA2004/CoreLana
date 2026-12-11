<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Modelos;

use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Enums\MetodoDesembolso;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Solicitud de desembolso de un crédito (una viva por crédito). Ver docs/desembolsos.md.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int $solicitud_credito_id
 * @property int $credito_id
 * @property int $persona_id
 * @property int $cliente_id
 * @property int $sucursal_id
 * @property int|null $nodo_id
 * @property string $origen
 * @property string $origen_credito
 * @property string $moneda
 * @property BigDecimal $monto_credito
 * @property BigDecimal $total_descuentos
 * @property BigDecimal $neto_a_entregar
 * @property MetodoDesembolso $metodo
 * @property string $beneficiario_nombre
 * @property string|null $beneficiario_clabe_cifrada
 * @property string|null $beneficiario_clabe_hash
 * @property string|null $beneficiario_clabe_ultimos4
 * @property string|null $beneficiario_banco_clave
 * @property int|null $cuenta_bancaria_id
 * @property string|null $referencia
 * @property CarbonImmutable $fecha_programada
 * @property EstadoSolicitudDesembolso $estado
 * @property int $aprobaciones_requeridas
 * @property int $ronda_autorizacion
 * @property int|null $solicitada_por
 * @property int|null $autorizada_por
 * @property CarbonImmutable|null $autorizada_en
 * @property string|null $motivo_cancelacion
 * @property list<array{codigo: string, mensaje: string, en?: string}> $observaciones
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SolicitudDesembolso extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'solicitudes_desembolso';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['beneficiario_clabe_cifrada', 'beneficiario_clabe_hash'];

    protected function casts(): array
    {
        return [
            'solicitud_credito_id' => 'integer',
            'credito_id' => 'integer',
            'persona_id' => 'integer',
            'cliente_id' => 'integer',
            'sucursal_id' => 'integer',
            'nodo_id' => 'integer',
            'cuenta_bancaria_id' => 'integer',
            'solicitada_por' => 'integer',
            'autorizada_por' => 'integer',
            'aprobaciones_requeridas' => 'integer',
            'ronda_autorizacion' => 'integer',
            'monto_credito' => CastDecimal::class.':2',
            'total_descuentos' => CastDecimal::class.':2',
            'neto_a_entregar' => CastDecimal::class.':2',
            'metodo' => MetodoDesembolso::class,
            'estado' => EstadoSolicitudDesembolso::class,
            'beneficiario_clabe_cifrada' => 'encrypted',
            'fecha_programada' => 'immutable_date',
            'autorizada_en' => 'immutable_datetime',
            'observaciones' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function ambito(?int $cajaId = null): AmbitoOperacion
    {
        return new AmbitoOperacion($this->empresa_id, sucursalId: $cajaId === null ? $this->sucursal_id : null, nodoId: $cajaId === null ? $this->nodo_id : null, cajaId: $cajaId);
    }

    public function clabeEnmascarada(): ?string
    {
        return $this->beneficiario_clabe_ultimos4 === null ? null : str_repeat('*', 14).$this->beneficiario_clabe_ultimos4;
    }
}
