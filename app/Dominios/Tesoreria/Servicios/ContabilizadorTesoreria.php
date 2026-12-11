<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Contabilidad\Datos\DimensionesContables;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Excepciones\ReglaContableNoEncontrada;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Tesoreria\Enums\DestinoFondeo;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\Fondeo;
use App\Dominios\Tesoreria\Modelos\Remesa;
use App\Dominios\Tesoreria\Modelos\TrasladoTesoreria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonImmutable;

/**
 * Contabilización síncrona de fondeos y remesas con MotorContabilizacion (misma transacción).
 *
 * Eventos (concepto único `importe`):
 *   tesoreria.fondeo_enviado     cargo 1.1.03 Efectivo en tránsito      / abono @banco_origen
 *   tesoreria.fondeo_recibido    cargo @destino (caja 1.1.01 o banco)   / abono 1.1.03
 *   tesoreria.remesa_enviada     cargo 1.1.03                           / abono @origen (caja 1.1.01)
 *   tesoreria.remesa_confirmada  cargo @banco_destino                   / abono 1.1.03
 * Variables de cuenta: código contable de la cuenta bancaria (cuentas_bancarias.cuenta_contable_id).
 * Terceros: principal = fondeo|remesa; banco_origen/banco_destino = cuenta_bancaria; destino/origen = caja|sucursal.
 *
 * Si la empresa aún no tiene regla para el evento, NO se omite en silencio: se registra el evento
 * outbox `tesoreria.contabilizacion_pendiente` con todo el contenido del EventoContable para que
 * Contabilidad lo contabilice cuando instale la regla. Con regla, cualquier error contable revierte
 * la operación de tesorería.
 */
final class ContabilizadorTesoreria
{
    /** Cuentas del catálogo base usadas cuando la operación no trae una cuenta contable específica. */
    private const CUENTA_CAJA = '1.1.01';

    private const CUENTA_BANCOS = '1.1.02';

    public function __construct(
        private readonly MotorContabilizacion $motor,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @return array{estado: string, poliza_uuid: string|null, evento: string}
     */
    public function contabilizar(string $tipoEvento, TrasladoTesoreria $traslado, CarbonImmutable $fecha, ?int $usuarioId): array
    {
        $evento = $this->evento($tipoEvento, $traslado, $fecha, $usuarioId);

        try {
            $this->motor->resolverRegla($evento);
        } catch (ReglaContableNoEncontrada) {
            $this->outbox->registrar('tesoreria.contabilizacion_pendiente', $traslado->tipoTraslado()->value, $traslado->id, [
                'evento_contable' => $evento->contenidoCanonico() + ['concepto' => $evento->concepto, 'usuario_id' => $usuarioId],
                'motivo' => 'sin_regla',
            ]);

            return ['estado' => 'pendiente', 'poliza_uuid' => null, 'evento' => $tipoEvento];
        }

        $poliza = $this->motor->contabilizar($evento);

        return ['estado' => 'contabilizado', 'poliza_uuid' => $poliza->uuid, 'evento' => $tipoEvento];
    }

    public function evento(string $tipoEvento, TrasladoTesoreria $traslado, CarbonImmutable $fecha, ?int $usuarioId): EventoContable
    {
        $terceros = ['principal' => new TerceroContable($traslado->tipoTraslado()->value, $traslado->id, $traslado->uuid)];
        $cuentas = [];

        if ($traslado instanceof Fondeo) {
            $origen = CuentaBancaria::query()->findOrFail($traslado->cuenta_bancaria_origen_id);
            $terceros['banco_origen'] = new TerceroContable('cuenta_bancaria', $origen->id, $origen->uuid);
            $this->agregarCodigo($cuentas, 'banco_origen', $origen);

            if ($traslado->destino_tipo === DestinoFondeo::CuentaBancaria) {
                $destino = CuentaBancaria::query()->findOrFail($traslado->destino_cuenta_bancaria_id);
                $terceros['destino'] = new TerceroContable('cuenta_bancaria', $destino->id, $destino->uuid);
                $this->agregarCodigo($cuentas, 'destino', $destino);
            } elseif ($traslado->destino_tipo === DestinoFondeo::Caja) {
                $terceros['destino'] = new TerceroContable('caja', $traslado->destino_caja_id, $traslado->destino_caja_uuid);
                $cuentas['destino'] = self::CUENTA_CAJA;
            } else {
                $terceros['destino'] = new TerceroContable('sucursal', $traslado->destino_sucursal_id);
                $cuentas['destino'] = self::CUENTA_CAJA;
            }
        } elseif ($traslado instanceof Remesa) {
            $destino = CuentaBancaria::query()->findOrFail($traslado->destino_cuenta_bancaria_id);
            $terceros['banco_destino'] = new TerceroContable('cuenta_bancaria', $destino->id, $destino->uuid);
            $this->agregarCodigo($cuentas, 'banco_destino', $destino);
            $terceros['origen'] = $traslado->origen_caja_uuid !== null
                ? new TerceroContable('caja', $traslado->origen_caja_id, $traslado->origen_caja_uuid)
                : new TerceroContable('sucursal', $traslado->origen_sucursal_id);
        }

        return new EventoContable(
            empresaId: $traslado->empresa_id,
            tipo: $tipoEvento,
            uuidOrigen: $traslado->uuid,
            fechaContable: $fecha,
            importes: ['importe' => (string) $traslado->monto],
            moneda: $traslado->moneda,
            dimensiones: new DimensionesContables(sucursalId: $traslado->sucursalAmbito()),
            terceros: $terceros,
            cuentas: $cuentas,
            concepto: ($traslado instanceof Fondeo ? 'Fondeo ' : 'Remesa ').$traslado->folio,
            usuarioId: $usuarioId,
        );
    }

    /**
     * @param  array<string, string>  $cuentas
     */
    private function agregarCodigo(array &$cuentas, string $variable, CuentaBancaria $cuenta): void
    {
        // Sin cuenta contable específica se usa la cuenta genérica de Bancos del catálogo base.
        $cuentas[$variable] = self::CUENTA_BANCOS;
        if ($cuenta->cuenta_contable_id === null) {
            return;
        }
        $codigo = CuentaContable::query()->whereKey($cuenta->cuenta_contable_id)->value('codigo');
        if (is_string($codigo)) {
            $cuentas[$variable] = $codigo;
        }
    }
}
