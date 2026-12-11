<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Enums\EstadoProducto;
use App\Dominios\Productos\Enums\EstadoVersion;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\PoliticaProducto;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Soporte\ErroresBd;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Crea la siguiente versión borrador de un producto.
 *
 *  - Si se indica una versión origen (publicada o retirada del mismo producto), o si el
 *    producto ya tiene versión vigente, el borrador es una COPIA PROFUNDA de ella:
 *    parámetros, políticas, niveles de autorización, reglas de tasa, cargos y seguros
 *    (filas nuevas con uuid nuevos; la versión origen no se toca).
 *  - Si no, se crea un borrador vacío con valores por defecto.
 *  - Solo puede existir un borrador por producto (índice único parcial).
 */
final class CrearVersionBorrador
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function ejecutar(ProductoCrediticio $producto, ?VersionProducto $origen = null): VersionProducto
    {
        return DB::transaction(fn () => ErroresBd::traducir(function () use ($producto, $origen) {
            /** @var ProductoCrediticio $p */
            $p = ProductoCrediticio::query()->whereKey($producto->id)->lockForUpdate()->firstOrFail();

            if ($p->estado === EstadoProducto::Retirado) {
                throw ErrorConfiguracionProducto::conflicto('El producto está retirado: no admite versiones nuevas.');
            }
            if ($p->versiones()->where('estado', EstadoVersion::Borrador->value)->exists()) {
                throw ErrorConfiguracionProducto::conflicto('El producto ya tiene una versión borrador: edítela o descártela.');
            }

            if ($origen === null && $p->version_vigente_id !== null) {
                $origen = VersionProducto::query()->findOrFail($p->version_vigente_id);
            }
            if ($origen !== null) {
                if ($origen->producto_crediticio_id !== $p->id) {
                    throw ErrorConfiguracionProducto::validacion(['version_origen' => ['La versión origen pertenece a otro producto.']]);
                }
                if ($origen->esBorrador()) {
                    throw ErrorConfiguracionProducto::validacion(['version_origen' => ['Solo se clonan versiones publicadas o retiradas.']]);
                }
            }

            $numero = (int) $p->versiones()->max('numero_version') + 1;

            $nueva = new VersionProducto;
            $nueva->forceFill([
                'producto_crediticio_id' => $p->id,
                'numero_version' => $numero,
                'estado' => EstadoVersion::Borrador,
                'version_origen_id' => $origen?->id,
            ]);

            if ($origen !== null) {
                foreach (VersionProducto::CAMPOS_CONFIGURACION as $campo) {
                    $nueva->setAttribute($campo, $origen->getAttribute($campo));
                }
            }
            $nueva->save();

            if ($origen !== null) {
                $this->clonarHijos($origen, $nueva);
            } else {
                (new PoliticaProducto)->forceFill(['version_producto_id' => $nueva->id])->save();
            }

            $this->auditoria->registrar('productos.version.borrador_creado', $nueva, null, [
                'producto_uuid' => $p->uuid,
                'numero_version' => $numero,
                'version_origen_uuid' => $origen?->uuid,
            ]);

            return $nueva->refresh();
        }));
    }

    private function clonarHijos(VersionProducto $origen, VersionProducto $nueva): void
    {
        $origen->load(['politica', 'nivelesAutorizacion', 'reglasTasa', 'cargos', 'seguros']);

        $copiar = function (Model $hijo) use ($nueva): void {
            $copia = $hijo->replicate(['uuid', 'version_producto_id', 'created_at', 'updated_at']);
            $copia->setAttribute('version_producto_id', $nueva->id);
            $copia->save();
        };

        if ($origen->politica !== null) {
            $copiar($origen->politica);
        } else {
            (new PoliticaProducto)->forceFill(['version_producto_id' => $nueva->id])->save();
        }

        foreach ([$origen->nivelesAutorizacion, $origen->reglasTasa, $origen->cargos, $origen->seguros] as $coleccion) {
            foreach ($coleccion as $hijo) {
                $copiar($hijo);
            }
        }
    }
}
