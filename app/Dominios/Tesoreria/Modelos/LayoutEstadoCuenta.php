<?php

namespace App\Dominios\Tesoreria\Modelos;

use App\Dominios\Tesoreria\Enums\FormatoLayout;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Layout de estado de cuenta: mapeo campo => índice de columna (0-based).
 * Campos: fecha_operacion (obligatorio), fecha_valor, concepto (obligatorio), referencia,
 * cargo + abono (columnas separadas) o monto (una columna con signo: negativo = cargo), saldo.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int|null $banco_id
 * @property string $nombre
 * @property FormatoLayout $formato
 * @property string $delimitador
 * @property string $codificacion
 * @property int $filas_encabezado
 * @property string $formato_fecha
 * @property string $separador_decimal
 * @property string $separador_miles
 * @property array<string, int> $mapeo
 * @property bool $activo
 * @property-read Banco|null $banco
 */
class LayoutEstadoCuenta extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public const CAMPOS = ['fecha_operacion', 'fecha_valor', 'concepto', 'referencia', 'cargo', 'abono', 'monto', 'saldo'];

    protected $table = 'layouts_estado_cuenta';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $attributes = [
        'delimitador' => ',',
        'codificacion' => 'UTF-8',
        'filas_encabezado' => 1,
        'formato_fecha' => 'd/m/Y',
        'separador_decimal' => '.',
        'separador_miles' => ',',
        'activo' => true,
    ];

    protected function casts(): array
    {
        return [
            'formato' => FormatoLayout::class,
            'filas_encabezado' => 'integer',
            'mapeo' => 'array',
            'activo' => 'boolean',
            'banco_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Banco, $this> */
    public function banco(): BelongsTo
    {
        return $this->belongsTo(Banco::class);
    }
}
