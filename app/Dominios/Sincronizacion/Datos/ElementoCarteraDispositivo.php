<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Datos;

use App\Nucleo\Dinero\Decimal;
use InvalidArgumentException;

/**
 * Cuenta de la cartera asignada que viaja al dispositivo del gestor (sección "cartera").
 *
 * Minimización de PII (contrato para Créditos/Personas):
 *  - nombreCorto: nombre de pila + inicial del primer apellido ("Juan P."). Usar nombreCorto().
 *  - telefonoEnmascarado: solo los últimos 4 dígitos ("******1234"). Usar enmascararTelefono().
 *  - NUNCA: CURP, RFC, identificaciones, datos bancarios del cliente, domicilio completo (solo coordenada y
 *    referencia breve para llegar), correo.
 *  - Montos como cadenas decimales de 2 posiciones; el saldo es un dato de CORTE (datoCorteEn) para el ticket
 *    provisional, nunca autoridad de cálculo.
 */
final readonly class ElementoCarteraDispositivo
{
    public string $saldoTotal;

    public string $saldoExigible;

    public string $cuotaMonto;

    public function __construct(
        public string $creditoUuid,
        public string $numeroContrato,
        public string $clienteUuid,
        public string $nombreCorto,
        public string $sucursalUuid,
        public string $estadoCredito,
        string $saldoTotal,
        string $saldoExigible,
        string $cuotaMonto,
        public ?string $proximaFechaPago,
        public int $diasAtraso,
        public string $datoCorteEn,
        public ?string $rutaUuid = null,
        public ?string $productoNombre = null,
        public ?string $referenciaPago = null,
        public ?string $telefonoEnmascarado = null,
        public ?string $domicilioUuid = null,
        public ?float $latitud = null,
        public ?float $longitud = null,
        public ?string $referenciaDomicilio = null,
        public ?string $grupoUuid = null,
        /** @var array<string, string> categoría de concepto => saldo (cadena decimal), dato de corte */
        public array $saldosPorConcepto = [],
    ) {
        if (mb_strlen($nombreCorto) > 60) {
            throw new InvalidArgumentException('nombreCorto debe ser corto (nombre + inicial).');
        }

        $this->saldoTotal = Decimal::texto($saldoTotal);
        $this->saldoExigible = Decimal::texto($saldoExigible);
        $this->cuotaMonto = Decimal::texto($cuotaMonto);
    }

    public static function nombreCorto(string $nombre, ?string $primerApellido): string
    {
        $pila = trim((string) strtok(trim($nombre), ' '));
        $inicial = $primerApellido !== null && trim($primerApellido) !== '' ? ' '.mb_strtoupper(mb_substr(trim($primerApellido), 0, 1)).'.' : '';

        return $pila.$inicial;
    }

    public static function enmascararTelefono(?string $telefono): ?string
    {
        $digitos = preg_replace('/\D/', '', (string) $telefono) ?? '';

        return $digitos === '' ? null : str_repeat('*', max(0, strlen($digitos) - 4)).substr($digitos, -4);
    }

    public function clave(): string
    {
        return 'credito:'.$this->creditoUuid;
    }

    /**
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'credito_uuid' => $this->creditoUuid,
            'numero_contrato' => $this->numeroContrato,
            'cliente_uuid' => $this->clienteUuid,
            'nombre_corto' => $this->nombreCorto,
            'telefono_enmascarado' => $this->telefonoEnmascarado,
            'sucursal_uuid' => $this->sucursalUuid,
            'ruta_uuid' => $this->rutaUuid,
            'grupo_uuid' => $this->grupoUuid,
            'producto_nombre' => $this->productoNombre,
            'estado_credito' => $this->estadoCredito,
            'saldo_total' => $this->saldoTotal,
            'saldo_exigible' => $this->saldoExigible,
            'cuota_monto' => $this->cuotaMonto,
            'proxima_fecha_pago' => $this->proximaFechaPago,
            'dias_atraso' => $this->diasAtraso,
            'referencia_pago' => $this->referenciaPago,
            'domicilio_uuid' => $this->domicilioUuid,
            'latitud' => $this->latitud,
            'longitud' => $this->longitud,
            'referencia_domicilio' => $this->referenciaDomicilio,
            'saldos_por_concepto' => $this->saldosPorConcepto,
            'dato_corte_en' => $this->datoCorteEn,
        ];
    }
}
