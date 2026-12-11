<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Modelos;

use App\Dominios\Riesgos\Enums\AmbienteBuro;
use App\Nucleo\Dinero\CastDecimal;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Configuración de un proveedor de buró para una empresa. Las credenciales se guardan cifradas
 * (cast encrypted:array con APP_KEY) y están ocultas en toda serialización.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $proveedor_buro_id
 * @property AmbienteBuro $ambiente
 * @property array<string, string|null>|null $credenciales_cifradas
 * @property string|null $endpoint_base
 * @property bool $activo
 * @property int $limite_consultas_dia
 * @property BigDecimal $costo_consulta
 * @property int $ventana_reutilizacion_dias
 * @property int|null $creado_por
 * @property int|null $actualizado_por
 * @property-read CatalogoProveedorBuro $proveedor
 */
class ConfiguracionBuroEmpresa extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    /** Llaves de credenciales admitidas (cualquier otra se rechaza). */
    public const LLAVES_CREDENCIALES = ['usuario', 'contrasena', 'api_key', 'clave_otorgante', 'ruta_certificado', 'ruta_llave_privada', 'ruta_llave_firma'];

    protected $table = 'configuraciones_buro_empresa';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected $hidden = ['credenciales_cifradas'];

    protected function casts(): array
    {
        return [
            'ambiente' => AmbienteBuro::class,
            'credenciales_cifradas' => 'encrypted:array',
            'activo' => 'boolean',
            'costo_consulta' => CastDecimal::class.':2',
        ];
    }

    /** @return BelongsTo<CatalogoProveedorBuro, $this> */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(CatalogoProveedorBuro::class, 'proveedor_buro_id');
    }

    public function credencial(string $llave): ?string
    {
        $valor = ($this->credenciales_cifradas ?? [])[$llave] ?? null;

        return is_string($valor) && $valor !== '' ? $valor : null;
    }

    /**
     * Qué credenciales están capturadas (sin revelar valores).
     *
     * @return array<string, bool>
     */
    public function credencialesCapturadas(): array
    {
        $r = [];
        foreach (self::LLAVES_CREDENCIALES as $llave) {
            $r[$llave] = $this->credencial($llave) !== null;
        }

        return $r;
    }
}
