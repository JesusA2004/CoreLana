<?php

namespace App\Dominios\Productos\Soporte;

use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use Closure;
use Illuminate\Database\QueryException;

/**
 * Traduce violaciones de restricciones de PostgreSQL (CHECK / UNIQUE / EXCLUDE / trigger de
 * inmutabilidad) en errores de negocio. Las validaciones en PHP dan mensajes precisos;
 * esto es la red de seguridad para que la BD siga siendo la autoridad final.
 */
final class ErroresBd
{
    /**
     * @template T
     *
     * @param  Closure(): T  $operacion
     * @return T
     */
    public static function traducir(Closure $operacion): mixed
    {
        try {
            return $operacion();
        } catch (QueryException $e) {
            $estado = $e->errorInfo[0] ?? null;
            $mensaje = $e->errorInfo[2] ?? $e->getMessage();

            throw match ($estado) {
                '23514' => ErrorConfiguracionProducto::validacion(['configuracion' => ['Restricción de consistencia violada: '.self::restriccion($mensaje)]]),
                '23505', '23P01' => ErrorConfiguracionProducto::conflicto('Ya existe un registro equivalente o traslapado: '.self::restriccion($mensaje)),
                '23000' => ErrorConfiguracionProducto::conflicto('Operación rechazada por integridad: '.explode("\n", (string) $mensaje)[0]),
                default => $e,
            };
        }
    }

    private static function restriccion(string $mensaje): string
    {
        return preg_match('/constraint "([^"]+)"/', $mensaje, $m) ? $m[1] : explode("\n", $mensaje)[0];
    }
}
