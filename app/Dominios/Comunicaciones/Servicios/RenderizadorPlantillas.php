<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Excepciones\PlantillaInvalida;

/**
 * Renderizador por lista blanca: sustituye SOLO marcadores {{grupo.campo}} del catálogo.
 * Nunca evalúa Blade/PHP sobre contenido de usuarios: el texto es literal.
 *
 *  - texto(): para push/SMS/bandeja (texto plano, sin caracteres de control).
 *  - html(): para correo; escapa TODO (plantilla y datos) y convierte saltos de línea.
 */
final class RenderizadorPlantillas
{
    private const PATRON = '/\{\{\s*([a-z_]+(?:\.[a-z_]+)*)\s*\}\}/';

    /**
     * Marcadores no permitidos o sintaxis de plantilla no soportada.
     *
     * @return list<string>
     */
    public function errores(string $texto): array
    {
        $errores = [];
        preg_match_all(self::PATRON, $texto, $coincidencias);
        foreach ($coincidencias[1] as $marcador) {
            if (! CatalogoMarcadores::permitido($marcador)) {
                $errores[] = "Marcador no permitido: {{{$marcador}}}";
            }
        }

        $resto = (string) preg_replace(self::PATRON, '', $texto);
        if (str_contains($resto, '{{') || str_contains($resto, '}}') || str_contains($resto, '{!!') || preg_match('/<\?(php|=)?/i', $resto) === 1) {
            $errores[] = 'Sintaxis de plantilla no soportada: use solo marcadores {{grupo.campo}} de la lista permitida.';
        }

        return array_values(array_unique($errores));
    }

    /**
     * @throws PlantillaInvalida
     */
    public function validar(string ...$textos): void
    {
        $errores = [];
        foreach ($textos as $texto) {
            $errores = [...$errores, ...$this->errores($texto)];
        }

        if ($errores !== []) {
            throw new PlantillaInvalida(array_values(array_unique($errores)));
        }
    }

    /**
     * @param  array<string, mixed>  $datos  anidados (cliente.nombre => ['cliente' => ['nombre' => ...]])
     */
    public function texto(string $plantilla, array $datos): string
    {
        $resultado = (string) preg_replace_callback(self::PATRON, function (array $m) use ($datos): string {
            if (! CatalogoMarcadores::permitido($m[1])) {
                return '';
            }

            return $this->valor(data_get($datos, $m[1]));
        }, $plantilla);

        // Sin caracteres de control (excepto salto de línea y tabulador).
        return trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $resultado));
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    public function html(string $plantilla, array $datos): string
    {
        return nl2br(htmlspecialchars($this->texto($plantilla, $datos), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'), false);
    }

    private function valor(mixed $valor): string
    {
        return match (true) {
            is_string($valor) => $valor,
            is_int($valor), is_float($valor) => (string) $valor,
            is_bool($valor) => $valor ? 'sí' : 'no',
            $valor instanceof \Stringable => (string) $valor,
            default => '',
        };
    }
}
