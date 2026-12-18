<?php

use App\Dominios\Desembolsos\Enums\EstadoIntentoDesembolso;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Modelos\IntentoDesembolso;
use App\Dominios\Desembolsos\Permisos;
use App\Dominios\Desembolsos\Servicios\ServicioDispersion;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;

require_once __DIR__.'/Soporte/apoyo.php';

/*
 * Confirmar / consultar / importar la confirmación de una dispersión verifica el permiso en el
 * ÁMBITO de la sucursal de cada solicitud (antes solo a nivel empresa).
 */
beforeEach(function () {
    $this->c = prepararDesembolsos($this);
    $this->cuenta = cuentaBancariaDesembolsos();
});

/** Autorizador que niega $permiso cuando el ámbito es la sucursal $sucursalId (delegando el resto). */
function autorizadorSinSucursal(Autorizador $base, string $permiso, int $sucursalId): Autorizador
{
    return new class($base, $permiso, $sucursalId) implements Autorizador
    {
        public function __construct(private Autorizador $base, private string $permiso, private int $sucursalId) {}

        public function verificar(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
        {
            if (! $this->puede($usuario, $permiso, $ambito, $monto)) {
                throw new AuthorizationException("Denegado en la sucursal: {$permiso}");
            }
        }

        public function puede(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): bool
        {
            if ($permiso === $this->permiso && $ambito?->sucursalId === $this->sucursalId) {
                return false;
            }

            return $this->base->puede($usuario, $permiso, $ambito, $monto);
        }

        public function verificarAprobacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
        {
            if ($aprobador->id === $solicitanteId) {
                throw new AuthorizationException('Segregación de funciones.');
            }
            $this->verificar($aprobador, $permiso, $ambito, $monto);
        }
    };
}

it('sin el permiso en la sucursal de la solicitud no se confirma, consulta ni importa su línea', function () {
    $a = autorizadaSpei($this->c, [], $this->cuenta);
    $b = autorizadaSpei($this->c, ['monto' => '5000.00'], $this->cuenta);
    app(ServicioDispersion::class)->exportarLayout($this->cuenta->uuid, [$a->uuid, $b->uuid], $this->c['cajero'], claveIdempotencia());
    $ia = IntentoDesembolso::query()->where('solicitud_desembolso_id', $a->id)->sole();
    $ib = IntentoDesembolso::query()->where('solicitud_desembolso_id', $b->id)->sole();

    app()->instance(Autorizador::class, autorizadorSinSucursal(app(Autorizador::class), Permisos::CONFIRMAR_DISPERSION, $a->sucursal_id));
    $dispersion = app(ServicioDispersion::class);

    expect(fn () => $dispersion->confirmarManual($ia, $this->c['cajero'], true, 'BNK1', null))->toThrow(AuthorizationException::class)
        ->and(fn () => $dispersion->consultarIntento($ia, $this->c['cajero']))->toThrow(AuthorizationException::class);

    $resumen = $dispersion->importarConfirmacion("{$ia->referencia_envio}|liquidada|BNK1|2026-01-10|\n{$ib->referencia_envio}|devuelta||2026-01-10|Cuenta cancelada\n", $this->c['cajero'], claveIdempotencia());
    expect($resumen['procesadas'])->toBe(0)
        ->and(array_column($resumen['errores'], 'error'))->toBe(['sin_permiso', 'sin_permiso'])
        ->and($ia->fresh()->estado)->toBe(EstadoIntentoDesembolso::PendienteConfirmacion)
        ->and($a->fresh()->estado)->toBe(EstadoSolicitudDesembolso::EnProceso);
});
