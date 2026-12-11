<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Datos;

use App\Models\User;

/**
 * Apertura de sesión. El fondo esperado lo determina el servidor (efectivo contado al último
 * cierre de la caja, o su fondo_fijo si nunca se ha operado); el conteo lo captura el cajero.
 * Si no coinciden se exige autorizadoPor (supervisor distinto, caja.sesion.autorizar_apertura).
 */
final readonly class DatosAperturaSesion
{
    public function __construct(
        public string $cajaUuid,
        public User $usuario,
        public ConteoEfectivo $conteo,
        public ?int $dispositivoId = null,
        public ?string $latitud = null,
        public ?string $longitud = null,
        public ?User $autorizadoPor = null,
        public ?string $observaciones = null,
    ) {}
}
