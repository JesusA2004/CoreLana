<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de negocio de Caja violada. Código estable `caja.<motivo>`; HTTP 422 (409 en conflictos de
 * estado/concurrencia). Los dominios que llaman a ServicioCaja deben dejar que la excepción
 * revierta SU transacción.
 */
final class ErrorCaja extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'caja.'.$motivo, $mensaje, $detalles);
    }

    public static function sesionNoAbierta(string $estado): self
    {
        return new self('sesion_no_abierta', "La sesión de caja no admite movimientos (estado: {$estado}).", ['estado' => $estado], 409);
    }

    public static function efectivoInsuficiente(string $disponible, string $solicitado): self
    {
        return new self('efectivo_insuficiente', "Efectivo insuficiente en caja: disponible {$disponible}, solicitado {$solicitado}.", [
            'disponible' => $disponible,
            'solicitado' => $solicitado,
        ]);
    }
}
