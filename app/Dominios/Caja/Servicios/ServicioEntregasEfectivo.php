<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Datos\ConteoEfectivo;
use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\DestinoEntrega;
use App\Dominios\Caja\Enums\EstadoEntregaEfectivo;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\NaturalezaMovimiento;
use App\Dominios\Caja\Enums\OrigenDiferencia;
use App\Dominios\Caja\Enums\TipoArqueo;
use App\Dominios\Caja\Enums\TipoComprobanteCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\Denominacion;
use App\Dominios\Caja\Modelos\EntregaDenominacion;
use App\Dominios\Caja\Modelos\EntregaEfectivo;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Modelos\TransferenciaCaja;
use App\Dominios\Caja\Permisos;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Entrega del efectivo de cierre a una COORDINADORA (custodia). Ninguna caja operativa se cierra
 * con efectivo: cajero cuenta → registra la entrega (sesión pendiente_entrega) → la coordinadora
 * recibe con SU conteo (regla de dos personas) → salida en la sesión del cajero y entrada en la
 * bóveda, atómicas → sesión cerrada con efectivo final 0 (o el fondo fijo).
 *
 * Orden de candados en la recepción: entrega → sesiones por id de caja ascendente → caja (ciclo).
 */
final class ServicioEntregasEfectivo
{
    public function __construct(
        private readonly ServicioCaja $caja,
        private readonly ServicioCicloCaja $ciclo,
        private readonly ServicioAsignacionesCaja $asignaciones,
        private readonly ServicioDiferenciasCaja $diferencias,
        private readonly ServicioComprobantesCaja $comprobantes,
        private readonly ServicioTransferenciasCaja $transferencias,
        private readonly ContabilizadorCaja $contabilizador,
        private readonly ConteosCaja $conteos,
        private readonly Autorizador $autorizador,
        private readonly Folios $folios,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @internal Con la sesión YA bloqueada (desde el cierre o un nuevo registro tras un rechazo).
     *
     * @param  list<array{denominacion: Denominacion, cantidad: int, importe: BigDecimal}>  $renglones
     */
    public function registrarInterno(SesionCaja $sesion, Caja $caja, User $coordinadora, BigDecimal $monto, array $renglones, User $usuario, ?string $observaciones = null): EntregaEfectivo
    {
        if ($coordinadora->id === $usuario->id || $coordinadora->id === $sesion->usuario_id) {
            throw new ErrorCaja('segregacion', 'El efectivo no puede entregarse a uno mismo: debe recibirlo otra persona (coordinadora).', null, 403);
        }
        if (! $this->autorizador->puede($coordinadora, Permisos::ENTREGA_RECIBIR, $caja->ambito())) {
            throw new ErrorCaja('coordinadora_invalida', 'La persona indicada no puede recibir efectivo de esta caja (permiso caja.entrega.recibir en su ámbito).', null, 403);
        }
        if (! ConteosCaja::total($renglones)->isEqualTo($monto)) {
            throw new ErrorCaja('desglose_invalido', "El desglose de la entrega debe sumar {$monto}.");
        }

        $entrega = EntregaEfectivo::query()->create([
            // Serie por empresa: el folio es único por empresa (entregas_efectivo no lleva sucursal);
            // una serie por sucursal repetía EE-00000001 en la segunda sucursal.
            'folio' => $this->folios->siguiente('entrega_efectivo', '', 'EE-', 8),
            'sesion_id' => $sesion->id,
            'caja_id' => $caja->id,
            'entregado_por' => $sesion->usuario_id,
            'recibido_por' => $coordinadora->id,
            'monto' => $monto,
            'moneda' => $caja->moneda,
            'estado' => EstadoEntregaEfectivo::PendienteRecepcion,
            'registrada_en' => Carbon::now(),
            'observaciones' => $observaciones,
        ]);
        $this->guardarDesglose($entrega, 'entrega', $renglones);

        if ($sesion->estado !== EstadoSesionCaja::PendienteEntrega) {
            $this->ciclo->transicion($sesion, EstadoSesionCaja::PendienteEntrega, $usuario, 'Entrega de efectivo '.$entrega->folio);
        }

        $cajero = User::query()->findOrFail($sesion->usuario_id);
        $this->comprobantes->emitir(TipoComprobanteCaja::EntregaEfectivo, $caja, $sesion, $entrega, [
            'folio_entrega' => $entrega->folio,
            'monto' => (string) $monto,
            'entrego' => ['uuid' => $cajero->uuid, 'nombre' => $cajero->name],
            'recibe' => ['uuid' => $coordinadora->uuid, 'nombre' => $coordinadora->name],
            'conteo' => ConteosCaja::paraComprobante($renglones),
            'firmas' => ['Entregó', 'Recibe (coordinadora)'],
        ], $usuario);

        $this->auditoria->registrar('caja.entrega.registrar', $entrega, null, [
            'sesion' => $sesion->uuid, 'monto' => (string) $monto, 'coordinadora' => $coordinadora->uuid,
        ]);
        $this->outbox->registrar('caja.entrega_registrada', 'sesion_caja', $sesion->id, [
            'entrega' => $entrega->uuid, 'caja' => $caja->uuid, 'monto' => (string) $monto,
            'destinatarios' => [$coordinadora->uuid],
        ]);

        return $entrega;
    }

    /** Nueva entrega de una sesión pendiente_entrega cuya entrega anterior fue rechazada. */
    public function registrar(string $sesionUuid, User $usuario, User $coordinadora, ?ConteoEfectivo $conteo = null): EntregaEfectivo
    {
        return DB::transaction(function () use ($sesionUuid, $usuario, $coordinadora, $conteo) {
            $sesion = $this->caja->bloquearSesion($sesionUuid);
            if ($sesion->estado !== EstadoSesionCaja::PendienteEntrega) {
                throw new ErrorCaja('sesion_sin_entrega_pendiente', 'La sesión no está pendiente de entrega.', null, 409);
            }
            $caja = $this->caja->caja($sesion);
            $this->caja->verificarOperador($sesion, $caja, $usuario);
            if (EntregaEfectivo::query()->where('sesion_id', $sesion->id)
                ->whereIn('estado', [EstadoEntregaEfectivo::PendienteRecepcion->value, EstadoEntregaEfectivo::Recibida->value])->exists()) {
                throw new ErrorCaja('entrega_vigente', 'La sesión ya tiene una entrega vigente.', null, 409);
            }

            $monto = $sesion->efectivo_entregado ?? throw new \LogicException('Sesión sin efectivo a entregar.');
            if ($conteo !== null) {
                $renglones = $this->conteos->resolver($caja->moneda, $conteo);
            } else {
                $anterior = EntregaEfectivo::query()->where('sesion_id', $sesion->id)->orderByDesc('id')->firstOrFail();
                $renglones = array_values(EntregaDenominacion::query()->with('denominacion')->where('entrega_id', $anterior->id)->where('momento', 'entrega')->get()
                    ->map(fn (EntregaDenominacion $d) => ['denominacion' => $d->denominacion, 'cantidad' => $d->cantidad, 'importe' => $d->importe])->all());
            }

            return $this->registrarInterno($sesion, $caja, $coordinadora, $monto, $renglones, $usuario);
        });
    }

    /**
     * Recepción por la coordinadora con su propio conteo. Una diferencia se registra como
     * diferencia de caja del cajero (flujo de diferencias). Idempotente.
     */
    public function recibir(string $entregaUuid, User $coordinadora, ConteoEfectivo $conteo, ?string $cajaResguardoUuid = null): EntregaEfectivo
    {
        return DB::transaction(function () use ($entregaUuid, $coordinadora, $conteo, $cajaResguardoUuid) {
            $entrega = $this->bloquear($entregaUuid);
            if ($entrega->estado === EstadoEntregaEfectivo::Recibida) {
                if ($entrega->recibido_por === $coordinadora->id) {
                    return $entrega;
                }
                throw new ErrorCaja('entrega_ya_recibida', 'La entrega ya fue recibida.', null, 409);
            }
            if ($entrega->estado === EstadoEntregaEfectivo::Rechazada) {
                throw new ErrorCaja('entrega_rechazada', 'La entrega fue rechazada: el cajero debe registrar una nueva.', null, 409);
            }
            if ($entrega->recibido_por !== $coordinadora->id) {
                throw new ErrorCaja('no_destinataria', 'Solo la coordinadora destinataria puede recibir esta entrega.', null, 403);
            }

            $caja = Caja::query()->findOrFail($entrega->caja_id);
            $this->autorizador->verificarAprobacion($coordinadora, $entrega->entregado_por, Permisos::ENTREGA_RECIBIR, $caja->ambito(), $entrega->monto);
            $boveda = $this->resolverBoveda($coordinadora, $cajaResguardoUuid, $caja);

            // Candados en orden de id de caja (evita interbloqueos entre recepciones cruzadas).
            $ids = [$caja->id => $entrega->sesion_id, $boveda->id => (int) $boveda->sesion_vigente_id];
            ksort($ids);
            $bloqueadas = [];
            foreach ($ids as $cajaId => $sesionId) {
                $bloqueadas[$cajaId] = $this->caja->bloquearSesionPorId($sesionId);
            }
            $sesion = $bloqueadas[$caja->id];
            $sesionBoveda = $bloqueadas[$boveda->id];
            if ($sesion->estado !== EstadoSesionCaja::PendienteEntrega) {
                throw new ErrorCaja('sesion_sin_entrega_pendiente', 'La sesión de origen no está pendiente de entrega.', null, 409);
            }
            if ($sesionBoveda->estado !== EstadoSesionCaja::Abierta) {
                throw new ErrorCaja('boveda_sin_sesion', "La bóveda {$boveda->codigo} no tiene una sesión abierta.", null, 409);
            }

            $renglones = $this->conteos->resolver($caja->moneda, $conteo);
            $recibido = ConteosCaja::total($renglones);
            if (! $recibido->isPositive()) {
                throw new ErrorCaja('conteo_vacio', 'El conteo de recepción no puede ser cero: rechace la entrega con motivo.');
            }
            $diferencia = $recibido->minus($entrega->monto);
            $cajero = User::query()->findOrFail($entrega->entregado_por);

            $diferenciaId = null;
            if (! $diferencia->isZero()) {
                $arqueo = $this->conteos->crearArqueo($sesion, TipoArqueo::RecepcionEntrega, $renglones, $entrega->monto, $recibido, $coordinadora, null, null, 'Conteo de recepción '.$entrega->folio);
                $diferenciaId = $this->diferencias->registrarDesdeConteo($sesion, $caja, $arqueo, OrigenDiferencia::Entrega, $diferencia, $coordinadora)->id;
            }

            $extra = ['origen_tipo' => 'entrega_efectivo', 'origen_uuid' => $entrega->uuid, 'concepto' => 'Entrega '.$entrega->folio];
            $salida = $this->caja->insertarMovimiento($sesion, $caja, TipoMovimientoCaja::EntregaSalida, NaturalezaMovimiento::Salida, MedioCaja::Efectivo, $recibido, $cajero, $extra);
            $entrada = $this->caja->insertarMovimiento($sesionBoveda, $boveda, TipoMovimientoCaja::EntregaEntrada, NaturalezaMovimiento::Entrada, MedioCaja::Efectivo, $recibido, $coordinadora, $extra);
            $this->guardarDesglose($entrega, 'recepcion', $renglones);

            $poliza = $this->contabilizador->entrega($entrega, $caja, $boveda, $recibido, $sesion->fecha_operativa, $coordinadora->id);

            $entrega->forceFill([
                'estado' => EstadoEntregaEfectivo::Recibida,
                'recibida_en' => Carbon::now(),
                'monto_recibido' => $recibido,
                'diferencia_recepcion' => Decimal::monto($diferencia),
                'diferencia_id' => $diferenciaId,
                'caja_resguardo_id' => $boveda->id,
                'sesion_resguardo_id' => $sesionBoveda->id,
                'movimiento_salida_id' => $salida->id,
                'movimiento_entrada_id' => $entrada->id,
                'poliza_id' => $poliza->id,
            ])->save();

            $this->ciclo->finalizarCierre($sesion, $caja, $coordinadora, 'Entrega '.$entrega->folio.' recibida');

            $this->comprobantes->emitir(TipoComprobanteCaja::RecepcionEntrega, $caja, $sesion, $entrega, [
                'folio_entrega' => $entrega->folio,
                'monto' => (string) $entrega->monto,
                'monto_recibido' => (string) $recibido,
                'diferencia' => (string) Decimal::monto($diferencia),
                'entrego' => ['uuid' => $cajero->uuid, 'nombre' => $cajero->name],
                'recibio' => ['uuid' => $coordinadora->uuid, 'nombre' => $coordinadora->name],
                'boveda' => $boveda->codigo,
                'conteo' => ConteosCaja::paraComprobante($renglones),
                'firmas' => ['Entregó', 'Recibió (coordinadora)'],
            ], $coordinadora);

            $this->auditoria->registrar('caja.entrega.recibir', $entrega, ['estado' => 'pendiente_recepcion'], [
                'estado' => 'recibida', 'monto_recibido' => (string) $recibido, 'diferencia' => (string) $diferencia, 'boveda' => $boveda->codigo,
            ]);
            $this->outbox->registrar('caja.entrega_recibida', 'sesion_caja', $sesion->id, [
                'entrega' => $entrega->uuid, 'caja' => $caja->uuid, 'boveda' => $boveda->uuid,
                'monto' => (string) $entrega->monto, 'monto_recibido' => (string) $recibido, 'destinatarios' => [$cajero->uuid],
            ]);
            $this->outbox->registrar('caja.efectivo_resguardado', 'caja', $boveda->id, [
                'entrega' => $entrega->uuid, 'boveda' => $boveda->uuid, 'monto' => (string) $recibido,
            ]);

            return $entrega;
        });
    }

    /** Rechazo con motivo: la sesión sigue pendiente_entrega hasta una nueva entrega (recuento). */
    public function rechazar(string $entregaUuid, User $coordinadora, string $motivo): EntregaEfectivo
    {
        return DB::transaction(function () use ($entregaUuid, $coordinadora, $motivo) {
            $entrega = $this->bloquear($entregaUuid);
            if ($entrega->estado === EstadoEntregaEfectivo::Rechazada) {
                return $entrega;
            }
            if ($entrega->estado === EstadoEntregaEfectivo::Recibida) {
                throw new ErrorCaja('entrega_ya_recibida', 'Una entrega recibida no se rechaza.', null, 409);
            }
            if ($entrega->recibido_por !== $coordinadora->id) {
                throw new ErrorCaja('no_destinataria', 'Solo la coordinadora destinataria puede rechazar esta entrega.', null, 403);
            }
            $caja = Caja::query()->findOrFail($entrega->caja_id);
            $this->autorizador->verificar($coordinadora, Permisos::ENTREGA_RECHAZAR, $caja->ambito());

            $entrega->forceFill([
                'estado' => EstadoEntregaEfectivo::Rechazada,
                'rechazada_en' => Carbon::now(),
                'motivo_rechazo' => mb_substr($motivo, 0, 500),
            ])->save();

            $this->auditoria->registrar('caja.entrega.rechazar', $entrega, ['estado' => 'pendiente_recepcion'], ['estado' => 'rechazada'], ['motivo' => $motivo]);
            $this->outbox->registrar('caja.entrega_rechazada', 'sesion_caja', $entrega->sesion_id, [
                'entrega' => $entrega->uuid, 'caja' => $caja->uuid, 'motivo' => $motivo,
                'destinatarios' => [User::query()->whereKey($entrega->entregado_por)->value('uuid')],
            ]);

            return $entrega;
        });
    }

    /**
     * Destino del resguardo: depósito bancario desde la sesión vigente de la bóveda (movimiento
     * deposito_bancario ligado a la entrega por origen). Tesorería concilia con el evento
     * caja.efectivo_depositado.
     *
     * @param  array<string, mixed>  $metadatos
     */
    public function depositar(string $entregaUuid, User $usuario, string $cuentaContrapartida, string $cuentaBancariaUuid, array $metadatos = []): EntregaEfectivo
    {
        return DB::transaction(function () use ($entregaUuid, $usuario, $cuentaContrapartida, $cuentaBancariaUuid, $metadatos) {
            [$entrega, $boveda] = $this->paraDestinar($entregaUuid, $usuario, Permisos::BOVEDA_DEPOSITAR);
            $sesion = SesionCaja::query()->findOrFail($boveda->sesion_vigente_id);

            $movimiento = $this->caja->registrarMovimiento(new RegistroMovimientoCaja(
                $sesion->uuid, TipoMovimientoCaja::DepositoBancario, (string) $entrega->monto_recibido, MedioCaja::Efectivo, $usuario,
                origenTipo: 'entrega_efectivo', origenUuid: $entrega->uuid,
                concepto: 'Depósito de entrega '.$entrega->folio, cuentaContrapartida: $cuentaContrapartida,
                metadatos: $metadatos + ['cuenta_bancaria_uuid' => $cuentaBancariaUuid],
            ));

            $entrega->forceFill([
                'destino' => DestinoEntrega::DepositoBancario,
                'destino_referencia_uuid' => $movimiento->uuid,
                'destino_registrado_en' => Carbon::now(),
            ])->save();
            $this->auditoria->registrar('caja.resguardo.depositar', $entrega, ['destino' => 'resguardo'], ['destino' => 'deposito_bancario', 'movimiento' => $movimiento->uuid]);
            $this->outbox->registrar('caja.efectivo_depositado', 'caja', $boveda->id, [
                'entrega' => $entrega->uuid, 'boveda' => $boveda->uuid, 'movimiento' => $movimiento->uuid,
                'monto' => (string) $entrega->monto_recibido, 'cuenta_bancaria' => $cuentaBancariaUuid,
            ]);

            return $entrega;
        });
    }

    /** Destino del resguardo: traspaso a otra caja (fondeo) con transferencia en dos fases. */
    public function trasladar(string $entregaUuid, User $usuario, string $cajaDestinoUuid): EntregaEfectivo
    {
        return DB::transaction(function () use ($entregaUuid, $usuario, $cajaDestinoUuid) {
            [$entrega, $boveda] = $this->paraDestinar($entregaUuid, $usuario, Permisos::BOVEDA_TRASPASAR);
            $sesion = SesionCaja::query()->findOrFail($boveda->sesion_vigente_id);
            /** @var BigDecimal $monto */
            $monto = $entrega->monto_recibido;
            $transferencia = $this->transferencias->enviar($sesion->uuid, $cajaDestinoUuid, $monto, $usuario, 'Traslado de entrega '.$entrega->folio);

            $entrega->forceFill([
                'destino' => DestinoEntrega::Transferencia,
                'destino_referencia_uuid' => $transferencia->uuid,
                'destino_registrado_en' => Carbon::now(),
            ])->save();
            $this->auditoria->registrar('caja.resguardo.trasladar', $entrega, ['destino' => 'resguardo'], ['destino' => 'transferencia', 'transferencia' => $transferencia->uuid]);

            return $entrega;
        });
    }

    /**
     * Alerta (outbox caja.entrega_pendiente con destinatarios) de entregas sin recibir más de N
     * minutos (configuraciones 'caja.entrega_alerta_minutos' de la empresa; por defecto 30). Una vez por entrega.
     */
    public function alertarPendientes(?int $minutos = null): int
    {
        $empresaId = app(ContextoEmpresa::class)->idRequerido();
        $minutos ??= self::minutosAlerta($empresaId);
        $limite = Carbon::now()->subMinutes($minutos);

        return DB::transaction(function () use ($limite, $minutos) {
            $pendientes = EntregaEfectivo::query()->where('estado', EstadoEntregaEfectivo::PendienteRecepcion->value)
                ->whereNull('alerta_pendiente_en')->where('registrada_en', '<=', $limite)
                ->lockForUpdate()->get();

            foreach ($pendientes as $entrega) {
                $caja = Caja::query()->findOrFail($entrega->caja_id);
                $destinatarios = User::query()->whereIn('id', array_filter([$entrega->recibido_por, $entrega->entregado_por, $this->asignaciones->encargadoVigente($caja)?->usuario_id]))
                    ->pluck('uuid')->values()->all();
                $this->outbox->registrar('caja.entrega_pendiente', 'sesion_caja', $entrega->sesion_id, [
                    'entrega' => $entrega->uuid, 'caja' => $caja->uuid, 'monto' => (string) $entrega->monto,
                    'minutos' => $minutos, 'destinatarios' => $destinatarios,
                ]);
                $entrega->forceFill(['alerta_pendiente_en' => Carbon::now()])->save();
            }

            return $pendientes->count();
        });
    }

    public static function minutosAlerta(int $empresaId): int
    {
        $valor = DB::table('configuraciones')->where('empresa_id', $empresaId)->where('clave', 'caja.entrega_alerta_minutos')->value('valor');
        $decodificado = $valor !== null ? json_decode((string) $valor, true) : null;

        return is_numeric($decodificado) ? max(1, (int) $decodificado) : (int) config('caja.entrega_alerta_minutos', 30);
    }

    /**
     * @return array{0: EntregaEfectivo, 1: Caja}
     */
    private function paraDestinar(string $entregaUuid, User $usuario, string $permiso): array
    {
        $entrega = $this->bloquear($entregaUuid);
        if ($entrega->estado !== EstadoEntregaEfectivo::Recibida || $entrega->destino !== DestinoEntrega::Resguardo) {
            throw new ErrorCaja('entrega_no_en_resguardo', 'La entrega no está en resguardo (o ya tiene destino).', null, 409);
        }
        $boveda = Caja::query()->whereKey($entrega->caja_resguardo_id)->firstOrFail();
        $this->autorizador->verificar($usuario, $permiso, $boveda->ambito(), $entrega->monto_recibido);
        if (! $boveda->cicloAbierto()) {
            throw new ErrorCaja('boveda_sin_sesion', "La bóveda {$boveda->codigo} no tiene una sesión abierta.", null, 409);
        }

        return [$entrega, $boveda];
    }

    private function resolverBoveda(User $coordinadora, ?string $cajaResguardoUuid, Caja $origen): Caja
    {
        $bovedas = $this->asignaciones->bovedasDe($coordinadora);
        if ($cajaResguardoUuid !== null) {
            $bovedas = array_values(array_filter($bovedas, fn (Caja $c) => $c->uuid === $cajaResguardoUuid));
        }
        $bovedas = array_values(array_filter($bovedas, fn (Caja $c) => $c->id !== $origen->id && $c->cicloAbierto()));
        if ($bovedas === []) {
            throw new ErrorCaja('boveda_sin_sesion', 'La coordinadora no tiene una bóveda asignada con sesión abierta para resguardar el efectivo.', null, 409);
        }
        if (count($bovedas) > 1) {
            throw new ErrorCaja('boveda_ambigua', 'Indique la bóveda de resguardo (caja_resguardo_uuid).');
        }

        return $bovedas[0];
    }

    /**
     * @param  list<array{denominacion: Denominacion, cantidad: int, importe: BigDecimal}>  $renglones
     */
    private function guardarDesglose(EntregaEfectivo $entrega, string $momento, array $renglones): void
    {
        foreach ($renglones as $r) {
            if ($r['cantidad'] === 0) {
                continue;
            }
            EntregaDenominacion::query()->create([
                'entrega_id' => $entrega->id,
                'momento' => $momento,
                'denominacion_id' => $r['denominacion']->id,
                'cantidad' => $r['cantidad'],
                'importe' => $r['importe'],
            ]);
        }
    }

    private function bloquear(string $uuid): EntregaEfectivo
    {
        return EntregaEfectivo::query()->where('uuid', $uuid)->lockForUpdate()->first()
            ?? throw new ErrorCaja('entrega_no_encontrada', 'Entrega de efectivo no encontrada.', null, 404);
    }

    /** Uso interno de pruebas/consultas: transferencia ligada a una entrega trasladada. */
    public static function transferenciaDe(EntregaEfectivo $entrega): ?TransferenciaCaja
    {
        return $entrega->destino === DestinoEntrega::Transferencia
            ? TransferenciaCaja::query()->where('uuid', $entrega->destino_referencia_uuid)->first()
            : null;
    }
}
