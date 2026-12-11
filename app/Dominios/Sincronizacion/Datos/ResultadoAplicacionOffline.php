<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Datos;

use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use InvalidArgumentException;

/**
 * Resultado que devuelve un ManejadorOperacionOffline.
 *
 *  - aplicada: la operación tuvo efecto completo.
 *  - aplicada_con_observacion: tuvo efecto, pero con algo que el supervisor debe saber (excedente a saldo a favor,
 *    caja cerrada ⇒ efectivo por aplicar, crédito reestructurado ⇒ versión vigente, visita fuera de radio…).
 *  - en_revision: NO tuvo efecto todavía; queda para el supervisor (con alerta). Nunca se descarta.
 *
 * observaciones: list<{codigo, mensaje}> (sin PII). referencias: uuids del servidor creados/afectados
 * (p. ej. ['pago_uuid' => '…', 'recibo_uuid' => '…']).
 */
final readonly class ResultadoAplicacionOffline
{
    /**
     * @param  list<array{codigo: string, mensaje: string}>  $observaciones
     * @param  array<string, string>  $referencias
     */
    public function __construct(
        public EstadoOperacionOffline $estado,
        public array $observaciones = [],
        public array $referencias = [],
    ) {
        if (! in_array($estado, [EstadoOperacionOffline::Aplicada, EstadoOperacionOffline::AplicadaConObservacion, EstadoOperacionOffline::EnRevision], true)) {
            throw new InvalidArgumentException('Un manejador solo puede devolver aplicada, aplicada_con_observacion o en_revision.');
        }

        if ($estado !== EstadoOperacionOffline::Aplicada && $observaciones === []) {
            throw new InvalidArgumentException('Los estados con observación o en revisión requieren al menos una observación.');
        }
    }

    /**
     * @param  array<string, string>  $referencias
     */
    public static function aplicada(array $referencias = []): self
    {
        return new self(EstadoOperacionOffline::Aplicada, [], $referencias);
    }

    /**
     * @param  array<string, string>  $referencias
     */
    public static function conObservacion(string $codigo, string $mensaje, array $referencias = []): self
    {
        return new self(EstadoOperacionOffline::AplicadaConObservacion, [['codigo' => $codigo, 'mensaje' => $mensaje]], $referencias);
    }

    /**
     * @param  array<string, string>  $referencias
     */
    public static function enRevision(string $codigo, string $mensaje, array $referencias = []): self
    {
        return new self(EstadoOperacionOffline::EnRevision, [['codigo' => $codigo, 'mensaje' => $mensaje]], $referencias);
    }
}
