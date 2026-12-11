<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Datos;

/**
 * Resultado de una ejecución de desembolso (efectivo, SPEI, documento o campo). Montos como cadena.
 * `estado` es el de la solicitud tras la operación: ejecutada, en_proceso (p. ej. efectivo insuficiente o
 * dispersión en tránsito) o fallida.
 */
final readonly class ResultadoEjecucion
{
    /**
     * @param  list<array{codigo: string, mensaje: string}>  $observaciones
     */
    public function __construct(
        public string $solicitudUuid,
        public string $estado,
        public ?string $desembolsoUuid = null,
        public ?string $folio = null,
        public ?string $montoNeto = null,
        public ?string $creditoUuid = null,
        public ?string $estadoCredito = null,
        public ?string $intentoUuid = null,
        public ?string $claveRastreo = null,
        public array $observaciones = [],
    ) {}

    public function ejecutado(): bool
    {
        return $this->estado === 'ejecutada';
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'solicitud_desembolso_uuid' => $this->solicitudUuid,
            'estado' => $this->estado,
            'desembolso_uuid' => $this->desembolsoUuid,
            'folio' => $this->folio,
            'monto_neto_entregado' => $this->montoNeto,
            'credito_uuid' => $this->creditoUuid,
            'estado_credito' => $this->estadoCredito,
            'intento_uuid' => $this->intentoUuid,
            'clave_rastreo' => $this->claveRastreo,
            'observaciones' => $this->observaciones,
        ];
    }

    /**
     * @param  array<string, mixed>  $a
     */
    public static function desdeArreglo(array $a): self
    {
        /** @var list<array{codigo: string, mensaje: string}> $obs */
        $obs = $a['observaciones'] ?? [];

        return new self(
            (string) $a['solicitud_desembolso_uuid'], (string) $a['estado'],
            isset($a['desembolso_uuid']) ? (string) $a['desembolso_uuid'] : null,
            isset($a['folio']) ? (string) $a['folio'] : null,
            isset($a['monto_neto_entregado']) ? (string) $a['monto_neto_entregado'] : null,
            isset($a['credito_uuid']) ? (string) $a['credito_uuid'] : null,
            isset($a['estado_credito']) ? (string) $a['estado_credito'] : null,
            isset($a['intento_uuid']) ? (string) $a['intento_uuid'] : null,
            isset($a['clave_rastreo']) ? (string) $a['clave_rastreo'] : null,
            $obs,
        );
    }
}
