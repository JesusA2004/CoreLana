<?php

namespace App\Dominios\Productos\Soporte;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Cast para arreglos PostgreSQL de valores simples (text[], uuid[], smallint[]).
 *
 * Uso: 'frecuencias' => CastArregloPg::class.':texto' | ':entero' | ':uuid'
 *
 * Solo admite elementos "simples" (identificadores, uuid, enteros): los catálogos que se
 * guardan así son cerrados y validados; nunca texto libre. Conserva el orden (necesario
 * para la prelación de pagos). NULL en BD <-> null en PHP; nunca se guarda un arreglo vacío
 * donde NULL significa "todos".
 *
 * @implements CastsAttributes<list<string>|list<int>|null, array<int, int|string|\BackedEnum>|null>
 */
final class CastArregloPg implements CastsAttributes
{
    public function __construct(private readonly string $tipo = 'texto') {}

    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        $interior = trim((string) $value, '{}');
        if ($interior === '') {
            return [];
        }

        $elementos = array_map(fn (string $e) => trim($e, '"'), explode(',', $interior));

        if ($this->tipo === 'entero') {
            return array_map('intval', $elementos);
        }

        return $elementos;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $patron = match ($this->tipo) {
            'entero' => '/^-?\d+$/',
            'uuid' => '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/',
            default => '/^[A-Za-z0-9_\-]{1,60}$/',
        };

        $elementos = [];
        foreach (array_values($value) as $elemento) {
            if ($elemento instanceof \BackedEnum) {
                $elemento = $elemento->value;
            }
            $texto = (string) $elemento;
            if (! preg_match($patron, $texto)) {
                throw new InvalidArgumentException("Elemento inválido [{$texto}] para el arreglo [{$key}].");
            }
            $elementos[] = $texto;
        }

        return '{'.implode(',', $elementos).'}';
    }
}
