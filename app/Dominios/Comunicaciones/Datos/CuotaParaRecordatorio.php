<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Datos;

/**
 * Cuota candidata a recordatorio, entregada por la implementación de
 * ConsultaCuotasParaRecordatorio (dominio Créditos). Montos como cadena decimal.
 */
final readonly class CuotaParaRecordatorio
{
    public function __construct(
        public string $cuotaUuid,
        public string $creditoUuid,
        public string $creditoFolio,
        public int $personaId,
        public string $clienteNombre,
        public string $monto,
        public string $fechaVencimiento,
        public int $diasAtraso = 0,
        public string $estadoCredito = 'vigente',
        public ?int $numeroCuota = null,
        public ?string $sucursalUuid = null,
        public ?string $productoUuid = null,
        public ?string $grupoUuid = null,
        public ?string $segmento = null,
        public ?string $referenciaPago = null,
        public ?string $clabeEnmascarada = null,
        public ?string $bancoDeposito = null,
    ) {}
}
