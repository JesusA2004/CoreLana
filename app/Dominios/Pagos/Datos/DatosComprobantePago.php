<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Datos;

/**
 * Contrato de datos del comprobante de pago para tickets (ADR 0007, dominio Impresión) y el recibo.
 * Las llaves de aArreglo() coinciden con la lista blanca de variables del ticket
 * (resources/js/lib/ticket/catalogo-variables.json): empresa.nombre, sucursal.nombre, gestor.nombre,
 * cliente.nombre_corto, credito.numero_contrato, pago.monto, pago.excedente, saldo.antes,
 * saldo.despues, saldo.provisional, proximo_pago.fecha, proximo_pago.monto, folio, fecha_hora,
 * reimpresion.numero, referencia_pago, cuenta_deposito.banco, cuenta_deposito.clabe_enmascarada,
 * qr.url_validacion y la colección desglose [{concepto, monto}].
 *
 * Montos como cadena decimal ("1234.50"); fechas Y-m-d; fecha_hora en la zona de la empresa.
 * provisional = true cuando el pago aún no se aplica (saldo después = antes − monto, sin prelación).
 * Nunca incluye PII completa (CURP/RFC) ni datos bancarios del cliente.
 */
final readonly class DatosComprobantePago
{
    /**
     * @param  array<string, mixed>  $empresa
     * @param  list<array{concepto: string, monto: string}>  $desglose
     */
    public function __construct(
        public array $empresa,
        public ?string $sucursal,
        public ?string $gestor,
        public ?string $clienteNombreCorto,
        public ?string $numeroContrato,
        public ?string $creditoUuid,
        public ?string $pagoUuid,
        public ?string $pagoFolio,
        public string $monto,
        public string $excedente,
        public ?string $estado,
        public string $saldoAntes,
        public string $saldoDespues,
        public bool $provisional,
        public ?string $proximoPagoFecha,
        public ?string $proximoPagoMonto,
        public ?string $folio,
        public string $fechaHora,
        public ?int $reimpresion,
        public ?string $referenciaPago,
        public ?string $bancoDeposito,
        public ?string $clabeEnmascarada,
        public ?string $urlValidacion,
        public array $desglose,
        public bool $simulacion = false,
    ) {}

    /** @return array<string, mixed> */
    public function aArreglo(): array
    {
        return [
            'empresa' => $this->empresa,
            'sucursal' => ['nombre' => $this->sucursal],
            'gestor' => ['nombre' => $this->gestor],
            'cliente' => ['nombre_corto' => $this->clienteNombreCorto],
            'credito' => ['numero_contrato' => $this->numeroContrato, 'uuid' => $this->creditoUuid],
            'pago' => [
                'uuid' => $this->pagoUuid, 'folio' => $this->pagoFolio, 'monto' => $this->monto,
                'excedente' => $this->excedente, 'estado' => $this->estado,
            ],
            'saldo' => ['antes' => $this->saldoAntes, 'despues' => $this->saldoDespues, 'provisional' => $this->provisional],
            'proximo_pago' => ['fecha' => $this->proximoPagoFecha, 'monto' => $this->proximoPagoMonto],
            'folio' => $this->folio,
            'fecha_hora' => $this->fechaHora,
            'reimpresion' => ['numero' => $this->reimpresion],
            'referencia_pago' => $this->referenciaPago,
            'cuenta_deposito' => ['banco' => $this->bancoDeposito, 'clabe_enmascarada' => $this->clabeEnmascarada],
            'qr' => ['url_validacion' => $this->urlValidacion],
            'desglose' => $this->desglose,
            'simulacion' => $this->simulacion,
        ];
    }
}
