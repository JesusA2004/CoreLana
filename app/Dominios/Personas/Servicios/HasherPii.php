<?php

namespace App\Dominios\Personas\Servicios;

use App\Dominios\Organizacion\Modelos\Corporativo;
use App\Dominios\Organizacion\Modelos\Empresa;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Hash determinista (HMAC-SHA256) de PII para dedupe y búsqueda exacta sin descifrar.
 *
 * - hash(): sal POR EMPRESA (derivada de su uuid). El mismo CURP en dos empresas produce
 *   hashes distintos: no se puede correlacionar entre empresas con una fuga de una sola.
 * - hashCorporativo(): sal POR CORPORATIVO; solo para bloqueos de alcance corporativo.
 *
 * El valor se normaliza antes (mayúsculas, sin acentos ni espacios/guiones) para que
 * variaciones de captura no evadan el dedupe.
 */
final class HasherPii
{
    /** @var array<int, string> */
    private array $salesEmpresa = [];

    public function hash(string $tipo, string $valor, int $empresaId): string
    {
        $sal = $this->salesEmpresa[$empresaId] ??= $this->derivarSal('empresa:'.$this->uuidEmpresa($empresaId));

        return hash_hmac('sha256', $tipo.'|'.self::normalizar($valor), $sal);
    }

    public function hashCorporativo(string $tipo, string $valor, int $corporativoId): string
    {
        $uuid = Corporativo::query()->whereKey($corporativoId)->value('uuid');
        if (! is_string($uuid)) {
            throw new RuntimeException('Corporativo inexistente.');
        }

        return hash_hmac('sha256', $tipo.'|'.self::normalizar($valor), $this->derivarSal('corporativo:'.$uuid));
    }

    public static function normalizar(string $valor): string
    {
        return (string) preg_replace('/[^A-Z0-9@._+]/', '', Str::upper(Str::ascii(trim($valor))));
    }

    /**
     * Nombre normalizado para búsqueda trigram: minúsculas, sin acentos, espacios simples.
     */
    public static function nombreBusqueda(string $nombre): string
    {
        return trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($nombre))));
    }

    private function derivarSal(string $etiqueta): string
    {
        $clave = (string) config('personas.pii.clave_hash');
        if ($clave === '') {
            throw new RuntimeException('Falta configurar personas.pii.clave_hash (PERSONAS_CLAVE_HASH).');
        }

        return hash_hmac('sha256', $etiqueta, $clave);
    }

    private function uuidEmpresa(int $empresaId): string
    {
        $uuid = Empresa::query()->whereKey($empresaId)->value('uuid');
        if (! is_string($uuid)) {
            throw new RuntimeException('Empresa inexistente.');
        }

        return $uuid;
    }
}
