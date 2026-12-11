<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Datos;

use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Pagos\Enums\CanalPago;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Cobro de campo del gestor (en línea o sincronizado desde offline). Contrato para Sincronización
 * (ManejadorOperacionOffline tipo 'pago'):
 *  - origenOfflineUuid = $operacion->uuid (idempotencia: el mismo uuid devuelve el mismo pago).
 *  - capturadoEn = hora del dispositivo; fechaValor = fecha de captura en la zona de la empresa.
 *  - ServicioPagos::registrarPagoCampo() persiste SIEMPRE el pago primero y luego intenta aplicarlo;
 *    nunca rechaza por negocio: devuelve ResultadoPago con estado aplicado | aplicado_con_observacion
 *    | en_revision y observaciones [{codigo, mensaje}].
 */
final readonly class DatosPagoCampo
{
    public function __construct(
        public mixed $monto,
        public CarbonImmutable|string $fechaValor,
        public User $operador,
        public string $origenOfflineUuid,
        public ?string $creditoUuid = null,
        public ?string $numeroContrato = null,
        public ?CarbonImmutable $capturadoEn = null,
        public ?int $dispositivoId = null,
        public ?string $cajaUuid = null,
        public string $medioCodigo = 'efectivo',
        public ?string $referenciaExterna = null,
        public string $operacion = 'pago_contrato',
        public EstrategiaExcedente $estrategiaExcedente = EstrategiaExcedente::PagoAdelantado,
        public ?string $folioTicket = null,
    ) {}

    public function solicitud(): SolicitudPago
    {
        return new SolicitudPago(
            canal: CanalPago::Campo,
            monto: $this->monto,
            fechaValor: $this->fechaValor,
            medioCodigo: $this->medioCodigo,
            operador: $this->operador,
            creditoUuid: $this->creditoUuid,
            numeroContrato: $this->numeroContrato,
            origenOfflineUuid: $this->origenOfflineUuid,
            capturadoEn: $this->capturadoEn,
            dispositivoId: $this->dispositivoId,
            cajaUuid: $this->cajaUuid,
            referenciaExterna: $this->referenciaExterna,
            operacion: $this->operacion,
            estrategiaExcedente: $this->estrategiaExcedente,
            folioTicket: $this->folioTicket,
        );
    }
}
