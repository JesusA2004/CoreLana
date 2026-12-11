<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Datos;

use App\Models\User;

/**
 * Cierre de sesión: conteo final por denominación. Si la diferencia excede la tolerancia de la
 * caja se exige autorizadoPor (supervisor distinto del cajero, caja.sesion.autorizar_cierre).
 * Todo el efectivo contado (menos el fondo fijo si la caja lo conserva) se ENTREGA a la
 * coordinadora indicada; conteoEntrega es el desglose de lo entregado (por omisión, el conteo
 * completo; obligatorio si la caja conserva fondo fijo).
 */
final readonly class DatosCierreSesion
{
    public function __construct(
        public User $usuario,
        public ConteoEfectivo $conteo,
        public ?User $autorizadoPor = null,
        public ?string $observaciones = null,
        public ?User $coordinadora = null,
        public ?ConteoEfectivo $conteoEntrega = null,
    ) {}
}
