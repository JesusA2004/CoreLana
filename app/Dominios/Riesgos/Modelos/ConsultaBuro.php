<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Modelos;

use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Riesgos\Enums\AmbienteBuro;
use App\Dominios\Riesgos\Enums\EstadoConsultaBuro;
use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Consulta a buró: nace pendiente y concluye una sola vez (trigger riesgos_consultas_buro_transicion). Resumen normalizado en
 * columnas; la respuesta cruda está cifrada en almacenamiento (reporte_ruta + reporte_sha256).
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property string $folio
 * @property int $persona_id
 * @property int|null $solicitud_credito_id
 * @property int $proveedor_buro_id
 * @property int $configuracion_buro_empresa_id
 * @property AmbienteBuro $ambiente
 * @property TipoConsultaBuro $tipo
 * @property int $consentimiento_id
 * @property int $solicitada_por
 * @property bool $forzada
 * @property int $intentos
 * @property CarbonInterface|null $intento_iniciado_en
 * @property EstadoConsultaBuro $estado
 * @property string|null $codigo_error
 * @property string|null $mensaje_error
 * @property string|null $folio_proveedor
 * @property int|null $score
 * @property int|null $num_cuentas_abiertas
 * @property BigDecimal|null $saldo_total
 * @property int|null $peor_atraso_dias
 * @property string|null $mop_maximo
 * @property int|null $consultas_6m
 * @property list<string> $alertas
 * @property bool $hit_pld
 * @property string|null $reporte_disco
 * @property string|null $reporte_ruta
 * @property string|null $reporte_sha256
 * @property int|null $reporte_bytes
 * @property string|null $reporte_tipo_contenido
 * @property BigDecimal $costo
 * @property int|null $duracion_ms
 * @property CarbonInterface $solicitada_en
 * @property CarbonInterface|null $respondida_en
 * @property-read Persona $persona
 * @property-read CatalogoProveedorBuro $proveedor
 */
class ConsultaBuro extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    protected $table = 'consultas_buro';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['reporte_ruta', 'reporte_disco'];

    protected function casts(): array
    {
        return [
            'ambiente' => AmbienteBuro::class,
            'tipo' => TipoConsultaBuro::class,
            'estado' => EstadoConsultaBuro::class,
            'forzada' => 'boolean',
            'hit_pld' => 'boolean',
            'alertas' => 'array',
            'saldo_total' => CastDecimal::class.':2',
            'costo' => CastDecimal::class.':2',
            'solicitada_en' => 'datetime',
            'intento_iniciado_en' => 'datetime',
            'respondida_en' => 'datetime',
        ];
    }

    /** @return BelongsTo<Persona, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }

    /** @return BelongsTo<CatalogoProveedorBuro, $this> */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(CatalogoProveedorBuro::class, 'proveedor_buro_id');
    }

    /** Exitosa o sin hit: sirve para evaluar y reutilizar. */
    public function esValida(): bool
    {
        return in_array($this->estado, [EstadoConsultaBuro::Exitosa, EstadoConsultaBuro::SinHit], true);
    }
}
