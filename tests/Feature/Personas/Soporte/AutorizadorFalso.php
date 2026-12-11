<?php

namespace Tests\Feature\Personas\Soporte;

use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Autorizador de prueba: permite todo salvo los permisos denegados y aplica la
 * segregación de funciones (nadie aprueba lo propio). Registra lo verificado.
 */
final class AutorizadorFalso implements Autorizador
{
    /** @var list<string> */
    public array $verificados = [];

    /**
     * @param  list<string>  $denegados
     */
    public function __construct(public array $denegados = []) {}

    public function verificar(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
    {
        $this->verificados[] = $permiso;
        if (in_array($permiso, $this->denegados, true)) {
            throw new AuthorizationException("Sin permiso {$permiso}");
        }
    }

    public function puede(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): bool
    {
        return ! in_array($permiso, $this->denegados, true);
    }

    public function verificarAprobacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
    {
        if ($aprobador->id === $solicitanteId) {
            throw new AuthorizationException('Segregación: no puede aprobar lo propio.');
        }
        $this->verificar($aprobador, $permiso, $ambito, $monto);
    }
}
