<?php

namespace App\Dominios\Tesoreria\Enums;

use App\Dominios\Tesoreria\Permisos;

/**
 * Fondeo (tesorería → sucursal/caja/cuenta) o remesa (sucursal/caja → banco).
 * Comparten máquina de estados; difieren en permisos y nombres de eventos.
 */
enum TipoTraslado: string
{
    case Fondeo = 'fondeo';
    case Remesa = 'remesa';

    public function permiso(string $accion): string
    {
        return Permisos::traslado($this, $accion);
    }

    /**
     * Nombre del evento (outbox y contabilidad) que produce una acción:
     *   fondeo: fondeo_solicitado, fondeo_autorizado, fondeo_enviado, fondeo_recibido, fondeo_rechazado, fondeo_cancelado
     *   remesa: remesa_registrada, remesa_autorizada, remesa_enviada, remesa_confirmada, remesa_rechazada, remesa_cancelada
     */
    public function evento(string $accion): string
    {
        $hecho = match ([$this, $accion]) {
            [self::Fondeo, 'solicitar'] => 'solicitado',
            [self::Fondeo, 'autorizar'] => 'autorizado',
            [self::Fondeo, 'enviar'] => 'enviado',
            [self::Fondeo, 'confirmar_recepcion'] => 'recibido',
            [self::Fondeo, 'rechazar'] => 'rechazado',
            [self::Fondeo, 'cancelar'] => 'cancelado',
            [self::Remesa, 'solicitar'] => 'registrada',
            [self::Remesa, 'autorizar'] => 'autorizada',
            [self::Remesa, 'enviar'] => 'enviada',
            [self::Remesa, 'confirmar_recepcion'] => 'confirmada',
            [self::Remesa, 'rechazar'] => 'rechazada',
            [self::Remesa, 'cancelar'] => 'cancelada',
            default => throw new \InvalidArgumentException("Acción de traslado desconocida: {$accion}"),
        };

        return 'tesoreria.'.$this->value.'_'.$hecho;
    }

    public function serieFolio(): string
    {
        return $this->value;
    }

    public function prefijoFolio(): string
    {
        return $this === self::Fondeo ? 'FON-' : 'REM-';
    }
}
