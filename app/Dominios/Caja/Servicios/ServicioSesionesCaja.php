<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Datos\ConteoEfectivo;
use App\Dominios\Caja\Datos\DatosAperturaSesion;
use App\Dominios\Caja\Datos\DatosCierreSesion;
use App\Dominios\Caja\Datos\SaldosSesion;
use App\Dominios\Caja\Enums\EstadoCaja;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\NaturalezaMovimiento;
use App\Dominios\Caja\Enums\OrigenDiferencia;
use App\Dominios\Caja\Enums\TipoArqueo;
use App\Dominios\Caja\Enums\TipoComprobanteCaja;
use App\Dominios\Caja\Enums\TipoCorte;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\ArqueoCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\CorteCaja;
use App\Dominios\Caja\Modelos\DispositivoCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Ciclo de vida de la sesión de caja: apertura con conteo, arqueos, cortes parciales, corte,
 * cierre (idempotente y seguro ante concurrencia) y cancelación. Ver docs/caja.md §3 y §6.
 */
final class ServicioSesionesCaja
{
    public function __construct(
        private readonly ServicioCaja $caja,
        private readonly ServicioDiferenciasCaja $diferencias,
        private readonly ServicioComprobantesCaja $comprobantes,
        private readonly ServicioCicloCaja $ciclo,
        private readonly ServicioAsignacionesCaja $asignaciones,
        private readonly ServicioEntregasEfectivo $entregas,
        private readonly ConteosCaja $conteos,
        private readonly Autorizador $autorizador,
        private readonly Folios $folios,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    public function abrir(DatosAperturaSesion $datos): SesionCaja
    {
        return DB::transaction(function () use ($datos) {
            // Candado sobre la caja: serializa aperturas concurrentes de la misma caja.
            $caja = Caja::query()->where('uuid', $datos->cajaUuid)->lockForUpdate()->first()
                ?? throw new ErrorCaja('caja_no_encontrada', 'Caja no encontrada.', null, 404);
            $usuario = $datos->usuario;

            if ($caja->estado !== EstadoCaja::Activa) {
                throw new ErrorCaja('caja_inactiva', "La caja {$caja->codigo} no está activa.");
            }
            // Ciclo estricto: solo se abre una caja cuyo ciclo anterior está cerrado.
            if ($caja->cicloAbierto() || $this->caja->sesionViva($caja) !== null) {
                $vigente = SesionCaja::query()->find($caja->sesion_vigente_id) ?? $this->caja->sesionViva($caja);
                if ($vigente?->estado === EstadoSesionCaja::PendienteEntrega) {
                    throw new ErrorCaja('sesion_anterior_sin_cerrar', "La caja {$caja->codigo} tiene una sesión pendiente de entrega de efectivo: debe cerrarse antes de abrir.", ['sesion' => $vigente->uuid], 409);
                }
                throw new ErrorCaja('sesion_ya_abierta', "La caja {$caja->codigo} ya tiene una sesión abierta.", ['sesion' => $vigente?->uuid], 409);
            }
            $this->autorizador->verificar($usuario, Permisos::EFECTIVO_OPERAR, $caja->ambito());
            if (! $this->asignaciones->puedeOperar($caja, $usuario)) {
                throw new ErrorCaja('no_encargado', "Solo el encargado vigente o un suplente pueden abrir la caja {$caja->codigo}.", null, 403);
            }
            if ($caja->una_sesion_por_usuario && SesionCaja::query()->where('usuario_id', $usuario->id)->where('es_continuidad', false)
                ->whereIn('estado', EstadoSesionCaja::valoresVivos())->exists()) {
                throw new ErrorCaja('usuario_con_sesion_abierta', 'El usuario ya tiene otra sesión de caja sin cerrar.', null, 409);
            }
            $this->verificarDispositivo($caja, $datos->dispositivoId);

            $esperado = $this->fondoEsperado($caja);
            $renglones = $this->conteos->resolver($caja->moneda, $datos->conteo);
            $contado = $datos->conteo->total();
            $diferencia = $contado->minus($esperado);
            if (! $diferencia->isZero()) {
                $this->caja->verificarSupervisor($datos->autorizadoPor, $usuario, Permisos::SESION_AUTORIZAR_APERTURA, $caja, $diferencia);
            }

            $ahora = Carbon::now();
            $sesion = SesionCaja::query()->create([
                'caja_id' => $caja->id,
                'numero_ciclo' => $caja->ultimo_numero_ciclo + 1,
                'folio' => $this->folios->siguiente('sesion_caja', 'caja-'.$caja->id, $caja->codigo.'-', 6),
                'usuario_id' => $usuario->id,
                'dispositivo_id' => $datos->dispositivoId,
                'estado' => EstadoSesionCaja::Abierta,
                'exclusiva_usuario' => $caja->una_sesion_por_usuario,
                'fecha_operativa' => self::fechaOperativa($caja),
                'moneda' => $caja->moneda,
                'fondo_esperado' => $esperado,
                'fondo_contado' => $contado,
                'apertura_autorizada_por' => $diferencia->isZero() ? null : $datos->autorizadoPor?->id,
                'abierta_en' => $ahora,
                'observaciones' => $datos->observaciones,
            ]);
            if ($datos->latitud !== null && $datos->longitud !== null) {
                DB::update('UPDATE sesiones_caja SET ubicacion_apertura = ST_SetSRID(ST_MakePoint(?::float8, ?::float8), 4326)::geography WHERE id = ?', [$datos->longitud, $datos->latitud, $sesion->id]);
            }
            $this->ciclo->historial($sesion, null, EstadoSesionCaja::Abierta, $usuario, 'Apertura (ciclo '.$sesion->numero_ciclo.')');
            $this->ciclo->registrarApertura($caja, $sesion);

            $arqueo = $this->conteos->crearArqueo($sesion, TipoArqueo::Apertura, $renglones, $esperado, $contado, $usuario, null, null, null);
            if ($esperado->isPositive()) {
                $this->caja->insertarMovimiento($sesion, $caja, TipoMovimientoCaja::FondoInicial, NaturalezaMovimiento::Entrada, MedioCaja::Efectivo, $esperado, $usuario, [
                    'origen_tipo' => 'sesion_caja',
                    'origen_uuid' => $sesion->uuid,
                    'concepto' => 'Fondo inicial',
                ]);
            }
            if (! $diferencia->isZero()) {
                $this->diferencias->registrarDesdeConteo($sesion, $caja, $arqueo, OrigenDiferencia::Apertura, $diferencia, $usuario);
            }

            $this->comprobantes->emitir(TipoComprobanteCaja::Apertura, $caja, $sesion, $sesion, [
                'fondo_esperado' => (string) $esperado,
                'fondo_contado' => (string) $contado,
                'diferencia' => (string) $diferencia,
                'conteo' => ConteosCaja::paraComprobante($renglones),
            ], $usuario);

            $this->auditoria->registrar('caja.sesion.abrir', $sesion, null, [
                'caja' => $caja->codigo, 'fondo_esperado' => (string) $esperado, 'fondo_contado' => (string) $contado,
            ], ['autorizado_por' => $sesion->apertura_autorizada_por, 'dispositivo_id' => $datos->dispositivoId]);
            $this->outbox->registrar('caja.sesion_abierta', 'sesion_caja', $sesion->id, [
                'sesion' => $sesion->uuid, 'caja' => $caja->uuid, 'usuario' => $usuario->uuid, 'numero_ciclo' => $sesion->numero_ciclo,
                'fecha_operativa' => $sesion->fecha_operativa->toDateString(),
            ]);

            return $sesion;
        });
    }

    /** abierta → en_corte: a partir de aquí no entran movimientos operativos. */
    public function iniciarCorte(string $sesionUuid, User $usuario): SesionCaja
    {
        return DB::transaction(function () use ($sesionUuid, $usuario) {
            $sesion = $this->caja->bloquearSesion($sesionUuid);
            if ($sesion->estado === EstadoSesionCaja::EnCorte) {
                return $sesion;
            }
            $this->caja->verificarOperador($sesion, $this->caja->caja($sesion), $usuario);
            $this->ciclo->transicion($sesion, EstadoSesionCaja::EnCorte, $usuario, 'Inicio de corte');

            return $sesion;
        });
    }

    /** en_corte → abierta (se cancela el corte en curso). */
    public function reanudar(string $sesionUuid, User $usuario): SesionCaja
    {
        return DB::transaction(function () use ($sesionUuid, $usuario) {
            $sesion = $this->caja->bloquearSesion($sesionUuid);
            if ($sesion->estado === EstadoSesionCaja::Abierta) {
                return $sesion;
            }
            $this->caja->verificarOperador($sesion, $this->caja->caja($sesion), $usuario);
            $this->ciclo->transicion($sesion, EstadoSesionCaja::Abierta, $usuario, 'Corte cancelado');

            return $sesion;
        });
    }

    /**
     * Cierre (cajero): candado de la sesión → (abierta → en_corte) → esperado derivado de
     * movimientos → arqueo de cierre → diferencia (si excede la tolerancia exige supervisor) →
     * corte final → ENTREGA del efectivo a una coordinadora (sesión pendiente_entrega; se cierra
     * cuando ella lo recibe). Sin efectivo que entregar (o bóveda) la sesión se cierra en el acto.
     * Un segundo cierre responde 409 caja.sesion_ya_cerrada (la repetición con la misma
     * Idempotency-Key la resuelve la capa HTTP).
     */
    public function cerrar(string $sesionUuid, DatosCierreSesion $datos): CorteCaja
    {
        return DB::transaction(function () use ($sesionUuid, $datos) {
            $sesion = $this->caja->bloquearSesion($sesionUuid);
            if (in_array($sesion->estado, [EstadoSesionCaja::Cerrada, EstadoSesionCaja::PendienteEntrega], true)) {
                throw new ErrorCaja('sesion_ya_cerrada', 'La sesión ya fue cerrada (una sesión se cierra una sola vez).', ['estado' => $sesion->estado->value], 409);
            }
            if (! $sesion->estado->admiteConteo()) {
                throw ErrorCaja::sesionNoAbierta($sesion->estado->value);
            }

            $caja = $this->caja->caja($sesion);
            if (! $sesion->es_continuidad && $caja->sesion_vigente_id !== $sesion->id) {
                throw new ErrorCaja('sesion_no_vigente', 'Solo se cierra la sesión vigente de la caja.', null, 409);
            }
            $usuario = $datos->usuario;
            $this->caja->verificarOperador($sesion, $caja, $usuario);
            $renglones = $this->conteos->resolver($caja->moneda, $datos->conteo);

            $saldosAntes = $this->caja->saldos($sesion);
            $esperado = $saldosAntes->efectivo;
            $contado = $datos->conteo->total();
            $diferencia = $contado->minus($esperado);

            // Efectivo que se queda: resguardo completo en bóvedas; fondo fijo si la caja lo conserva; si no, 0.
            $retenido = match (true) {
                $sesion->es_continuidad => Decimal::monto('0'), // la continuidad entrega todo
                $caja->tipo->esCustodia() => $contado,
                $caja->conserva_fondo_fijo => $contado->isLessThan($caja->fondo_fijo) ? $contado : $caja->fondo_fijo,
                default => Decimal::monto('0'),
            };
            $aEntregar = Decimal::monto($contado->minus($retenido));
            if ($aEntregar->isPositive() && $datos->coordinadora === null) {
                throw new ErrorCaja('entrega_requerida', "Para cerrar, el efectivo ({$aEntregar}) debe entregarse a una coordinadora (coordinadora_uuid).", ['efectivo_a_entregar' => (string) $aEntregar]);
            }
            $renglonesEntrega = [];
            if ($aEntregar->isPositive()) {
                if ($datos->conteoEntrega !== null) {
                    $renglonesEntrega = $this->conteos->resolver($caja->moneda, $datos->conteoEntrega);
                } elseif ($retenido->isZero()) {
                    $renglonesEntrega = $renglones;
                } else {
                    throw new ErrorCaja('desglose_entrega_requerido', 'La caja conserva fondo fijo: indique el desglose del efectivo entregado (conteo_entrega).');
                }
            }

            if ($sesion->estado === EstadoSesionCaja::Abierta) {
                $this->ciclo->transicion($sesion, EstadoSesionCaja::EnCorte, $usuario, 'Cierre');
            }

            $autorizadoPor = null;
            if ($diferencia->abs()->isGreaterThan($caja->tolerancia_diferencia)) {
                $cajero = User::query()->findOrFail($sesion->usuario_id);
                $this->caja->verificarSupervisor($datos->autorizadoPor, $cajero, Permisos::SESION_AUTORIZAR_CIERRE, $caja, $diferencia);
                $autorizadoPor = $datos->autorizadoPor;
            }

            $arqueo = $this->conteos->crearArqueo($sesion, TipoArqueo::Cierre, $renglones, $esperado, $contado, $usuario, $autorizadoPor?->id, $saldosAntes->ultimoMovimientoId, $datos->observaciones);
            if (! $diferencia->isZero()) {
                $this->diferencias->registrarDesdeConteo($sesion, $caja, $arqueo, OrigenDiferencia::Cierre, $diferencia, $usuario);
            }

            $saldos = $this->caja->saldos($sesion);
            $corte = $this->crearCorte($sesion, $caja, TipoCorte::Final, $saldos, $arqueo, $esperado, $contado, $usuario, [
                'efectivo_retenido' => (string) $retenido, 'efectivo_a_entregar' => (string) $aEntregar,
            ]);

            $sesion->forceFill([
                'cerrada_por' => $usuario->id,
                'cierre_autorizado_por' => $autorizadoPor?->id,
                'efectivo_esperado_cierre' => $esperado,
                'efectivo_contado_cierre' => $contado,
                'diferencia_cierre' => $diferencia,
                'efectivo_retenido' => $retenido,
                'efectivo_entregado' => $aEntregar,
            ])->save();

            $this->comprobantes->emitir(TipoComprobanteCaja::Cierre, $caja, $sesion, $corte, [
                'efectivo_esperado' => (string) $esperado,
                'efectivo_contado' => (string) $contado,
                'diferencia' => (string) $diferencia,
                'efectivo_retenido' => (string) $retenido,
                'efectivo_a_entregar' => (string) $aEntregar,
                'totales' => $corte->totales,
                'conteo' => ConteosCaja::paraComprobante($renglones),
                'autorizado_por' => $autorizadoPor?->uuid,
            ], $usuario);

            if ($aEntregar->isPositive()) {
                /** @var User $coordinadora */
                $coordinadora = $datos->coordinadora;
                $this->entregas->registrarInterno($sesion, $caja, $coordinadora, $aEntregar, $renglonesEntrega, $usuario, $datos->observaciones);
            } else {
                $this->ciclo->finalizarCierre($sesion, $caja, $usuario, 'Cierre sin efectivo por entregar');
            }

            $this->auditoria->registrar('caja.sesion.cerrar', $sesion, ['estado' => 'en_corte'], [
                'estado' => $sesion->estado->value, 'esperado' => (string) $esperado, 'contado' => (string) $contado,
                'diferencia' => (string) $diferencia, 'a_entregar' => (string) $aEntregar,
            ], ['autorizado_por' => $autorizadoPor?->id, 'coordinadora' => $datos->coordinadora?->uuid]);

            return $corte;
        });
    }

    /** abierta → cancelada, solo si no hubo movimientos distintos del fondo inicial. */
    public function cancelar(string $sesionUuid, User $usuario, string $motivo): SesionCaja
    {
        return DB::transaction(function () use ($sesionUuid, $usuario, $motivo) {
            $sesion = $this->caja->bloquearSesion($sesionUuid);
            if ($sesion->estado === EstadoSesionCaja::Cancelada) {
                return $sesion;
            }
            $caja = $this->caja->caja($sesion);
            $this->caja->verificarOperador($sesion, $caja, $usuario);

            $operativos = MovimientoCaja::query()->where('sesion_id', $sesion->id)
                ->where('tipo', '<>', TipoMovimientoCaja::FondoInicial->value)->exists();
            if ($operativos) {
                throw new ErrorCaja('sesion_con_movimientos', 'Una sesión con movimientos no se cancela: debe cerrarse con su corte.', null, 409);
            }
            // Sin efectivo en la caja salvo el fondo que la caja conserva (o el resguardo de una bóveda).
            $saldo = $this->caja->saldoEfectivo($sesion);
            if ($saldo->isPositive() && ! $caja->tipo->esCustodia() && ! ($caja->conserva_fondo_fijo && $saldo->isLessThanOrEqualTo($caja->fondo_fijo))) {
                throw new ErrorCaja('sesion_con_efectivo', 'La sesión tiene efectivo: debe cerrarse y entregarse a una coordinadora.', null, 409);
            }

            $sesion->forceFill(['cancelada_en' => Carbon::now(), 'motivo_cancelacion' => mb_substr($motivo, 0, 500)]);
            $this->ciclo->transicion($sesion, EstadoSesionCaja::Cancelada, $usuario, $motivo);
            if (! $sesion->es_continuidad) {
                $this->ciclo->registrarCierre($caja->id);
            }
            $this->auditoria->registrar('caja.sesion.cancelar', $sesion, ['estado' => 'abierta'], ['estado' => 'cancelada'], ['motivo' => $motivo]);

            return $sesion;
        });
    }

    /**
     * Arqueo parcial (informativo): esperado vs contado por denominación. La diferencia NO ajusta
     * el saldo salvo que se registre explícitamente (ServicioDiferenciasCaja::registrarDesdeArqueo).
     */
    public function arquear(string $sesionUuid, User $usuario, ConteoEfectivo $conteo, ?User $supervisor = null, ?string $observaciones = null): ArqueoCaja
    {
        return DB::transaction(function () use ($sesionUuid, $usuario, $conteo, $supervisor, $observaciones) {
            $sesion = $this->caja->bloquearSesion($sesionUuid);
            if (! $sesion->estado->admiteConteo()) {
                throw ErrorCaja::sesionNoAbierta($sesion->estado->value);
            }
            $caja = $this->caja->caja($sesion);
            if ($caja->esBoveda()) {
                // Arqueo de bóveda: dos personas (quien cuenta + testigo), ambas con caja.boveda.arquear.
                $this->autorizador->verificar($usuario, Permisos::BOVEDA_ARQUEAR, $caja->ambito());
                if ($supervisor === null) {
                    throw new ErrorCaja('testigo_requerido', 'El arqueo de bóveda requiere un testigo (encargado + testigo).', null, 422);
                }
                if ($supervisor->id === $usuario->id) {
                    throw new ErrorCaja('segregacion', 'El testigo del arqueo de bóveda debe ser otra persona.', null, 403);
                }
                $this->autorizador->verificar($supervisor, Permisos::BOVEDA_ARQUEAR, $caja->ambito());
            } elseif ($sesion->usuario_id !== $usuario->id) {
                $this->autorizador->verificar($usuario, Permisos::ARQUEO_SUPERVISAR, $caja->ambito());
            }
            if ($supervisor !== null && ! $caja->esBoveda()) {
                if ($supervisor->id === $sesion->usuario_id) {
                    throw new ErrorCaja('segregacion', 'El cajero no puede supervisar su propio arqueo.', null, 403);
                }
                $this->autorizador->verificar($supervisor, Permisos::ARQUEO_SUPERVISAR, $caja->ambito());
            }

            $renglones = $this->conteos->resolver($caja->moneda, $conteo);
            $saldos = $this->caja->saldos($sesion);
            $contado = $conteo->total();
            $arqueo = $this->conteos->crearArqueo($sesion, TipoArqueo::Parcial, $renglones, $saldos->efectivo, $contado, $usuario, $supervisor?->id, $saldos->ultimoMovimientoId, $observaciones);

            $this->comprobantes->emitir(TipoComprobanteCaja::Arqueo, $caja, $sesion, $arqueo, [
                'efectivo_esperado' => (string) $saldos->efectivo,
                'efectivo_contado' => (string) $contado,
                'diferencia' => (string) $arqueo->diferencia,
                'conteo' => ConteosCaja::paraComprobante($renglones),
                'supervisor' => $supervisor?->uuid,
            ], $usuario);
            $this->auditoria->registrar('caja.arqueo.registrar', $arqueo, null, [
                'esperado' => (string) $saldos->efectivo, 'contado' => (string) $contado, 'diferencia' => (string) $arqueo->diferencia,
            ]);

            return $arqueo;
        });
    }

    /** Corte parcial: foto de totales por medio y tipo (con arqueo opcional) sin cerrar la sesión. */
    public function cortarParcial(string $sesionUuid, User $usuario, ?ConteoEfectivo $conteo = null): CorteCaja
    {
        return DB::transaction(function () use ($sesionUuid, $usuario, $conteo) {
            $sesion = $this->caja->bloquearSesion($sesionUuid);
            ServicioCaja::exigirAbierta($sesion);
            $caja = $this->caja->caja($sesion);
            $this->caja->verificarOperador($sesion, $caja, $usuario);

            $saldos = $this->caja->saldos($sesion);
            $arqueo = null;
            $contado = null;
            if ($conteo !== null) {
                $renglones = $this->conteos->resolver($caja->moneda, $conteo);
                $contado = $conteo->total();
                $arqueo = $this->conteos->crearArqueo($sesion, TipoArqueo::CorteParcial, $renglones, $saldos->efectivo, $contado, $usuario, null, $saldos->ultimoMovimientoId, null);
            }
            $corte = $this->crearCorte($sesion, $caja, TipoCorte::Parcial, $saldos, $arqueo, $saldos->efectivo, $contado, $usuario);

            $this->comprobantes->emitir(TipoComprobanteCaja::CorteParcial, $caja, $sesion, $corte, [
                'numero' => $corte->numero,
                'efectivo_esperado' => (string) $saldos->efectivo,
                'efectivo_contado' => $contado !== null ? (string) $contado : null,
                'totales' => $corte->totales,
            ], $usuario);
            $this->auditoria->registrar('caja.corte.parcial', $corte, null, ['numero' => $corte->numero, 'esperado' => (string) $saldos->efectivo]);

            return $corte;
        });
    }

    /**
     * Fecha de negocio: hoy en la zona horaria de la sucursal de la caja (o la de la empresa).
     */
    public static function fechaOperativa(Caja $caja): CarbonImmutable
    {
        $zona = DB::table('sucursales')->where('id', $caja->sucursal_id)->value('zona_horaria')
            ?? DB::table('empresas')->where('id', $caja->empresa_id)->value('zona_horaria')
            ?? config('app.timezone');

        return CarbonImmutable::now((string) $zona)->startOfDay();
    }

    /**
     * Efectivo esperado al abrir: el efectivo que quedó en la caja al terminar el ciclo anterior
     * (0 tras una entrega total, el fondo fijo si lo conserva, el resguardo en bóvedas) o, si
     * nunca se ha operado, su fondo_fijo (dotación inicial).
     */
    public function fondoEsperado(Caja $caja): BigDecimal
    {
        $ultimo = SesionCaja::query()->where('caja_id', $caja->id)->where('es_continuidad', false)
            ->whereIn('estado', [EstadoSesionCaja::Cerrada->value, EstadoSesionCaja::Cancelada->value])
            ->orderByDesc('numero_ciclo')->first();
        if ($ultimo === null) {
            return $caja->fondo_fijo;
        }

        return $ultimo->estado === EstadoSesionCaja::Cerrada
            ? ($ultimo->efectivo_final_cierre ?? Decimal::monto('0'))
            : $this->caja->saldoEfectivo($ultimo);
    }

    private function verificarDispositivo(Caja $caja, ?int $dispositivoId): void
    {
        $autorizados = DispositivoCaja::query()->where('caja_id', $caja->id)->pluck('dispositivo_id')->all();
        if (! $caja->requiere_dispositivo_autorizado && $autorizados === []) {
            return;
        }
        if ($dispositivoId === null || ! in_array($dispositivoId, $autorizados, true)) {
            throw new ErrorCaja('dispositivo_no_autorizado', 'El dispositivo no está autorizado para operar esta caja.', null, 403);
        }
        $estado = Dispositivo::query()->whereKey($dispositivoId)->value('estado');
        $valor = $estado instanceof \BackedEnum ? $estado->value : $estado;
        if ($valor !== 'autorizado') {
            throw new ErrorCaja('dispositivo_no_autorizado', 'El dispositivo no está autorizado.', null, 403);
        }
    }

    /**
     * @param  array<string, string>  $extra
     */
    private function crearCorte(SesionCaja $sesion, Caja $caja, TipoCorte $tipo, SaldosSesion $saldos, ?ArqueoCaja $arqueo, BigDecimal $esperado, ?BigDecimal $contado, User $usuario, array $extra = []): CorteCaja
    {
        $numero = (int) CorteCaja::query()->where('sesion_id', $sesion->id)->max('numero') + 1;
        $totales = $saldos->aArreglo();

        return CorteCaja::query()->create([
            'sesion_id' => $sesion->id,
            'caja_id' => $caja->id,
            'tipo' => $tipo,
            'numero' => $numero,
            'arqueo_id' => $arqueo?->id,
            'totales' => ['por_medio' => $totales['por_medio'], 'por_tipo' => $totales['por_tipo'], 'efectivo_final' => $totales['efectivo_esperado']] + $extra,
            'efectivo_esperado' => $esperado,
            'efectivo_contado' => $contado,
            'diferencia' => $contado?->minus($esperado),
            'movimientos_incluidos' => $saldos->movimientos,
            'ultimo_movimiento_id' => $saldos->ultimoMovimientoId,
            'registrado_por' => $usuario->id,
            'registrado_en' => Carbon::now(),
        ]);
    }
}
