<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Enums\EstadoDiferenciaCaja;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\OrigenDiferencia;
use App\Dominios\Caja\Enums\TipoArqueo;
use App\Dominios\Caja\Enums\TipoDiferencia;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\ArqueoCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\DiferenciaCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Permisos;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Diferencias de caja (sobrante/faltante).
 *
 * Al REGISTRARSE se escribe el movimiento de ajuste (ajuste_sobrante / ajuste_faltante) para que el
 * saldo esperado de la sesión refleje el efectivo físico. El flujo posterior es
 * registrada → justificada → autorizada → contabilizada (caja.diferencia, en la misma transacción
 * que la autorización). Segregación: ni el cajero responsable ni quien registró pueden autorizar.
 */
final class ServicioDiferenciasCaja
{
    public function __construct(
        private readonly ServicioCaja $caja,
        private readonly ContabilizadorCaja $contabilizador,
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @internal Con la sesión YA bloqueada (apertura, cierre o desde arqueo).
     */
    public function registrarDesdeConteo(SesionCaja $sesion, Caja $caja, ArqueoCaja $arqueo, OrigenDiferencia $origen, BigDecimal $diferencia, User $usuario): DiferenciaCaja
    {
        $tipo = $diferencia->isPositive() ? TipoDiferencia::Sobrante : TipoDiferencia::Faltante;
        $monto = $diferencia->abs();
        $uuid = (string) Str::uuid7();

        $ajuste = $this->caja->insertarMovimiento($sesion, $caja, $tipo->tipoMovimiento(), $tipo->tipoMovimiento()->naturaleza() ?? throw new \LogicException('naturaleza'), MedioCaja::Efectivo, $monto, $usuario, [
            'origen_tipo' => 'diferencia_caja',
            'origen_uuid' => $uuid,
            'concepto' => "Ajuste por {$tipo->value} ({$origen->value})",
        ]);

        $registro = new DiferenciaCaja([
            'sesion_id' => $sesion->id,
            'caja_id' => $caja->id,
            'arqueo_id' => $arqueo->id,
            'origen' => $origen,
            'tipo' => $tipo,
            'monto' => $monto,
            'estado' => EstadoDiferenciaCaja::Registrada,
            'responsable_usuario_id' => $sesion->usuario_id,
            'registrada_por' => $usuario->id,
            'registrada_en' => Carbon::now(),
            'movimiento_ajuste_id' => $ajuste->id,
        ]);
        $registro->uuid = $uuid;
        $registro->save();

        $this->auditoria->registrar('caja.diferencia.registrar', $registro, null, [
            'tipo' => $tipo->value, 'monto' => (string) $monto, 'origen' => $origen->value,
        ]);
        $this->outbox->registrar('caja.diferencia_registrada', 'sesion_caja', $sesion->id, [
            'diferencia' => $uuid, 'caja' => $caja->uuid, 'tipo' => $tipo->value, 'monto' => (string) $monto,
        ]);

        return $registro;
    }

    /** Registra la diferencia detectada en un arqueo parcial (una sola vez por arqueo). */
    public function registrarDesdeArqueo(string $arqueoUuid, User $usuario): DiferenciaCaja
    {
        return DB::transaction(function () use ($arqueoUuid, $usuario) {
            $arqueo = ArqueoCaja::query()->where('uuid', $arqueoUuid)->first()
                ?? throw new ErrorCaja('arqueo_no_encontrado', 'Arqueo no encontrado.', null, 404);
            $sesion = $this->caja->bloquearSesionPorId($arqueo->sesion_id);

            if (! in_array($arqueo->tipo, [TipoArqueo::Parcial, TipoArqueo::CorteParcial], true)) {
                throw new ErrorCaja('arqueo_no_aplicable', 'Las diferencias de apertura y cierre se registran automáticamente.');
            }
            if ($arqueo->diferencia->isZero()) {
                throw new ErrorCaja('arqueo_sin_diferencia', 'El arqueo no tiene diferencia.');
            }
            if (DiferenciaCaja::query()->where('arqueo_id', $arqueo->id)->exists()) {
                throw new ErrorCaja('diferencia_ya_registrada', 'La diferencia de este arqueo ya fue registrada.', null, 409);
            }
            ServicioCaja::exigirAbierta($sesion);

            return $this->registrarDesdeConteo($sesion, $this->caja->caja($sesion), $arqueo, OrigenDiferencia::Arqueo, $arqueo->diferencia, $usuario);
        });
    }

    public function justificar(string $diferenciaUuid, User $usuario, string $justificacion): DiferenciaCaja
    {
        return DB::transaction(function () use ($diferenciaUuid, $usuario, $justificacion) {
            $diferencia = $this->bloquear($diferenciaUuid);
            if (! in_array($diferencia->estado, [EstadoDiferenciaCaja::Registrada, EstadoDiferenciaCaja::Justificada], true)) {
                throw new ErrorCaja('diferencia_resuelta', 'La diferencia ya fue autorizada.', null, 409);
            }

            $antes = $diferencia->estado->value;
            $diferencia->forceFill([
                'estado' => EstadoDiferenciaCaja::Justificada,
                'justificacion' => $justificacion,
                'justificada_por' => $usuario->id,
                'justificada_en' => Carbon::now(),
            ])->save();

            $this->auditoria->registrar('caja.diferencia.justificar', $diferencia, ['estado' => $antes], ['estado' => 'justificada']);

            return $diferencia;
        });
    }

    /**
     * Autoriza (supervisor ≠ responsable ≠ quien registró; Autorizador::verificarAprobacion con
     * monto) y contabiliza en la misma transacción (evento caja.diferencia, fecha operativa de la sesión).
     */
    public function autorizar(string $diferenciaUuid, User $aprobador, ?string $comentario = null): DiferenciaCaja
    {
        return DB::transaction(function () use ($diferenciaUuid, $aprobador, $comentario) {
            $diferencia = $this->bloquear($diferenciaUuid);
            if ($diferencia->estado->resuelta()) {
                return $diferencia; // idempotente
            }
            if ($diferencia->estado !== EstadoDiferenciaCaja::Justificada) {
                throw new ErrorCaja('diferencia_sin_justificar', 'La diferencia debe justificarse antes de autorizarse.');
            }
            if ($aprobador->id === $diferencia->responsable_usuario_id || $aprobador->id === $diferencia->registrada_por) {
                throw new ErrorCaja('segregacion', 'El cajero responsable o quien registró la diferencia no puede autorizarla.', null, 403);
            }

            $caja = Caja::query()->findOrFail($diferencia->caja_id);
            $this->autorizador->verificarAprobacion($aprobador, $diferencia->responsable_usuario_id, Permisos::DIFERENCIA_AUTORIZAR, $caja->ambito(), $diferencia->monto);

            $ahora = Carbon::now();
            $diferencia->forceFill([
                'estado' => EstadoDiferenciaCaja::Autorizada,
                'autorizada_por' => $aprobador->id,
                'autorizada_en' => $ahora,
                'comentario_autorizacion' => $comentario,
            ])->save();

            $sesion = SesionCaja::query()->findOrFail($diferencia->sesion_id);
            $responsable = User::query()->findOrFail($diferencia->responsable_usuario_id);
            $poliza = $this->contabilizador->diferencia($diferencia, $caja, $responsable, $sesion->fecha_operativa, $aprobador->id);

            $diferencia->forceFill([
                'estado' => EstadoDiferenciaCaja::Contabilizada,
                'poliza_id' => $poliza->id,
                'contabilizada_en' => $ahora,
            ])->save();

            $this->auditoria->registrar('caja.diferencia.autorizar', $diferencia, ['estado' => 'justificada'], [
                'estado' => 'contabilizada', 'poliza' => $poliza->uuid, 'monto' => (string) $diferencia->monto,
            ]);

            return $diferencia;
        });
    }

    /** ¿La sesión tiene diferencias sin autorizar? */
    public function pendientes(SesionCaja $sesion): int
    {
        return DiferenciaCaja::query()->where('sesion_id', $sesion->id)
            ->whereIn('estado', [EstadoDiferenciaCaja::Registrada->value, EstadoDiferenciaCaja::Justificada->value])
            ->count();
    }

    private function bloquear(string $uuid): DiferenciaCaja
    {
        $diferencia = DiferenciaCaja::query()->where('uuid', $uuid)->lockForUpdate()->first()
            ?? throw new ErrorCaja('diferencia_no_encontrada', 'Diferencia no encontrada.', null, 404);

        return $diferencia;
    }

    public static function sesionPermiteAjuste(SesionCaja $sesion): bool
    {
        return $sesion->estado === EstadoSesionCaja::Abierta || $sesion->estado === EstadoSesionCaja::EnCorte;
    }
}
