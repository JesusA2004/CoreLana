<?php

declare(strict_types=1);

namespace App\Dominios\Personas\Integraciones\People;

/**
 * Respuesta del contrato people-integracion/1: {contrato, generado_en, data, meta}. Con `noModificado`
 * (304 por If-None-Match) no hay cuerpo: el consumidor conserva lo que ya tiene.
 */
final readonly class RespuestaPeople
{
    /**
     * @param  list<array<string, mixed>>  $data  colección (listados, catálogos, movimientos)
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>|null  $registro  detalle cuando `data` es un objeto (/colaboradores/{id})
     */
    public function __construct(
        public array $data = [],
        public array $meta = [],
        public ?string $etag = null,
        public bool $noModificado = false,
        public ?array $registro = null,
    ) {}

    public function siguienteCursor(): ?string
    {
        $cursor = $this->meta['siguiente_cursor'] ?? null;

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    public function hayMas(): bool
    {
        return (bool) ($this->meta['hay_mas'] ?? false) && $this->siguienteCursor() !== null;
    }

    public function serverTime(): ?string
    {
        $valor = $this->meta['server_time'] ?? null;

        return is_string($valor) && $valor !== '' ? $valor : null;
    }
}
