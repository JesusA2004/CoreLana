<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Escuchas;

use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;
use App\Dominios\Pagos\Datos\DatosPagoBancario;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Dominios\Tesoreria\Modelos\EstadoCuentaBancario;
use App\Dominios\Tesoreria\Modelos\MovimientoBancario;
use App\Dominios\Tesoreria\Servicios\GeneradorReferenciaPago;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;

/**
 * tesoreria.estado_cuenta_importado → registra como pago bancario cada abono cuya referencia es la
 * referencia de pago de un crédito (canal banco, medio deposito_referenciado). Idempotente por
 * evento y por movimiento bancario (único en pagos). Desactivable por empresa con la configuración
 * pagos.banco.registro_automatico = false. Los abonos sin referencia válida se quedan en Tesorería
 * para registro manual (POST /pagos/bancarios).
 */
final class RegistrarPagosReferenciados
{
    public function __construct(
        private readonly ServicioPagos $pagos,
        private readonly GeneradorReferenciaPago $referencias,
        private readonly ServicioConfiguracion $configuracion,
    ) {}

    public function handle(EventoOutbox $evento): void
    {
        if ($evento->tipo !== 'tesoreria.estado_cuenta_importado' || $evento->empresaId === null) {
            return;
        }
        if ($this->configuracion->obtener($evento->empresaId, 'pagos.banco.registro_automatico', true) === false) {
            return;
        }
        $estadoUuid = $evento->carga['estado_cuenta_uuid'] ?? null;
        if (! is_string($estadoUuid)) {
            return;
        }

        ProcesadorIdempotente::unaVez('pagos.pagos_referenciados', $evento->uuid, function () use ($estadoUuid): void {
            $estadoId = EstadoCuentaBancario::query()->where('uuid', $estadoUuid)->value('id');
            if ($estadoId === null) {
                return;
            }
            $movimientos = MovimientoBancario::query()->where('estado_cuenta_id', $estadoId)->where('abono', '>', 0)
                ->whereNotNull('referencia_normalizada')->orderBy('id')->get();
            foreach ($movimientos as $movimiento) {
                $referencia = $this->referencias->buscar((string) $movimiento->referencia_normalizada);
                if ($referencia === null || $referencia->referenciable_tipo !== 'credito') {
                    continue;
                }
                if (Pago::query()->where('movimiento_bancario_id', $movimiento->id)->exists()) {
                    continue;
                }
                $this->pagos->registrarPagoBancario(new DatosPagoBancario(movimientoBancarioUuid: $movimiento->uuid));
            }
        });
    }
}
