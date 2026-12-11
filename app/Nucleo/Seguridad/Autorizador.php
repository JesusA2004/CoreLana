<?php

namespace App\Nucleo\Seguridad;

use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Contrato de autorización de negocio. Implementación: dominio Seguridad.
 *
 * verificar() lanza AuthorizationException (403) si falla cualquiera de:
 *  1. El usuario tiene el permiso en la empresa en contexto.
 *  2. Alguna asignación organizacional activa del usuario cubre el ámbito.
 *  3. El monto (si aplica) no excede su límite de autorización para ese permiso.
 *  4. Restricciones vigentes (usuario bloqueado, horario, dispositivo) lo permiten.
 *
 * La segregación de funciones (no aprobar lo propio) y la autorización dual se
 * validan con verificarAprobacion() en los flujos de aprobación.
 */
interface Autorizador
{
    /**
     * @throws AuthorizationException
     */
    public function verificar(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void;

    public function puede(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): bool;

    /**
     * Verifica que $aprobador pueda aprobar una operación iniciada por $solicitanteId
     * (segregación de funciones + permiso + ámbito + monto).
     *
     * @throws AuthorizationException
     */
    public function verificarAprobacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void;
}
