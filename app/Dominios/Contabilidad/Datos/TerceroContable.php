<?php

namespace App\Dominios\Contabilidad\Datos;

use InvalidArgumentException;

/**
 * Auxiliar (subcuenta por tercero) de una partida: crédito, cliente, caja,
 * cuenta_bancaria, colaborador, aseguradora...
 * Se guarda el id interno (para conciliación entre dominios) y/o el uuid público.
 */
final readonly class TerceroContable
{
    public function __construct(
        public string $tipo,
        public ?int $id = null,
        public ?string $uuid = null,
    ) {
        if (! preg_match('/^[a-z][a-z0-9_]{1,39}$/', $tipo)) {
            throw new InvalidArgumentException("Tipo de tercero inválido: [{$tipo}]");
        }
        if ($id === null && $uuid === null) {
            throw new InvalidArgumentException('El tercero requiere id o uuid.');
        }
        if ($uuid !== null && ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid)) {
            throw new InvalidArgumentException("UUID de tercero inválido: [{$uuid}]");
        }
    }

    /**
     * @return array{tipo: string, id: int|null, uuid: string|null}
     */
    public function aArreglo(): array
    {
        return ['tipo' => $this->tipo, 'id' => $this->id, 'uuid' => $this->uuid !== null ? strtolower($this->uuid) : null];
    }
}
