<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Escuchas;

use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Caja\Servicios\ServicioCicloCaja;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\EventoOutbox;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Outbox\ProcesadorIdempotente;
use Illuminate\Support\Facades\DB;

/**
 * seguridad.usuario_dado_de_baja → las sesiones de caja que el usuario dejó abiertas (ADR 0006: nunca se
 * pierde efectivo):
 *  - Sin movimientos y sin efectivo: se CANCELAN (la caja queda libre para su siguiente encargado).
 *  - Con movimientos o efectivo: pasan a `en_corte` (ya no admiten operaciones normales; un cobro de campo
 *    entraría a continuidad) y quedan en la bandeja de revisiones (caja.sesion_por_baja) para que el
 *    gerente, con caja.sesion.operar_otras, cuente el efectivo, lo entregue a la coordinadora y cierre.
 *    Nada se descarta: el efectivo esperado queda registrado en el evento y en la auditoría.
 * Las sesiones pendientes de entrega ya tienen su entrega registrada y no se tocan.
 */
final class AtenderSesionesPorBaja
{
    public const CONSUMIDOR = 'caja.sesiones_por_baja';

    public function __construct(
        private readonly ServicioCaja $caja,
        private readonly ServicioSesionesCaja $sesiones,
        private readonly ServicioCicloCaja $ciclo,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    public function handle(EventoOutbox $evento): void
    {
        if ($evento->tipo !== 'seguridad.usuario_dado_de_baja' || $evento->empresaId === null) {
            return;
        }
        $usuarioId = $evento->carga['usuario_id'] ?? null;
        if (! is_int($usuarioId) && ! (is_string($usuarioId) && ctype_digit($usuarioId))) {
            return;
        }

        ProcesadorIdempotente::unaVez(self::CONSUMIDOR, $evento->uuid, function () use ($usuarioId): void {
            $usuario = User::query()->find((int) $usuarioId);
            if ($usuario === null) {
                return;
            }
            $vivas = SesionCaja::query()->where('usuario_id', $usuario->id)
                ->whereIn('estado', [EstadoSesionCaja::Abierta->value, EstadoSesionCaja::EnCorte->value])
                ->orderBy('id')->pluck('uuid');
            foreach ($vivas as $uuid) {
                $this->atender((string) $uuid, $usuario);
            }
        });
    }

    private function atender(string $sesionUuid, User $usuario): void
    {
        DB::transaction(function () use ($sesionUuid, $usuario): void {
            $sesion = $this->caja->bloquearSesion($sesionUuid);
            if (! in_array($sesion->estado, [EstadoSesionCaja::Abierta, EstadoSesionCaja::EnCorte], true)) {
                return;
            }
            /** @var Caja $caja */
            $caja = $this->caja->caja($sesion);
            $efectivo = $this->caja->saldoEfectivo($sesion);
            $conMovimientos = MovimientoCaja::query()->where('sesion_id', $sesion->id)->where('tipo', '<>', TipoMovimientoCaja::FondoInicial->value)->exists();

            if ($sesion->estado === EstadoSesionCaja::Abierta && ! $conMovimientos && ! $efectivo->isPositive()) {
                $this->sesiones->cancelar($sesion->uuid, $usuario, 'Baja del usuario: sesión sin movimientos');

                return;
            }

            if ($sesion->estado === EstadoSesionCaja::Abierta) {
                $this->ciclo->transicion($sesion, EstadoSesionCaja::EnCorte, $usuario, 'Baja del usuario: pendiente de conteo, entrega y cierre por el gerente');
            }
            $this->auditoria->registrar('caja.sesion.retenida_por_baja', $sesion, ['estado' => 'abierta'], ['estado' => $sesion->estado->value], [
                'efectivo_esperado' => (string) $efectivo, 'usuario_uuid' => $usuario->uuid,
            ]);
            $this->outbox->registrar('caja.sesion_retenida_por_baja', 'sesion_caja', $sesion->id, [
                'sesion' => $sesion->uuid, 'caja' => $caja->uuid, 'usuario' => $usuario->uuid, 'efectivo_esperado' => (string) $efectivo,
            ]);
        });
    }
}
