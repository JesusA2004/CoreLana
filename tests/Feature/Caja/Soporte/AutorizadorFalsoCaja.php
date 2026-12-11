<?php

namespace Tests\Feature\Caja\Soporte;

use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Autorizador de prueba: permite todo salvo lo configurado, registra las verificaciones y aplica
 * segregación (nadie aprueba lo propio) y límites por monto en verificarAprobacion().
 */
final class AutorizadorFalsoCaja implements Autorizador
{
    /** @var list<array{usuario: int, permiso: string, ambito: AmbitoOperacion|null, monto: string|null}> */
    public array $verificados = [];

    /** @var list<string> */
    public array $permisosDenegados = [];

    /** @var array<int, list<string>> usuario => permisos denegados */
    public array $denegadosPorUsuario = [];

    /** @var array<string, string> permiso => monto máximo */
    public array $limites = [];

    public function verificar(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
    {
        $this->verificados[] = ['usuario' => $usuario->id, 'permiso' => $permiso, 'ambito' => $ambito, 'monto' => $monto !== null ? (string) $monto : null];

        if (in_array($permiso, $this->permisosDenegados, true) || in_array($permiso, $this->denegadosPorUsuario[$usuario->id] ?? [], true)) {
            throw new AuthorizationException("Denegado: {$permiso}");
        }
        if ($monto !== null && isset($this->limites[$permiso]) && $monto->isGreaterThan(BigDecimal::of($this->limites[$permiso]))) {
            throw new AuthorizationException("Monto excede el límite de {$permiso}");
        }
    }

    public function puede(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): bool
    {
        try {
            $this->verificar($usuario, $permiso, $ambito, $monto);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    public function verificarAprobacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
    {
        if ($aprobador->id === $solicitanteId) {
            throw new AuthorizationException('Segregación: no puede aprobar lo propio.');
        }
        $this->verificar($aprobador, $permiso, $ambito, $monto);
    }

    /** @return list<string> */
    public function permisosVerificados(): array
    {
        return array_column($this->verificados, 'permiso');
    }
}
