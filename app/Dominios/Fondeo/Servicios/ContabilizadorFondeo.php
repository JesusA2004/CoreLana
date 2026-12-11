<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Servicios;

use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Fondeo\Modelos\DevengoInteresPasivo;
use App\Dominios\Fondeo\Modelos\DisposicionFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Modelos\PagoPasivo;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;

/**
 * Contabilización SÍNCRONA (dentro de la transacción de Fondeo) de los hechos del pasivo de fondeo.
 * Eventos (reglas: InstalarReglasFondeo): fondeo.disposicion, fondeo.pago_pasivo,
 * fondeo.interes_pasivo_devengado. Idempotente por (evento, uuid del hecho).
 */
final class ContabilizadorFondeo
{
    public function __construct(private readonly MotorContabilizacion $motor) {}

    public function disposicion(DisposicionFondeo $disposicion, FuenteFondeo $fuente, ?int $usuarioId): Poliza
    {
        return $this->motor->contabilizar(new EventoContable(
            empresaId: $disposicion->empresa_id,
            tipo: 'fondeo.disposicion',
            uuidOrigen: $disposicion->uuid,
            fechaContable: $disposicion->fecha_disposicion,
            importes: ['capital' => (string) $disposicion->monto, 'comision' => (string) $disposicion->comision],
            moneda: self::moneda($fuente),
            terceros: self::terceros($fuente, $disposicion->cuenta_bancaria_id),
            cuentas: ['banco' => (string) $disposicion->cuenta_contable_banco],
            concepto: mb_substr("Disposición {$disposicion->folio} de {$fuente->clave}", 0, 250),
            usuarioId: $usuarioId,
        ));
    }

    public function pago(PagoPasivo $pago, FuenteFondeo $fuente, ?int $usuarioId): Poliza
    {
        $interesNoDevengado = $pago->interes->minus($pago->interes_devengado_aplicado);

        return $this->motor->contabilizar(new EventoContable(
            empresaId: $pago->empresa_id,
            tipo: 'fondeo.pago_pasivo',
            uuidOrigen: $pago->uuid,
            fechaContable: $pago->fecha_pago,
            importes: [
                'capital' => (string) $pago->capital,
                'interes_devengado' => (string) $pago->interes_devengado_aplicado,
                'interes' => (string) $interesNoDevengado,
                'comision' => (string) $pago->comision,
            ],
            moneda: self::moneda($fuente),
            terceros: self::terceros($fuente, $pago->cuenta_bancaria_id),
            cuentas: ['banco' => (string) $pago->cuenta_contable_banco],
            concepto: mb_substr("Pago {$pago->folio} a {$fuente->clave}", 0, 250),
            usuarioId: $usuarioId,
        ));
    }

    public function devengo(DevengoInteresPasivo $devengo, DisposicionFondeo $disposicion, FuenteFondeo $fuente, ?int $usuarioId): ?Poliza
    {
        if ($devengo->monto->isZero()) {
            return null;
        }

        return $this->motor->contabilizar(new EventoContable(
            empresaId: $devengo->empresa_id,
            tipo: 'fondeo.interes_pasivo_devengado',
            uuidOrigen: $devengo->uuid,
            fechaContable: $devengo->fecha_hasta,
            importes: ['interes' => (string) $devengo->monto],
            moneda: self::moneda($fuente),
            terceros: self::terceros($fuente, null),
            concepto: mb_substr("Devengo interés {$disposicion->folio} al {$devengo->fecha_hasta->toDateString()}", 0, 250),
            usuarioId: $usuarioId,
        ));
    }

    /**
     * @return array<string, TerceroContable>
     */
    private static function terceros(FuenteFondeo $fuente, ?int $cuentaBancariaId): array
    {
        $tercero = new TerceroContable('fuente_fondeo', $fuente->id, $fuente->uuid);
        $terceros = ['principal' => $tercero, 'fuente_fondeo' => $tercero];
        if ($cuentaBancariaId !== null) {
            $uuid = CuentaBancaria::query()->whereKey($cuentaBancariaId)->value('uuid');
            $terceros['banco'] = new TerceroContable('cuenta_bancaria', $cuentaBancariaId, is_string($uuid) ? $uuid : null);
        }

        return $terceros;
    }

    private static function moneda(FuenteFondeo $fuente): string
    {
        return $fuente->moneda;
    }
}
