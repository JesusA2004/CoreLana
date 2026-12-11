<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\Originacion\Enums\DecisionSugerida;
use App\Dominios\Originacion\Enums\OperadorRegla;
use App\Dominios\Originacion\Enums\VariableEvaluacion;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Regla de pre-scoring versionada e inmutable: "si <variable> <operador> <valor> entonces
 * +puntaje y/o sugerir <decision>". Editar = crear la versión siguiente y retirar la anterior.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $producto_crediticio_id
 * @property string $clave
 * @property int $version
 * @property string $nombre
 * @property VariableEvaluacion $variable
 * @property OperadorRegla $operador
 * @property BigDecimal $valor
 * @property int $puntaje
 * @property DecisionSugerida|null $decision_sugerida
 * @property int $prioridad
 * @property bool $activa
 * @property CarbonImmutable|null $retirada_en
 * @property int|null $creado_por
 */
class ReglaEvaluacion extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'reglas_evaluacion';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'variable' => VariableEvaluacion::class,
            'operador' => OperadorRegla::class,
            'valor' => CastDecimal::class.':12',
            'puntaje' => 'integer',
            'decision_sugerida' => DecisionSugerida::class,
            'prioridad' => 'integer',
            'activa' => 'boolean',
            'retirada_en' => 'datetime',
        ];
    }

    /**
     * Reglas activas aplicables a un producto (las generales y las del producto).
     *
     * @param  Builder<self>  $q
     * @return Builder<self>
     */
    public function scopeAplicables(Builder $q, int $productoId): Builder
    {
        return $q->where('activa', true)
            ->where(fn ($w) => $w->whereNull('producto_crediticio_id')->orWhere('producto_crediticio_id', $productoId))
            ->orderBy('prioridad')->orderBy('id');
    }
}
