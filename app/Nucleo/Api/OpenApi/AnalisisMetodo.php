<?php

declare(strict_types=1);

namespace App\Nucleo\Api\OpenApi;

/**
 * Resultado del análisis estático de una acción de controlador.
 *
 * - $reglas: campo => lista de tokens normalizados (cadenas tipo 'required', 'max:10' o
 *   marcadores ['enum' => [...]]).
 * - $permisos: nombres de permiso (`<dominio>.<recurso>.<accion>`) referenciados por la acción,
 *   en orden de aparición; el primero es el que se documenta como principal.
 * - $idempotente: la acción lee la cabecera Idempotency-Key (directamente o vía el ayudante del
 *   controlador base).
 */
final readonly class AnalisisMetodo
{
    /**
     * @param  array<string, list<string|array{enum: list<string|int>}>>  $reglas
     * @param  list<string>  $permisos
     */
    public function __construct(
        public array $reglas = [],
        public array $permisos = [],
        public bool $idempotente = false,
    ) {}
}
