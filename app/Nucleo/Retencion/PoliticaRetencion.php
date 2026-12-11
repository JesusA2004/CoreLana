<?php

declare(strict_types=1);

namespace App\Nucleo\Retencion;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Política de retención de UNA tabla operativa (config/retencion.php → politicas).
 *
 * Las partes SQL (tabla, columna, condición) provienen solo de la configuración del código,
 * nunca de datos del usuario; aun así los identificadores se validan con una lista blanca de
 * caracteres antes de interpolarse.
 */
final readonly class PoliticaRetencion
{
    public function __construct(
        public string $nombre,
        public string $tabla,
        public string $columna,
        public string $tipoColumna,
        public int $dias,
        public ?string $condicion = null,
        public string $descripcion = '',
        public bool $activa = true,
    ) {
        foreach ([$tabla, $columna] as $identificador) {
            if (! preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $identificador)) {
                throw new InvalidArgumentException("Identificador inválido en la política {$nombre}: {$identificador}");
            }
        }
        if (! in_array($tipoColumna, ['timestamp', 'epoch'], true)) {
            throw new InvalidArgumentException("tipo_columna inválido en la política {$nombre}");
        }
        if ($dias < 0) {
            throw new InvalidArgumentException("dias negativo en la política {$nombre}");
        }
        if ($condicion !== null && preg_match('/;|--|\/\*/', $condicion)) {
            throw new InvalidArgumentException("Condición no permitida en la política {$nombre}");
        }
    }

    /**
     * @param  array{tabla: string, columna: string, tipo_columna?: string, dias: int, condicion?: string|null, descripcion?: string, activa?: bool}  $config
     */
    public static function desdeConfig(string $nombre, array $config): self
    {
        return new self(
            $nombre,
            $config['tabla'],
            $config['columna'],
            $config['tipo_columna'] ?? 'timestamp',
            (int) $config['dias'],
            $config['condicion'] ?? null,
            $config['descripcion'] ?? '',
            $config['activa'] ?? true,
        );
    }

    /** Fecha límite: se depura lo estrictamente anterior. */
    public function limite(?CarbonImmutable $ahora = null): CarbonImmutable
    {
        return ($ahora ?? CarbonImmutable::now())->subDays($this->dias);
    }

    /**
     * Predicado SQL de filas depurables y su único parámetro (el límite).
     *
     * @return array{0: string, 1: list<int|string>}
     */
    public function predicado(CarbonImmutable $limite): array
    {
        $parametro = $this->tipoColumna === 'epoch'
            ? $limite->getTimestamp()
            : $limite->utc()->format('Y-m-d H:i:s.uP');

        $sql = "\"{$this->columna}\" < ?";
        if ($this->condicion !== null && trim($this->condicion) !== '') {
            $sql .= " AND ({$this->condicion})";
        }

        return [$sql, [$parametro]];
    }
}
