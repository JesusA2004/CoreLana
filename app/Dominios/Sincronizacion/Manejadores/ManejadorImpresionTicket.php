<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Manejadores;

use App\Dominios\Sincronizacion\Contratos\ManejadorOperacionOffline;
use App\Dominios\Sincronizacion\Datos\ResultadoAplicacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Dominios\Sincronizacion\Servicios\ServicioImpresiones;

/**
 * Tipo "impresion_ticket": registra la impresión/reimpresión en bitacora_impresiones (misma forma que
 * POST /sincronizacion/impresiones; carga.uuid_cliente opcional, por omisión el de la operación).
 */
final class ManejadorImpresionTicket implements ManejadorOperacionOffline
{
    public function __construct(private readonly ServicioImpresiones $impresiones) {}

    public function tipo(): string
    {
        return 'impresion_ticket';
    }

    public function reglas(): array
    {
        return ['uuid_cliente' => ['nullable', 'uuid']] + array_diff_key(ServicioImpresiones::REGLAS, ['uuid_cliente' => true]);
    }

    public function aplicar(OperacionOffline $operacion): ResultadoAplicacionOffline
    {
        $datos = $operacion->carga + ['uuid_cliente' => $operacion->uuid_cliente];
        $datos['uuid_cliente'] ??= $operacion->uuid_cliente;

        $r = $this->impresiones->registrar($operacion->usuario, $operacion->dispositivo, $datos);

        return ResultadoAplicacionOffline::aplicada(['impresion_uuid' => $r['servidor_uuid']]);
    }
}
