<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Modelos;

use App\Dominios\Creditos\Enums\EstadoCuota;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cuota de un calendario. El plan es inmutable (trigger); estado/pagada_en/moratorio los mueve el libro.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $credito_id
 * @property int $calendario_pago_id
 * @property int $numero
 * @property CarbonImmutable $fecha_inicio
 * @property CarbonImmutable $fecha_vencimiento
 * @property CarbonImmutable $fecha_limite
 * @property int $dias
 * @property BigDecimal $saldo_capital_inicial
 * @property BigDecimal $saldo_capital_final
 * @property BigDecimal $monto_programado
 * @property bool $es_gracia
 * @property EstadoCuota $estado
 * @property bool $vigente
 * @property CarbonImmutable|null $pagada_en
 * @property CarbonImmutable|null $moratorio_calculado_hasta
 * @property-read Collection<int, ConceptoCuota> $conceptos
 */
class Cuota extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'cuotas';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        $dos = CastDecimal::class.':2';

        return [
            'fecha_inicio' => 'date', 'fecha_vencimiento' => 'date', 'fecha_limite' => 'date',
            'pagada_en' => 'date', 'moratorio_calculado_hasta' => 'date',
            'saldo_capital_inicial' => $dos, 'saldo_capital_final' => $dos, 'monto_programado' => $dos,
            'estado' => EstadoCuota::class, 'vigente' => 'boolean', 'es_gracia' => 'boolean',
            'numero' => 'integer', 'dias' => 'integer',
        ];
    }

    /** @return HasMany<ConceptoCuota, $this> */
    public function conceptos(): HasMany
    {
        return $this->hasMany(ConceptoCuota::class, 'cuota_id')->orderBy('id');
    }
}
