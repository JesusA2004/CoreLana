<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Modelos;

use App\Dominios\Caja\Enums\EstadoDiferenciaCaja;
use App\Dominios\Caja\Enums\OrigenDiferencia;
use App\Dominios\Caja\Enums\TipoDiferencia;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Diferencia de caja (sobrante/faltante) con flujo registrada → justificada → autorizada → contabilizada.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $sesion_id
 * @property int $caja_id
 * @property int|null $arqueo_id
 * @property OrigenDiferencia $origen
 * @property TipoDiferencia $tipo
 * @property BigDecimal $monto
 * @property EstadoDiferenciaCaja $estado
 * @property int $responsable_usuario_id
 * @property int $registrada_por
 * @property CarbonImmutable $registrada_en
 * @property string|null $justificacion
 * @property int|null $justificada_por
 * @property CarbonImmutable|null $justificada_en
 * @property int|null $autorizada_por
 * @property CarbonImmutable|null $autorizada_en
 * @property string|null $comentario_autorizacion
 * @property int|null $poliza_id
 * @property CarbonImmutable|null $contabilizada_en
 * @property int|null $movimiento_ajuste_id
 * @property-read SesionCaja $sesion
 * @property-read Caja $caja
 */
class DiferenciaCaja extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'diferencias_caja';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'sesion_id' => 'integer',
            'caja_id' => 'integer',
            'arqueo_id' => 'integer',
            'origen' => OrigenDiferencia::class,
            'tipo' => TipoDiferencia::class,
            'monto' => CastDecimal::class.':2',
            'estado' => EstadoDiferenciaCaja::class,
            'responsable_usuario_id' => 'integer',
            'registrada_por' => 'integer',
            'registrada_en' => 'immutable_datetime',
            'justificada_por' => 'integer',
            'justificada_en' => 'immutable_datetime',
            'autorizada_por' => 'integer',
            'autorizada_en' => 'immutable_datetime',
            'poliza_id' => 'integer',
            'contabilizada_en' => 'immutable_datetime',
            'movimiento_ajuste_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SesionCaja, $this>
     */
    public function sesion(): BelongsTo
    {
        return $this->belongsTo(SesionCaja::class, 'sesion_id');
    }

    /**
     * @return BelongsTo<Caja, $this>
     */
    public function caja(): BelongsTo
    {
        return $this->belongsTo(Caja::class);
    }
}
