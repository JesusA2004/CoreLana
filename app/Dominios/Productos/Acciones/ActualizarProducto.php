<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Enums\EstadoProducto;
use App\Dominios\Productos\Enums\TipoProducto;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Soporte\ErroresBd;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Edita datos generales del producto. Clave y tipo solo mientras el producto es borrador
 * (nunca publicado): después forman parte de la identidad referenciada por créditos.
 */
final class ActualizarProducto
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public function ejecutar(ProductoCrediticio $producto, array $datos): ProductoCrediticio
    {
        return DB::transaction(fn () => ErroresBd::traducir(function () use ($producto, $datos) {
            /** @var ProductoCrediticio $p */
            $p = ProductoCrediticio::query()->whereKey($producto->id)->lockForUpdate()->firstOrFail();

            if ($p->estado === EstadoProducto::Retirado) {
                throw ErrorConfiguracionProducto::conflicto('El producto está retirado.');
            }
            if ((array_key_exists('clave', $datos) || array_key_exists('tipo', $datos)) && $p->estado !== EstadoProducto::Borrador) {
                throw ErrorConfiguracionProducto::validacion(['clave' => ['Clave y tipo solo se pueden cambiar antes de publicar la primera versión.']]);
            }
            if (isset($datos['tipo']) && ! TipoProducto::from($datos['tipo'])->habilitado()) {
                throw ErrorConfiguracionProducto::validacion(['tipo' => ['El tipo de producto revolvente aún no está habilitado.']]);
            }
            if (isset($datos['clave']) && ProductoCrediticio::query()->where('clave', $datos['clave'])->whereKeyNot($p->id)->exists()) {
                throw ErrorConfiguracionProducto::validacion(['clave' => ['Ya existe un producto con esa clave en la empresa.']]);
            }

            $antes = $p->only(array_keys($datos));
            $p->fill($datos)->save();
            $this->auditoria->registrar('productos.producto.actualizado', $p, $antes, $p->only(array_keys($datos)));

            return $p;
        }));
    }
}
