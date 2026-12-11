<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Datos;

use App\Dominios\Pagos\Modelos\Pago;

/**
 * Resultado de registrar/aplicar un pago. estado: aplicado | aplicado_con_observacion | en_revision
 * (| reversado al consultar). observaciones: list<{codigo, mensaje}> sin PII. repetido: la misma
 * llave (Idempotency-Key / uuid offline) devolvió el pago original sin volver a aplicarlo.
 */
final readonly class ResultadoPago
{
    /**
     * @param  list<array{codigo: string, mensaje: string}>  $observaciones
     */
    public function __construct(
        public Pago $pago,
        public string $estado,
        public array $observaciones,
        public bool $repetido = false,
        public ?string $reciboUuid = null,
        public ?string $reciboFolio = null,
    ) {}

    /** @return array<string, string> referencias para el acuse de Sincronización */
    public function referencias(): array
    {
        return array_filter([
            'pago_uuid' => $this->pago->uuid,
            'pago_folio' => $this->pago->folio,
            'recibo_uuid' => $this->reciboUuid,
            'recibo_folio' => $this->reciboFolio,
        ], fn ($v) => $v !== null);
    }
}
