<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Creditos\Datos\DatosAplicacionPago;
use App\Dominios\Creditos\Datos\ResultadoAplicacion;
use App\Dominios\Creditos\Enums\ClaseTransaccion;
use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Pagos\Acciones\InstalarMediosPagoBase;
use App\Dominios\Pagos\Datos\DatosPagoBancario;
use App\Dominios\Pagos\Datos\DatosPagoCaja;
use App\Dominios\Pagos\Datos\DatosPagoCampo;
use App\Dominios\Pagos\Datos\ResultadoPago;
use App\Dominios\Pagos\Datos\SolicitudPago;
use App\Dominios\Pagos\Enums\CanalPago;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Enums\TramoCobranza;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Modelos\AplicacionPago;
use App\Dominios\Pagos\Modelos\HistorialEstadoPago;
use App\Dominios\Pagos\Modelos\MedioPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Modelos\Recibo;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Modelos\MovimientoBancario;
use App\Dominios\Tesoreria\Servicios\GeneradorReferenciaPago;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Contrato público del dominio Pagos (Sincronización, Tesorería, Caja, API).
 *
 * Regla de oro (ADR 0006): el pago se PERSISTE primero (estado registrado, idempotente por uuid
 * offline / movimiento bancario / fila de importación) y después se aplica. Lo que no cuadra se
 * aplica con observación (excedente → saldo a favor, crédito liquidado, caja cerrada → sesión de
 * continuidad) y lo que no se puede aplicar queda en_revision con alerta. Nunca se rechaza por
 * reglas de negocio ni se pierde.
 *
 * Orden de candados (igual en aplicar y reversar): crédito (FOR UPDATE) → pago → sesión de caja.
 * La aplicación llama ServicioCredito::aplicarPago en la MISMA transacción, con la cuenta del medio
 * de pago (caja o banco) para que la póliza pago.aplicado se genere atómicamente.
 */
final class ServicioPagos
{
    public const SERIE_PAGO = 'pago';

    public function __construct(
        private readonly ServicioCredito $creditos,
        private readonly ServicioCaja $caja,
        private readonly Folios $folios,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly AtribucionKpi $atribucion,
        private readonly ServicioRecibos $recibos,
        private readonly FechaNegocio $fechas,
    ) {}

    /** Pago en ventanilla: sesión de caja del cajero (o su sesión de continuidad). */
    public function registrarPagoCaja(DatosPagoCaja $datos): ResultadoPago
    {
        return $this->registrar($datos->solicitud($this->fechas->hoy()));
    }

    /**
     * Cobro de campo (gestor). Persiste primero y aplica después; devuelve estado + observaciones.
     * El mismo origenOfflineUuid devuelve siempre el mismo pago (ResultadoPago::repetido).
     */
    public function registrarPagoCampo(DatosPagoCampo $datos): ResultadoPago
    {
        return $this->registrar($datos->solicitud());
    }

    /** Pago desde un movimiento bancario (abono) — referencia de pago o crédito explícito. */
    public function registrarPagoBancario(DatosPagoBancario $datos): ResultadoPago
    {
        /** @var MovimientoBancario|null $movimiento */
        $movimiento = MovimientoBancario::query()->where('uuid', $datos->movimientoBancarioUuid)->first();
        if ($movimiento === null) {
            throw ErrorPago::noEncontrado('Movimiento bancario');
        }
        if (! $movimiento->abono->isPositive() || $movimiento->movimiento_revertido_id !== null) {
            throw new ErrorPago('movimiento_no_abono', 'Solo un abono bancario (no reverso) puede registrarse como pago.');
        }
        $existente = Pago::query()->where('movimiento_bancario_id', $movimiento->id)->first();
        if ($existente !== null) {
            return $this->resultado($existente, true);
        }

        $creditoUuid = $datos->creditoUuid;
        if ($creditoUuid === null && $movimiento->referencia_normalizada !== null && $movimiento->referencia_normalizada !== '') {
            $referencia = app(GeneradorReferenciaPago::class)->buscar($movimiento->referencia_normalizada);
            if ($referencia !== null && $referencia->referenciable_tipo === 'credito') {
                $creditoUuid = $referencia->referenciable_uuid
                    ?? Credito::query()->whereKey($referencia->referenciable_id)->value('uuid');
            }
        }
        $canal = CanalPago::tryFrom($datos->canal);
        if ($canal === null || $canal->usaCaja()) {
            throw new ErrorPago('canal_invalido', 'Canal inválido para un pago bancario.');
        }

        return $this->registrar(new SolicitudPago(
            canal: $canal,
            monto: (string) $movimiento->abono,
            fechaValor: $movimiento->fecha_valor,
            medioCodigo: $datos->medioCodigo,
            operador: $datos->operador,
            creditoUuid: $creditoUuid,
            referencia: $movimiento->referencia,
            operacion: $datos->operacion,
            estrategiaExcedente: $datos->estrategiaExcedente,
            cuentaBancariaId: $movimiento->cuenta_bancaria_id,
            movimientoBancarioId: $movimiento->id,
        ));
    }

    /**
     * Registra (persistencia idempotente) y aplica un pago.
     */
    public function registrar(SolicitudPago $s): ResultadoPago
    {
        [$pago, $nuevo] = DB::transaction(fn () => $this->persistir($s));
        if (! $nuevo) {
            return $this->resultado($pago, true);
        }

        return $this->aplicar($pago, $s->operador, $s->cajaUuid);
    }

    /**
     * Aplica un pago registrado (o en revisión). Nunca lanza por reglas de negocio: si la aplicación
     * falla, el efecto parcial se revierte (savepoint) y el pago queda en_revision con alerta.
     */
    public function aplicar(Pago $pago, ?User $usuario, ?string $cajaUuid = null, bool $resolucion = false): ResultadoPago
    {
        try {
            return DB::transaction(fn () => $this->aplicarEnTransaccion($pago->id, $usuario, $cajaUuid, $resolucion));
        } catch (Throwable $e) {
            if (self::esTransitorio($e)) {
                throw $e;
            }

            return DB::transaction(fn () => $this->enviarARevision($pago->id, $usuario, self::observacionDeError($e)));
        }
    }

    /**
     * Resolución del supervisor de un pago en revisión: opcionalmente le asigna el crédito correcto
     * y lo aplica. Si vuelve a fallar, sigue en revisión con la nueva observación.
     */
    public function aplicarEnRevision(string $pagoUuid, User $supervisor, ?string $creditoUuid = null): ResultadoPago
    {
        $pago = DB::transaction(function () use ($pagoUuid, $creditoUuid, $supervisor) {
            /** @var Pago|null $pago */
            $pago = Pago::query()->where('uuid', $pagoUuid)->lockForUpdate()->first();
            if ($pago === null) {
                throw ErrorPago::noEncontrado();
            }
            if ($pago->estado !== EstadoPago::EnRevision) {
                throw ErrorPago::transicionInvalida($pago->estado->value, EstadoPago::Aplicado->value);
            }
            if ($creditoUuid !== null) {
                /** @var Credito|null $credito */
                $credito = Credito::query()->where('uuid', $creditoUuid)->first();
                if ($credito === null) {
                    throw new ErrorPago('credito_no_encontrado', 'Crédito no encontrado.', null, 404);
                }
                if ($pago->credito_id !== null && $pago->credito_id !== $credito->id) {
                    throw new ErrorPago('credito_ya_asignado', 'El pago ya tiene crédito; no se reasigna.', null, 409);
                }
                if ($pago->credito_id === null) {
                    $atribucion = $this->atribucion->resolver($credito, User::query()->find($pago->operado_por), $pago->canal, $pago->registrado_en);
                    $pago->forceFill(['credito_id' => $credito->id, 'persona_id' => $credito->persona_id, 'sucursal_id' => $pago->sucursal_id ?? $credito->sucursal_id] + $atribucion)->save();
                    $this->auditoria->registrar('pagos.pago.credito_asignado', $pago, null, ['credito_uuid' => $credito->uuid], ['resuelto_por' => $supervisor->id]);
                }
            }

            return $pago;
        });

        return $this->aplicar($pago, $supervisor, null, true);
    }

    /**
     * Simula la aplicación (prelación real del motor) SIN persistir nada: la transacción se revierte.
     * Para el modo en línea de impresión en campo (ADR 0007).
     *
     * @return array<string, mixed>
     */
    public function simular(string $creditoUuid, mixed $monto, CarbonImmutable|string|null $fechaValor, ?User $operador, EstrategiaExcedente $estrategia = EstrategiaExcedente::PagoAdelantado): array
    {
        $solicitud = new SolicitudPago(CanalPago::Campo, $monto, $fechaValor ?? $this->fechas->hoy(), 'efectivo', $operador, creditoUuid: $creditoUuid, estrategiaExcedente: $estrategia);
        $resultado = null;
        try {
            DB::transaction(function () use ($solicitud, &$resultado) {
                /** @var Credito|null $credito */
                $credito = Credito::query()->where('uuid', $solicitud->creditoUuid)->lockForUpdate()->first();
                if ($credito === null) {
                    throw new ErrorPago('credito_no_encontrado', 'Crédito no encontrado.', null, 404);
                }
                $aplicacion = $this->creditos->aplicarPago(new DatosAplicacionPago(
                    creditoUuid: $credito->uuid,
                    monto: (string) $solicitud->monto,
                    fechaValor: $solicitud->fechaValor,
                    origenUuid: (string) Str::uuid7(),
                    operador: $solicitud->operador,
                    estrategiaExcedente: $solicitud->estrategiaExcedente,
                ));
                $resultado = app(ConstructorComprobante::class)->desdeSimulacion($credito, $solicitud, $aplicacion);

                throw new SimulacionTerminada;
            });
        } catch (SimulacionTerminada) {
            // Revertida a propósito: nada de lo simulado queda en la base.
        }

        /** @var array<string, mixed> $resultado */
        return $resultado;
    }

    /** Resultado de un pago existente (consulta / repetición idempotente). */
    public function resultado(Pago $pago, bool $repetido = false): ResultadoPago
    {
        /** @var Recibo|null $recibo */
        $recibo = Recibo::query()->where('pago_id', $pago->id)->first(['id', 'uuid', 'folio']);

        return new ResultadoPago($pago, $pago->estado->value, $pago->observaciones, $repetido, $recibo?->uuid, $recibo?->folio);
    }

    // ------------------------------------------------------------------ internos

    /**
     * @return array{0: Pago, 1: bool} pago y si es nuevo
     */
    private function persistir(SolicitudPago $s): array
    {
        $existente = $this->existente($s);
        if ($existente !== null) {
            return [$existente, false];
        }

        $medio = $this->medio($s->medioCodigo);
        if ($medio->requiere_caja && ! $s->canal->usaCaja()) {
            throw new ErrorPago('medio_invalido', "El medio {$medio->codigo} solo se recibe en caja.");
        }
        $credito = $this->resolverCredito($s);
        $ahora = CarbonImmutable::now();
        $atribucion = $credito !== null ? $this->atribucion->resolver($credito, $s->operador, $s->canal, $s->capturadoEn ?? $ahora)
            : ['ruta_id' => null, 'cobertura_id' => null, 'gestor_vigente_id' => null, 'gestor_operativo_id' => $s->canal === CanalPago::Campo ? $s->operador?->id : null];
        $sucursalId = $credito?->sucursal_id;
        $cuentaBancariaId = $s->cuentaBancariaId ?? ($medio->tipo->esBancario() ? $medio->cuenta_bancaria_id : null);

        $pago = new Pago([
            'folio' => $this->folios->siguiente(self::SERIE_PAGO, (string) ($sucursalId ?? 0), 'P'.($sucursalId ?? 0).'-', 8),
            'credito_id' => $credito?->id,
            'numero_contrato_capturado' => $credito === null ? mb_substr((string) ($s->numeroContrato ?? $s->referencia ?? ''), 0, 40) ?: null : null,
            'persona_id' => $credito?->persona_id,
            'sucursal_id' => $sucursalId,
            'monto' => $s->monto,
            'moneda' => $credito->moneda ?? 'MXN',
            'medio_pago_id' => $medio->id,
            'operacion' => $s->operacion,
            'clase_transaccion' => ClaseTransaccion::Pago->value,
            'estrategia_excedente' => $s->estrategiaExcedente->value,
            'fecha_valor' => $s->fechaValor,
            'registrado_en' => $ahora,
            'capturado_en' => $s->capturadoEn,
            'canal' => $s->canal,
            'origen_offline_uuid' => $s->origenOfflineUuid !== null ? strtolower($s->origenOfflineUuid) : null,
            'dispositivo_id' => $s->dispositivoId,
            'folio_ticket' => $s->folioTicket !== null && $s->folioTicket !== '' ? mb_substr($s->folioTicket, 0, 80) : null,
            'cuenta_bancaria_id' => $cuentaBancariaId,
            'movimiento_bancario_id' => $s->movimientoBancarioId,
            'referencia' => $s->referencia !== null ? mb_substr($s->referencia, 0, 60) : null,
            'referencia_externa' => $s->referenciaExterna !== null ? mb_substr($s->referenciaExterna, 0, 100) : null,
            'operado_por' => $s->operador?->id,
            'estado' => EstadoPago::Registrado,
            'importacion_id' => $s->importacionId,
            'fila_importacion' => $s->filaImportacion,
        ] + $atribucion);

        try {
            DB::transaction(fn () => $pago->save());
        } catch (UniqueConstraintViolationException $e) {
            // Carrera con la misma llave (offline / banco / fila): gana el primero; se devuelve ese.
            $existente = $this->existente($s);
            if ($existente === null) {
                throw $e;
            }

            return [$existente, false];
        }

        $this->historial($pago, null, EstadoPago::Registrado, $s->operador?->id, ['canal' => $s->canal->value, 'folio_ticket' => $s->folioTicket]);
        $this->auditoria->registrar('pagos.pago.registrado', $pago, null, [
            'folio' => $pago->folio, 'monto' => (string) $pago->monto, 'canal' => $pago->canal->value, 'medio' => $medio->codigo,
            'fecha_valor' => $pago->fecha_valor->toDateString(),
        ], ['credito_uuid' => $credito?->uuid, 'origen_offline_uuid' => $pago->origen_offline_uuid]);
        $this->outbox->registrar('pagos.pago_registrado', 'pago', $pago->id, [
            'pago_uuid' => $pago->uuid,
            'folio' => $pago->folio,
            'credito_uuid' => $credito?->uuid,
            'monto' => (string) $pago->monto,
            'fecha_valor' => $pago->fecha_valor->toDateString(),
            'canal' => $pago->canal->value,
            'medio' => $medio->codigo,
            'origen_offline_uuid' => $pago->origen_offline_uuid,
        ]);

        return [$pago, true];
    }

    private function existente(SolicitudPago $s): ?Pago
    {
        if ($s->origenOfflineUuid !== null) {
            return Pago::query()->where('origen_offline_uuid', strtolower($s->origenOfflineUuid))->first();
        }
        if ($s->movimientoBancarioId !== null) {
            return Pago::query()->where('movimiento_bancario_id', $s->movimientoBancarioId)->first();
        }
        if ($s->importacionId !== null && $s->filaImportacion !== null) {
            return Pago::query()->where('importacion_id', $s->importacionId)->where('fila_importacion', $s->filaImportacion)->first();
        }

        return null;
    }

    private function medio(string $codigo): MedioPago
    {
        /** @var MedioPago|null $medio */
        $medio = MedioPago::query()->where('codigo', $codigo)->first();
        if ($medio === null && ! MedioPago::query()->exists()) {
            app(InstalarMediosPagoBase::class)->ejecutar();
            $medio = MedioPago::query()->where('codigo', $codigo)->first();
        }
        if ($medio === null || ! $medio->activo) {
            throw new ErrorPago('medio_invalido', "El medio de pago {$codigo} no existe o está inactivo.");
        }

        return $medio;
    }

    private function resolverCredito(SolicitudPago $s): ?Credito
    {
        if ($s->creditoUuid !== null) {
            /** @var Credito|null $credito */
            $credito = Credito::query()->where('uuid', $s->creditoUuid)->first();

            return $credito;
        }
        $contrato = strtoupper(trim((string) $s->numeroContrato));
        if ($contrato === '') {
            return null;
        }
        /** @var Credito|null $credito */
        $credito = Credito::query()->where('numero_contrato', $contrato)->first();

        return $credito;
    }

    private function aplicarEnTransaccion(int $pagoId, ?User $usuario, ?string $cajaUuid, bool $resolucion): ResultadoPago
    {
        /** @var Pago $pago */
        $pago = Pago::query()->findOrFail($pagoId);
        if ($pago->estado->estaAplicado() || $pago->estado === EstadoPago::Reversado) {
            return $this->resultado($pago, true);
        }
        if ($pago->credito_id === null) {
            return $this->enviarARevision($pago->id, $usuario, ObservacionesPago::de('credito_no_identificado'));
        }

        // Orden de candados: crédito → pago → sesión de caja.
        /** @var Credito $credito */
        $credito = Credito::query()->whereKey($pago->credito_id)->lockForUpdate()->firstOrFail();
        /** @var Pago $pago */
        $pago = Pago::query()->whereKey($pagoId)->lockForUpdate()->firstOrFail();
        if ($pago->estado->estaAplicado() || $pago->estado === EstadoPago::Reversado) {
            return $this->resultado($pago, true);
        }

        /** @var MedioPago $medio */
        $medio = MedioPago::query()->findOrFail($pago->medio_pago_id);
        $operador = $pago->operado_por !== null ? User::query()->find($pago->operado_por) : null;
        $observaciones = [];
        $sesion = null;
        $cajaModelo = null;
        if ($pago->canal->usaCaja()) {
            if ($operador === null) {
                throw new ErrorPago('operador_requerido', 'Un cobro en caja requiere al operador.');
            }
            $sesion = $this->caja->sesionParaOperar($operador, $cajaUuid);
            /** @var Caja $cajaModelo */
            $cajaModelo = Caja::query()->findOrFail($sesion->caja_id);
            $cuentaMedio = $medio->cuenta_contable ?? $cajaModelo->cuenta_contable_efectivo;
        } else {
            $cuentaMedio = $medio->cuenta_contable ?? $this->cuentaContableBancaria($pago->cuenta_bancaria_id ?? $medio->cuenta_bancaria_id) ?? '1.1.02';
        }

        $aplicacion = $this->creditos->aplicarPago(new DatosAplicacionPago(
            creditoUuid: $credito->uuid,
            monto: (string) $pago->monto,
            fechaValor: $pago->fecha_valor,
            origenUuid: $pago->uuid,
            operador: $operador ?? $usuario,
            clase: ClaseTransaccion::from($pago->clase_transaccion),
            estrategiaExcedente: EstrategiaExcedente::from($pago->estrategia_excedente),
            operacion: $pago->operacion,
            cajaId: $cajaModelo?->id,
            sesionCajaId: $sesion?->id,
            rutaId: $pago->ruta_id,
            coberturaId: $pago->cobertura_id,
            cuentaMedioPago: $cuentaMedio,
            origenTipo: 'pago',
            referencia: $pago->referencia ?? $pago->referencia_externa,
        ));

        $cambios = [];
        if ($sesion !== null) {
            $movimiento = $this->caja->registrarMovimiento(new RegistroMovimientoCaja(
                sesionUuid: $sesion->uuid,
                tipo: TipoMovimientoCaja::IngresoPago,
                monto: (string) $pago->monto,
                medio: $medio->tipo->medioCaja(),
                usuario: $operador,
                origenTipo: 'pago',
                origenUuid: $pago->uuid,
                fechaValor: $pago->fecha_valor,
                concepto: 'Pago '.$pago->folio.' contrato '.$credito->numero_contrato,
                metadatos: ['pago_folio' => $pago->folio, 'canal' => $pago->canal->value],
                rutaId: $pago->ruta_id,
                coberturaId: $pago->cobertura_id,
            ));
            if (($movimiento->metadatos['continuidad'] ?? false) === true) {
                $observaciones[] = ObservacionesPago::de('cobro_en_continuidad');
            }
            $cambios += ['caja_id' => $movimiento->caja_id, 'sesion_caja_id' => $movimiento->sesion_id, 'movimiento_caja_id' => $movimiento->id];
        }

        foreach ($aplicacion->observaciones as $codigo) {
            $observaciones[] = ObservacionesPago::de($codigo);
        }
        if ($resolucion) {
            $observaciones[] = ObservacionesPago::de('resuelto_en_revision');
        }

        $this->registrarAplicaciones($pago, $credito, $aplicacion);

        /** @var SaldoCredito|null $saldo */
        $saldo = SaldoCredito::query()->where('credito_id', $credito->id)->first();
        $posterior = $saldo !== null ? $saldo->saldo_total : Decimal::monto(0);
        $aplicado = Decimal::monto($aplicacion->aplicado);
        $estado = $this->sinObservacionesRelevantes($observaciones) ? EstadoPago::Aplicado : EstadoPago::AplicadoConObservacion;
        $anterior = $pago->estado;

        $pago->forceFill($cambios + [
            'estado' => $estado,
            'persona_id' => $credito->persona_id,
            'sucursal_id' => $pago->sucursal_id ?? $credito->sucursal_id,
            'monto_aplicado' => $aplicado,
            'excedente' => Decimal::monto($aplicacion->excedente),
            'saldo_a_favor' => Decimal::monto($aplicacion->saldoAFavor),
            'saldo_posterior' => $posterior,
            // Saldo antes = después − efecto neto del movimiento (cargo/ajuste +, pago/condonación −).
            'saldo_anterior' => $posterior->minus(ConstructorComprobante::efectoNeto($aplicacion->movimientoUuid)),
            'dias_atraso_contrato' => $aplicacion->diasAtrasoContrato,
            'movimiento_credito_uuid' => $aplicacion->movimientoUuid,
            'poliza_uuid' => $aplicacion->polizaUuid,
            'observaciones' => array_merge($pago->estado === EstadoPago::EnRevision ? $pago->observaciones : [], $observaciones),
            'extemporaneo' => $this->esExtemporaneo($pago->fecha_valor),
            'aplicado_en' => CarbonImmutable::now(),
            'aplicado_por' => $usuario->id ?? $operador?->id,
        ])->save();
        $this->historial($pago, $anterior, $estado, $usuario->id ?? $operador?->id, ['observaciones' => array_column($observaciones, 'codigo')]);

        $recibo = $this->recibos->emitir($pago, $credito, $usuario ?? $operador);

        $this->auditoria->registrar('pagos.pago.aplicado', $pago, ['estado' => $anterior->value], [
            'estado' => $estado->value, 'aplicado' => (string) $aplicado, 'excedente' => $aplicacion->excedente,
            'saldo_a_favor' => $aplicacion->saldoAFavor, 'movimiento_credito' => $aplicacion->movimientoUuid,
        ], ['credito_uuid' => $credito->uuid, 'observaciones' => array_column($observaciones, 'codigo')]);
        // Contrato con Comunicaciones (docs/comunicaciones.md): EXACTAMENTE estas llaves.
        $this->outbox->registrar('pagos.pago_aplicado', 'pago', $pago->id, [
            'pago_uuid' => $pago->uuid,
            'credito_uuid' => $credito->uuid,
            'monto' => (string) $pago->monto,
            'fecha' => $pago->fecha_valor->toDateString(),
            'cliente_persona_id' => $credito->persona_id,
            'credito_folio' => $credito->numero_contrato,
            'folio_recibo' => $recibo->folio,
            'recibo_uuid' => $recibo->uuid,
        ]);

        return new ResultadoPago($pago, $estado->value, $pago->observaciones, false, $recibo->uuid, $recibo->folio);
    }

    /**
     * @param  list<array{codigo: string, mensaje: string}>  $observaciones
     */
    private function sinObservacionesRelevantes(array $observaciones): bool
    {
        return $observaciones === [];
    }

    /**
     * Filas de aplicación (pago × cuota × concepto) a partir del movimiento de Créditos: solo los
     * detalles con efecto «pago» y «saldo_a_favor» (los ajustes/condonaciones que el motor genera al
     * liquidar no son dinero del pago).
     */
    private function registrarAplicaciones(Pago $pago, Credito $credito, ResultadoAplicacion $aplicacion): void
    {
        $ahora = CarbonImmutable::now();
        $vencimiento = $credito->fecha_vencimiento;
        $filas = [];
        foreach (ConstructorComprobante::detallesDePago($aplicacion->movimientoUuid) as $a) {
            $fechaCuota = $a['fecha_cuota'] !== null ? FechaNegocio::de($a['fecha_cuota']) : null;
            $esExcedente = $a['efecto'] === 'saldo_a_favor';
            $filas[] = [
                'empresa_id' => $pago->empresa_id,
                'pago_id' => $pago->id,
                'credito_id' => $credito->id,
                'cuota_id' => $a['cuota_id'],
                'cuota_uuid' => $a['cuota_uuid'],
                'numero_cuota' => $a['numero_cuota'],
                'fecha_cuota' => $fechaCuota?->toDateString(),
                'categoria' => $esExcedente ? 'saldo_a_favor' : $a['categoria'],
                'tipo_concepto' => $a['tipo_concepto'],
                'codigo_concepto' => $a['codigo'],
                'monto' => $a['monto'],
                'clase_transaccion' => $pago->clase_transaccion,
                'operacion' => $pago->operacion,
                'es_pago_adelantado' => $a['es_pago_adelantado'],
                'es_excedente' => $esExcedente,
                'dias_vencido_cuota' => $a['dias_vencido_cuota'],
                'dias_atraso_contrato' => $aplicacion->diasAtrasoContrato,
                'tramo' => ($esExcedente ? TramoCobranza::Sano : TramoCobranza::de($pago->fecha_valor, $fechaCuota, $vencimiento))->value,
                'gestor_vigente_id' => $pago->gestor_vigente_id,
                'gestor_operativo_id' => $pago->gestor_operativo_id,
                'fecha_valor' => $pago->fecha_valor->toDateString(),
                'registrado_en' => $ahora,
            ];
        }
        foreach (array_chunk($filas, 200) as $lote) {
            AplicacionPago::query()->insert($lote);
        }
    }

    /**
     * @param  array{codigo: string, mensaje: string}  $observacion
     */
    private function enviarARevision(int $pagoId, ?User $usuario, array $observacion): ResultadoPago
    {
        /** @var Pago $pago */
        $pago = Pago::query()->whereKey($pagoId)->lockForUpdate()->firstOrFail();
        if ($pago->estado !== EstadoPago::Registrado && $pago->estado !== EstadoPago::EnRevision) {
            return $this->resultado($pago, true);
        }
        $anterior = $pago->estado;
        $pago->forceFill([
            'estado' => EstadoPago::EnRevision,
            'observaciones' => array_merge($pago->observaciones, [$observacion]),
        ])->save();
        $this->historial($pago, $anterior, EstadoPago::EnRevision, $usuario?->id, ['observacion' => $observacion['codigo']]);
        $this->auditoria->registrar('pagos.pago.en_revision', $pago, ['estado' => $anterior->value], ['estado' => EstadoPago::EnRevision->value, 'motivo' => $observacion['codigo']]);
        $this->outbox->registrar('pagos.pago_en_revision', 'pago', $pago->id, [
            'pago_uuid' => $pago->uuid,
            'folio' => $pago->folio,
            'monto' => (string) $pago->monto,
            'fecha_valor' => $pago->fecha_valor->toDateString(),
            'canal' => $pago->canal->value,
            'motivo' => $observacion['codigo'],
            'mensaje' => $observacion['mensaje'],
            'sucursal_id' => $pago->sucursal_id,
            'operado_por' => $pago->operado_por,
        ]);

        return new ResultadoPago($pago, EstadoPago::EnRevision->value, $pago->observaciones);
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    public function historial(Pago $pago, ?EstadoPago $anterior, EstadoPago $nuevo, ?int $usuarioId, array $datos = []): void
    {
        HistorialEstadoPago::query()->create([
            'pago_id' => $pago->id,
            'estado_anterior' => $anterior?->value,
            'estado_nuevo' => $nuevo->value,
            'usuario_id' => $usuarioId,
            'datos' => array_filter($datos, fn ($v) => $v !== null && $v !== []) ?: null,
        ]);
    }

    /** ADR 0005: su corte natural (cobranza) ya estaba cerrado al aplicarse. */
    private function esExtemporaneo(CarbonImmutable $fechaValor): bool
    {
        return DB::table('cortes')->where('empresa_id', $this->empresaId())->where('tipo', 'cobranza')
            ->whereIn('estado', ['cerrando', 'cerrado'])->where('fecha_corte', '>=', $fechaValor->toDateString())->exists();
    }

    private function empresaId(): int
    {
        return app(ContextoEmpresa::class)->idRequerido();
    }

    private function cuentaContableBancaria(?int $cuentaBancariaId): ?string
    {
        if ($cuentaBancariaId === null) {
            return null;
        }
        $cuentaContableId = CuentaBancaria::query()->whereKey($cuentaBancariaId)->value('cuenta_contable_id');
        if ($cuentaContableId === null) {
            return null;
        }
        $codigo = CuentaContable::query()->whereKey((int) $cuentaContableId)->value('codigo');

        return is_string($codigo) ? $codigo : null;
    }

    /** @return array{codigo: string, mensaje: string} */
    private static function observacionDeError(Throwable $e): array
    {
        $codigo = match (true) {
            $e instanceof ErrorCredito && $e->codigo === 'creditos.no_encontrado' => 'credito_no_encontrado',
            $e instanceof ErrorCredito && $e->codigo === 'creditos.monto_invalido' => 'monto_invalido',
            $e instanceof ErrorCredito && $e->codigo === 'creditos.fecha_invalida' => 'fecha_invalida',
            $e instanceof ErrorCaja => 'caja_no_disponible',
            $e instanceof AuthorizationException => 'seguridad',
            default => 'error_aplicacion',
        };
        $detalle = $e instanceof ErrorCredito || $e instanceof ErrorCaja || $e instanceof ErrorPago ? ' ('.$e->codigo.')' : ' ('.class_basename($e).')';
        if ($codigo === 'error_aplicacion') {
            Log::warning('pagos.aplicacion_fallida', ['excepcion' => $e::class, 'mensaje' => mb_substr($e->getMessage(), 0, 500)]);
        }

        return ObservacionesPago::de($codigo, ObservacionesPago::mensaje($codigo).$detalle);
    }

    /** Errores de concurrencia/conexión: se propagan para que el llamador reintente (idempotente). */
    private static function esTransitorio(Throwable $e): bool
    {
        if (! $e instanceof QueryException) {
            return false;
        }
        $estado = (string) ($e->errorInfo[0] ?? '');

        return in_array($estado, ['40001', '40P01', '08000', '08003', '08006', '57P01'], true);
    }

    public function saldoTotal(Credito $credito): BigDecimal
    {
        $valor = SaldoCredito::query()->where('credito_id', $credito->id)->value('saldo_total');

        return Decimal::monto(is_string($valor) || $valor instanceof BigDecimal ? $valor : '0');
    }

    /** Sesión de caja vigente para un operador (utilidad de consulta para la API). */
    public function sesionDe(User $operador, ?string $cajaUuid = null): ?SesionCaja
    {
        return $this->caja->sesionAbiertaDeUsuario($operador, $cajaUuid);
    }
}
