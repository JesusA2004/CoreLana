<?php

declare(strict_types=1);

namespace App\Nucleo\Api\OpenApi;

/**
 * Convierte reglas de validación de Laravel (normalizadas por AnalizadorControlador) a JSON Schema
 * (OpenAPI 3.1, dialecto 2020-12).
 *
 * Contrato de CoreLana (docs/api.md): los montos viajan como CADENA decimal. Un campo con regla
 * `decimal:*`, un `regex` numérico o `numeric` con nombre de monto/tasa se documenta como
 * `type: string, format: decimal`, nunca como number.
 */
final class TraductorReglas
{
    private const PATRON_MONTO = '/(^|_)(monto|montos|importe|saldo|tasa|precio|total|cargo|comision|capital|interes|iva|efectivo|limite|excedente|descuento|condonacion|pago)(_|$)/';

    /**
     * @param  array<string, list<string|array{enum: list<string|int>}>>  $reglas
     * @return array<string, mixed> esquema de objeto raíz
     */
    public function esquemaObjeto(array $reglas): array
    {
        $raiz = ['type' => 'object', 'properties' => []];
        ksort($reglas);

        foreach ($reglas as $campo => $tokens) {
            $segmentos = explode('.', $campo);
            $this->colocar($raiz, $segmentos, $this->esquemaCampo((string) end($segmentos), $tokens), $this->esRequerido($tokens));
        }

        return $this->limpiar($raiz);
    }

    /**
     * Reglas de primer nivel como parámetros de consulta (GET/DELETE).
     *
     * @param  array<string, list<string|array{enum: list<string|int>}>>  $reglas
     * @return list<array<string, mixed>>
     */
    public function parametrosConsulta(array $reglas): array
    {
        $objeto = $this->esquemaObjeto($reglas);
        $requeridos = $objeto['required'] ?? [];
        $parametros = [];
        foreach ($objeto['properties'] ?? [] as $nombre => $esquema) {
            $parametro = [
                'name' => (string) $nombre,
                'in' => 'query',
                'required' => in_array($nombre, $requeridos, true),
                'schema' => $esquema,
            ];
            if (($esquema['type'] ?? null) === 'array' || ($esquema['type'] ?? null) === 'object') {
                $parametro['style'] = 'deepObject';
                $parametro['explode'] = true;
            }
            $parametros[] = $parametro;
        }

        return $parametros;
    }

    /**
     * @param  array<string, list<string|array{enum: list<string|int>}>>  $reglas
     */
    public function tieneArchivos(array $reglas): bool
    {
        foreach ($reglas as $tokens) {
            foreach ($tokens as $token) {
                if (is_string($token) && in_array($this->nombreRegla($token), ['file', 'image', 'mimes', 'mimetypes'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string|array{enum: list<string|int>}>  $tokens
     * @return array<string, mixed>
     */
    public function esquemaCampo(string $nombre, array $tokens): array
    {
        $esquema = [];
        $tipo = null;
        $anulable = false;
        $condiciones = [];
        $min = null;
        $max = null;
        $patron = null;
        $esDecimal = false;
        $esNumerico = false;

        foreach ($tokens as $token) {
            if (is_array($token)) {
                $esquema['enum'] = $token['enum'];

                continue;
            }
            [$regla, $parametros] = $this->separar($token);
            switch ($regla) {
                case 'nullable':
                    $anulable = true;
                    break;
                case 'string':
                    $tipo ??= 'string';
                    break;
                case 'integer':
                case 'int':
                    $tipo = 'integer';
                    break;
                case 'numeric':
                    $esNumerico = true;
                    break;
                case 'decimal':
                    $esDecimal = true;
                    break;
                case 'boolean':
                case 'bool':
                case 'accepted':
                case 'declined':
                    $tipo = 'boolean';
                    break;
                case 'array':
                case 'list':
                    $tipo = 'array';
                    if ($regla === 'array' && $parametros !== '') {
                        $tipo = 'object';
                    }
                    break;
                case 'uuid':
                case 'ulid':
                    $tipo = 'string';
                    $esquema['format'] = $regla;
                    break;
                case 'email':
                    $tipo = 'string';
                    $esquema['format'] = 'email';
                    break;
                case 'url':
                case 'active_url':
                    $tipo = 'string';
                    $esquema['format'] = 'uri';
                    break;
                case 'ip':
                case 'ipv4':
                    $tipo = 'string';
                    $esquema['format'] = 'ipv4';
                    break;
                case 'date':
                    $tipo = 'string';
                    $esquema['format'] ??= 'date-time';
                    break;
                case 'date_format':
                    $tipo = 'string';
                    $esquema['format'] = $parametros === 'Y-m-d' ? 'date' : ($parametros === 'H:i' || $parametros === 'H:i:s' ? 'time' : 'date-time');
                    break;
                case 'file':
                case 'image':
                case 'mimes':
                case 'mimetypes':
                    $tipo = 'string';
                    $esquema['format'] = 'binary';
                    if ($regla === 'mimes') {
                        $esquema['x-extensiones'] = explode(',', $parametros);
                    }
                    break;
                case 'in':
                    $esquema['enum'] = array_map(fn ($v) => (string) $v, str_getcsv($parametros, ',', '"', '\\'));
                    break;
                case 'regex':
                    $patron = $this->patronJs($parametros);
                    break;
                case 'min':
                    $min = $parametros;
                    break;
                case 'max':
                    $max = $parametros;
                    break;
                case 'size':
                    $min = $max = $parametros;
                    break;
                case 'between':
                    [$min, $max] = array_pad(explode(',', $parametros, 2), 2, null);
                    break;
                case 'digits':
                    $tipo ??= 'string';
                    $patron = '^\d{'.(int) $parametros.'}$';
                    break;
                default:
                    if (str_starts_with($regla, 'required_') || str_starts_with($regla, 'prohibited') || str_starts_with($regla, 'exclude') || $regla === 'sometimes' || $regla === 'present') {
                        $condiciones[] = $token;
                    }
            }
        }

        // Regex de cadena decimal (dígitos con punto escapado), p. ej. ^\d{1,22}(\.\d{1,2})?$
        $patronDecimal = $patron !== null && str_contains($patron, '\d') && str_contains($patron, '\.');
        if ($esDecimal || ($tipo !== 'integer' && $patronDecimal)
            || ($esNumerico && $tipo !== 'integer' && preg_match(self::PATRON_MONTO, $nombre) === 1)) {
            $tipo = 'string';
            $esquema['format'] = 'decimal';
        } elseif ($esNumerico && $tipo === null) {
            $tipo = 'number';
        }

        if ($tipo === null && isset($esquema['enum'])) {
            $tipo = is_int($esquema['enum'][0] ?? null) ? 'integer' : 'string';
        }
        $tipo ??= 'string';

        if ($patron !== null && $tipo === 'string') {
            $esquema['pattern'] = $patron;
        }
        $this->aplicarLimites($esquema, $tipo, $min, $max);

        if ($tipo === 'array') {
            $esquema['items'] = new \stdClass;
        }

        if ($anulable && isset($esquema['enum']) && ! in_array(null, $esquema['enum'], true)) {
            $esquema['enum'][] = null;
        }
        $esquema = ['type' => $anulable ? [$tipo, 'null'] : $tipo] + $esquema;
        if ($condiciones !== []) {
            $esquema['description'] = 'Condicional: '.implode(', ', $condiciones);
        }

        return $esquema;
    }

    /**
     * @param  list<string|array{enum: list<string|int>}>  $tokens
     */
    private function esRequerido(array $tokens): bool
    {
        foreach ($tokens as $token) {
            if ($token === 'required' || $token === 'present' || $token === 'accepted') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $esquema
     */
    private function aplicarLimites(array &$esquema, string $tipo, ?string $min, ?string $max): void
    {
        $llaves = match ($tipo) {
            'string' => isset($esquema['format']) && in_array($esquema['format'], ['decimal', 'binary'], true) ? null : ['minLength', 'maxLength'],
            'integer', 'number' => ['minimum', 'maximum'],
            'array' => ['minItems', 'maxItems'],
            default => null,
        };
        if ($llaves === null) {
            return;
        }
        foreach ([$min, $max] as $i => $valor) {
            if ($valor === null || $valor === '' || ! is_numeric($valor)) {
                continue;
            }
            $esquema[$llaves[$i]] = str_contains($valor, '.') ? (float) $valor : (int) $valor;
        }
    }

    /**
     * Inserta $esquema en la ruta de segmentos (`a.*.b`) dentro de $nodo.
     *
     * @param  array<string, mixed>  $nodo
     * @param  list<string>  $segmentos
     * @param  array<string, mixed>  $esquema
     */
    private function colocar(array &$nodo, array $segmentos, array $esquema, bool $requerido): void
    {
        $segmento = array_shift($segmentos);
        if ($segmento === null) {
            return;
        }

        if ($segmento === '*') {
            $this->asegurarTipo($nodo, 'array');
            $hijo = $this->normalizarHijo($nodo['items'] ?? null);
            if ($segmentos === []) {
                $hijo = $this->fusionar($hijo, $esquema);
            } else {
                $this->asegurarTipo($hijo, 'object');
                $this->colocar($hijo, $segmentos, $esquema, $requerido);
            }
            $nodo['items'] = $hijo;

            return;
        }

        $this->asegurarTipo($nodo, 'object');
        $hijo = $this->normalizarHijo($nodo['properties'][$segmento] ?? null);
        if ($segmentos === []) {
            $hijo = $this->fusionar($hijo, $esquema);
            if ($requerido) {
                $nodo['required'] = array_values(array_unique([...($nodo['required'] ?? []), $segmento]));
            }
        } else {
            $this->colocar($hijo, $segmentos, $esquema, $requerido);
        }
        $nodo['properties'][$segmento] = $hijo;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizarHijo(mixed $hijo): array
    {
        return is_array($hijo) ? $hijo : [];
    }

    /**
     * Un padre declarado `array` con hijos con nombre (`dispositivo.identificador`) es un objeto.
     *
     * @param  array<string, mixed>  $nodo
     */
    private function asegurarTipo(array &$nodo, string $tipo): void
    {
        $actual = $nodo['type'] ?? null;
        $anulable = is_array($actual) && in_array('null', $actual, true);
        $base = is_array($actual) ? ($actual[0] ?? null) : $actual;
        if ($base === $tipo) {
            return;
        }
        if ($base === null || $base === 'array' || $base === 'object' || $base === 'string') {
            $nodo['type'] = $anulable ? [$tipo, 'null'] : $tipo;
            if ($tipo === 'object') {
                unset($nodo['items'], $nodo['minItems'], $nodo['maxItems']);
                $nodo['properties'] ??= [];
            }
            if ($tipo === 'array') {
                unset($nodo['properties'], $nodo['required'], $nodo['minLength'], $nodo['maxLength']);
            }
            unset($nodo['format'], $nodo['pattern']);
        }
    }

    /**
     * @param  array<string, mixed>  $existente
     * @param  array<string, mixed>  $nuevo
     * @return array<string, mixed>
     */
    private function fusionar(array $existente, array $nuevo): array
    {
        $tipoExistente = $existente['type'] ?? null;
        $resultado = $nuevo + $existente;
        // Si ya se descubrieron hijos (objeto/arreglo) se conserva esa estructura.
        if (isset($existente['properties']) || (isset($existente['items']) && is_array($existente['items']))) {
            $resultado['type'] = $tipoExistente;
            foreach (['properties', 'required', 'items'] as $llave) {
                if (isset($existente[$llave])) {
                    $resultado[$llave] = $existente[$llave];
                }
            }
            $anulable = is_array($nuevo['type'] ?? null) && in_array('null', $nuevo['type'], true);
            if ($anulable && is_string($tipoExistente)) {
                $resultado['type'] = [$tipoExistente, 'null'];
            }
            unset($resultado['format'], $resultado['pattern']);
        }

        return $resultado;
    }

    /**
     * @param  array<string, mixed>  $nodo
     * @return array<string, mixed>
     */
    private function limpiar(array $nodo): array
    {
        if (isset($nodo['properties']) && is_array($nodo['properties'])) {
            if ($nodo['properties'] === []) {
                $nodo['properties'] = new \stdClass;
            } else {
                foreach ($nodo['properties'] as $llave => $hijo) {
                    $nodo['properties'][$llave] = is_array($hijo) ? $this->limpiar($hijo) : $hijo;
                }
            }
        }
        if (isset($nodo['items']) && is_array($nodo['items'])) {
            $nodo['items'] = $nodo['items'] === [] ? new \stdClass : $this->limpiar($nodo['items']);
        }

        return $nodo;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function separar(string $token): array
    {
        $partes = explode(':', $token, 2);

        return [strtolower(trim($partes[0])), $partes[1] ?? ''];
    }

    private function nombreRegla(string $token): string
    {
        return $this->separar($token)[0];
    }

    /**
     * Convierte un regex PCRE (`/.../flags`) a patrón ECMA-262. Con flags no traducibles se omite.
     */
    private function patronJs(string $regex): ?string
    {
        if ($regex === '' || strlen($regex) < 2) {
            return null;
        }
        $delimitador = $regex[0];
        $fin = strrpos($regex, $delimitador);
        if ($fin === false || $fin === 0) {
            return null;
        }
        $flags = substr($regex, $fin + 1);
        if ($flags !== '' && $flags !== 'u') {
            return null;
        }

        return substr($regex, 1, $fin - 1);
    }
}
