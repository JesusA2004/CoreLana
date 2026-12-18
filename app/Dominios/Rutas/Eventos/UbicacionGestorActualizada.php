<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Eventos;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Difusión en vivo de la última posición de un gestor (mapa del centro de operación).
 *
 * Canal privado por empresa y sucursal: `empresas.{empresa_uuid}.sucursales.{sucursal_uuid}.rastreo`
 * (autorización en CanalRastreoSucursal: permiso rutas.ubicacion.ver_equipo sobre esa sucursal).
 * Sale DESPUÉS del commit, en la cola `geolocalizacion`, a lo más una vez por gestor cada
 * rutas.rastreo.segundos_difusion_minima (ServicioRastreo). Funciona con el broadcaster log/null en
 * local y con Reverb en infraestructura Linux; la página consulta /rutas/jornadas/en-vivo como respaldo.
 * Solo identificadores públicos (uuid) y la posición: nunca PII adicional.
 */
final class UbicacionGestorActualizada implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public string $queue = 'geolocalizacion';

    /**
     * @param  array<string, mixed>  $posicion
     */
    public function __construct(
        public readonly string $empresaUuid,
        public readonly string $sucursalUuid,
        public readonly array $posicion,
    ) {}

    public static function canal(string $empresaUuid, string $sucursalUuid): string
    {
        return "empresas.{$empresaUuid}.sucursales.{$sucursalUuid}.rastreo";
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(self::canal($this->empresaUuid, $this->sucursalUuid))];
    }

    public function broadcastAs(): string
    {
        return 'rutas.ubicacion_actualizada';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->posicion;
    }
}
