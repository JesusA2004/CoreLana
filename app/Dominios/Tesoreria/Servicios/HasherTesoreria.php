<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Organizacion\Modelos\Empresa;
use RuntimeException;

/**
 * Hash determinista (HMAC-SHA256) de números de cuenta y CLABE para unicidad y búsqueda exacta
 * sin descifrar. Sal POR EMPRESA (derivada de su uuid y de APP_KEY): el mismo número en dos
 * empresas produce hashes distintos. Mismo patrón que Personas\HasherPii.
 */
final class HasherTesoreria
{
    /** @var array<int, string> */
    private array $sales = [];

    public function hash(string $tipo, string $valor, int $empresaId): string
    {
        $sal = $this->sales[$empresaId] ??= $this->derivarSal($empresaId);

        return hash_hmac('sha256', $tipo.'|'.self::normalizar($valor), $sal);
    }

    public static function normalizar(string $valor): string
    {
        return (string) preg_replace('/[^0-9A-Z]/', '', strtoupper(trim($valor)));
    }

    private function derivarSal(int $empresaId): string
    {
        $clave = (string) config('app.key');
        if ($clave === '') {
            throw new RuntimeException('Falta APP_KEY para derivar la sal de hashes de tesorería.');
        }
        $uuid = Empresa::query()->whereKey($empresaId)->value('uuid');
        if (! is_string($uuid)) {
            throw new RuntimeException('Empresa inexistente.');
        }

        return hash_hmac('sha256', 'tesoreria:empresa:'.$uuid, $clave);
    }
}
