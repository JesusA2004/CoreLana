<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Datos;

use App\Dominios\Cobranza\Enums\OrigenCartera;

/**
 * Renglón de la cola de cobranza de un gestor (cobros de hoy priorizados). Montos como cadena decimal.
 */
final readonly class ElementoCola
{
    /**
     * @param  list<string>  $motivos
     * @param  array{uuid: string, monto: string, fecha_compromiso: string}|null  $promesa
     */
    public function __construct(
        public int $creditoId,
        public string $creditoUuid,
        public string $numeroContrato,
        public string $cliente,
        public ?string $rutaUuid,
        public OrigenCartera $origen,
        public int $diasAtraso,
        public string $montoVencido,
        public string $montoHoy,
        public string $montoExigible,
        public ?array $promesa,
        public ?string $ultimaGestionEn,
        public ?string $siguienteAccion,
        public ?string $siguienteAccionFecha,
        public ?int $ordenRuta,
        public string $puntaje,
        public array $motivos,
    ) {}

    /** @return array<string, mixed> */
    public function aArreglo(): array
    {
        return [
            'credito_uuid' => $this->creditoUuid,
            'numero_contrato' => $this->numeroContrato,
            'cliente' => $this->cliente,
            'ruta_uuid' => $this->rutaUuid,
            'origen' => $this->origen->value,
            'dias_atraso' => $this->diasAtraso,
            'monto_vencido' => $this->montoVencido,
            'monto_hoy' => $this->montoHoy,
            'monto_exigible' => $this->montoExigible,
            'promesa' => $this->promesa,
            'ultima_gestion_en' => $this->ultimaGestionEn,
            'siguiente_accion' => $this->siguienteAccion,
            'siguiente_accion_fecha' => $this->siguienteAccionFecha,
            'orden_ruta' => $this->ordenRuta,
            'puntaje' => $this->puntaje,
            'motivos' => $this->motivos,
        ];
    }
}
