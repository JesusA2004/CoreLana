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
 * Alta de un producto crediticio (estado borrador, sin versión vigente).
 */
final class CrearProducto
{
    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array{clave: string, nombre: string, tipo: string, descripcion?: string|null, con_garantia?: bool, requiere_autorizacion_dual?: bool}  $datos
     */
    public function ejecutar(array $datos): ProductoCrediticio
    {
        $tipo = TipoProducto::from($datos['tipo']);
        if (! $tipo->habilitado()) {
            throw ErrorConfiguracionProducto::validacion(['tipo' => ['El tipo de producto revolvente aún no está habilitado: el motor no implementa líneas de crédito.']]);
        }

        if (ProductoCrediticio::query()->where('clave', $datos['clave'])->exists()) {
            throw ErrorConfiguracionProducto::validacion(['clave' => ['Ya existe un producto con esa clave en la empresa.']]);
        }

        return DB::transaction(fn () => ErroresBd::traducir(function () use ($datos, $tipo) {
            $producto = new ProductoCrediticio([
                'clave' => $datos['clave'],
                'nombre' => $datos['nombre'],
                'descripcion' => $datos['descripcion'] ?? null,
                'tipo' => $tipo,
                'con_garantia' => $datos['con_garantia'] ?? false,
                'requiere_autorizacion_dual' => $datos['requiere_autorizacion_dual'] ?? false,
            ]);
            $producto->forceFill(['estado' => EstadoProducto::Borrador])->save();

            $this->auditoria->registrar('productos.producto.creado', $producto, null, $producto->only(['clave', 'nombre', 'tipo', 'con_garantia', 'requiere_autorizacion_dual']));

            return $producto;
        }));
    }
}
