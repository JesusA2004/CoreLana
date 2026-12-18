<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Creditos\Datos\DatosAplicacionPago;
use App\Dominios\Creditos\Enums\ClaseTransaccion;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Desembolsos\Datos\ContextoEjecucion;
use App\Dominios\Desembolsos\Datos\ResultadoEjecucion;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso;
use App\Dominios\Desembolsos\Enums\MetodoDesembolso;
use App\Dominios\Desembolsos\Enums\TipoDescuento;
use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Dominios\Desembolsos\Modelos\DescuentoDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\LiquidacionDesembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Permisos;
use App\Dominios\Fondeo\Datos\ContextoElegibilidad;
use App\Dominios\Fondeo\Excepciones\ErrorFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Servicios\AsignadorFuenteFondeo;
use App\Dominios\Reestructuras\Contratos\ConsultaLiquidacionesRenovacion;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ejecución del desembolso. El NÚCLEO (aplicar) corre en UNA transacción con este orden de bloqueo:
 *   solicitud FOR UPDATE → créditos (nuevo + a liquidar) FOR UPDATE por id ascendente → sesión de caja
 * (el mismo orden crédito → caja que usa Créditos/Pagos) y hace, todo o nada:
 *   movimiento de caja (efectivo) → ServicioCredito::activar → liquidación DESCUENTO de créditos anteriores →
 *   asignación de fondeo → póliza desembolso.ejecutado → fila inmutable `desembolsos` → solicitud ejecutada
 *   + historial + auditoría + outbox `desembolsos.desembolso_ejecutado`.
 *
 * Bloqueos de persona: se verifican al autorizar y otra vez aquí antes de ejecutar (el rechazo queda
 * registrado). Cada ejecución expuesta usa Idempotencia (cabecera Idempotency-Key); además la ejecución es
 * idempotente por solicitud (una solicitud ⇒ un desembolso; UNIQUE en BD).
 */
final class ServicioDesembolsos
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Folios $folios,
        private readonly Idempotencia $idempotencia,
        private readonly BitacoraSolicitud $bitacora,
        private readonly ServicioSolicitudesDesembolso $solicitudes,
        private readonly ServicioCredito $creditos,
        private readonly ServicioCaja $caja,
        private readonly ContabilizadorDesembolsos $contabilizador,
        private readonly ConfiguracionDesembolsos $configuracion,
        private readonly FechaNegocio $fechas,
        private readonly ConsultaLiquidacionesRenovacion $reestructuras,
    ) {}

    // ------------------------------------------------------------------ efectivo en sucursal

    /**
     * Entrega en efectivo desde la caja del operador (ServicioCaja::sesionParaOperar). Si la caja (sesión
     * normal) no tiene efectivo suficiente, Caja rechaza: la solicitud queda EN PROCESO con observación y
     * se reintenta con otra Idempotency-Key cuando haya efectivo.
     */
    public function ejecutarEfectivo(SolicitudDesembolso $solicitud, User $operador, string $claveIdempotencia, ?string $cajaUuid = null, ?string $fechaValor = null): ResultadoEjecucion
    {
        $this->autorizador->verificar($operador, Permisos::EJECUTAR_EFECTIVO, $solicitud->ambito(), $solicitud->neto_a_entregar);
        if ($solicitud->metodo !== MetodoDesembolso::EfectivoCaja) {
            throw new ErrorDesembolso('metodo_distinto', 'La solicitud no es de entrega en efectivo.', ['metodo' => $solicitud->metodo->value]);
        }
        $this->solicitudes->exigirSinBloqueos($solicitud, 'ejecucion', $operador);
        $fecha = $fechaValor !== null ? FechaNegocio::de($fechaValor) : $this->fechas->hoy();

        $r = $this->idempotencia->ejecutar('desembolsos.ejecutar_efectivo', $claveIdempotencia, [
            'solicitud' => $solicitud->uuid, 'caja' => $cajaUuid, 'fecha_valor' => $fecha->toDateString(),
        ], function () use ($solicitud, $operador, $cajaUuid, $fecha): ResultadoOperacion {
            $resultado = $this->efectivoEnTransaccion($solicitud, $operador, $cajaUuid, $fecha);

            return new ResultadoOperacion($resultado->aArreglo(), 'solicitud_desembolso', $solicitud->id);
        }, $operador->id);

        return ResultadoEjecucion::desdeArreglo($r->respuesta);
    }

    private function efectivoEnTransaccion(SolicitudDesembolso $solicitud, User $operador, ?string $cajaUuid, CarbonImmutable $fecha): ResultadoEjecucion
    {
        $s = $this->solicitudes->bloquear($solicitud);
        if ($s->estado === EstadoSolicitudDesembolso::Ejecutada) {
            return $this->resultadoDe($s);
        }
        if (! $s->estado->ejecutable()) {
            throw ErrorDesembolso::estadoInvalido($s->estado->value, 'ejecutar');
        }
        if ($s->estado !== EstadoSolicitudDesembolso::EnProceso) {
            $this->bitacora->transicion($s, EstadoSolicitudDesembolso::EnProceso, $operador->id, 'Entrega en efectivo');
        }

        try {
            DB::transaction(fn () => $this->aplicar($s, $this->medioEfectivo($s, $operador, $cajaUuid, $fecha, 'sucursal')));
        } catch (ErrorCaja $e) {
            if ($e->codigo !== 'caja.efectivo_insuficiente') {
                throw $e;
            }
            $this->bitacora->evento($s, 'observacion', 'efectivo_insuficiente', $e->getMessage(), $operador->id, $e->detalles ?? []);

            return $this->resultadoDe($s->refresh());
        }

        return $this->resultadoDe($s->refresh());
    }

    /**
     * Cierre que, YA con los créditos bloqueados, resuelve la sesión de caja y registra la salida de efectivo.
     *
     * @return Closure(SolicitudDesembolso, Credito, string): ContextoEjecucion
     */
    public function medioEfectivo(SolicitudDesembolso $s, User $operador, ?string $cajaUuid, CarbonImmutable $fecha, string $canal, ?int $rutaId = null, ?int $coberturaId = null, ?string $uuidCampo = null): Closure
    {
        return function (SolicitudDesembolso $s, Credito $credito, string $desembolsoUuid) use ($operador, $cajaUuid, $fecha, $canal, $rutaId, $coberturaId, $uuidCampo): ContextoEjecucion {
            $sesion = $this->caja->sesionParaOperar($operador, $cajaUuid, $s->sucursal_id);
            /** @var Caja $caja */
            $caja = Caja::query()->findOrFail($sesion->caja_id);
            if (! $caja->permite_desembolsos) {
                throw new ErrorDesembolso('caja_sin_desembolsos', 'La caja no está habilitada para desembolsos.', ['caja_uuid' => $caja->uuid]);
            }
            $this->autorizador->verificar($operador, $canal === 'campo' ? Permisos::EJECUTAR_CAMPO : Permisos::EJECUTAR_EFECTIVO, $caja->ambito(), $s->neto_a_entregar);
            $movimientoUuid = null;
            $metadatos = [];
            if ($s->neto_a_entregar->isPositive()) {
                $movimiento = $this->caja->registrarMovimiento(new RegistroMovimientoCaja(
                    sesionUuid: $sesion->uuid,
                    tipo: TipoMovimientoCaja::DesembolsoEfectivo,
                    monto: (string) $s->neto_a_entregar,
                    medio: MedioCaja::Efectivo,
                    usuario: $operador,
                    origenTipo: 'desembolso',
                    origenUuid: $desembolsoUuid,
                    fechaValor: $fecha,
                    concepto: mb_substr('Desembolso '.$s->folio.' contrato '.$credito->numero_contrato, 0, 250),
                    moneda: $s->moneda,
                    metadatos: ['solicitud_desembolso_uuid' => $s->uuid, 'credito_uuid' => $credito->uuid],
                    rutaId: $rutaId,
                    coberturaId: $coberturaId,
                ));
                $movimientoUuid = $movimiento->uuid;
                $metadatos = array_intersect_key((array) $movimiento->metadatos, ['alerta_efectivo_insuficiente' => true]);
            }
            if ($sesion->numero_ciclo === null) {
                $metadatos['sesion_continuidad'] = true;
            }

            return new ContextoEjecucion(
                operador: $operador,
                canal: $canal,
                fechaValor: $fecha,
                dispersadoEn: CarbonImmutable::now(),
                medio: ['tipo' => 'caja', 'id' => $caja->id, 'uuid' => $caja->uuid, 'cuenta' => $caja->cuenta_contable_efectivo],
                cajaId: $caja->id,
                sesionCajaId: $sesion->id,
                movimientoCajaUuid: $movimientoUuid,
                rutaId: $rutaId,
                coberturaId: $coberturaId,
                uuidOperacionCampo: $uuidCampo,
                metadatos: $metadatos,
            );
        };
    }

    // ------------------------------------------------------------------ cheque / orden de pago

    /**
     * Cheque u orden de pago en corresponsal: se registra cuando el documento se entrega (con su número de
     * cheque / referencia). La salida de banco la concilia Tesorería con el cobro.
     */
    public function ejecutarDocumento(SolicitudDesembolso $solicitud, User $operador, string $claveIdempotencia, string $referencia, ?string $fechaValor = null): ResultadoEjecucion
    {
        $this->autorizador->verificar($operador, Permisos::EJECUTAR_DOCUMENTO, $solicitud->ambito(), $solicitud->neto_a_entregar);
        if (! in_array($solicitud->metodo, [MetodoDesembolso::Cheque, MetodoDesembolso::OrdenPagoCorresponsal], true)) {
            throw new ErrorDesembolso('metodo_distinto', 'La solicitud no es por cheque u orden de pago.', ['metodo' => $solicitud->metodo->value]);
        }
        $referencia = trim($referencia);
        if ($referencia === '' || mb_strlen($referencia) > 60) {
            throw new ErrorDesembolso('referencia_requerida', 'El número de cheque / referencia de la orden es obligatorio (máx. 60).');
        }
        $this->solicitudes->exigirSinBloqueos($solicitud, 'ejecucion', $operador);
        $fecha = $fechaValor !== null ? FechaNegocio::de($fechaValor) : $this->fechas->hoy();

        $r = $this->idempotencia->ejecutar('desembolsos.ejecutar_documento', $claveIdempotencia, [
            'solicitud' => $solicitud->uuid, 'referencia' => $referencia, 'fecha_valor' => $fecha->toDateString(),
        ], function () use ($solicitud, $operador, $referencia, $fecha): ResultadoOperacion {
            $s = $this->solicitudes->bloquear($solicitud);
            if ($s->estado !== EstadoSolicitudDesembolso::Ejecutada) {
                if (! $s->estado->ejecutable()) {
                    throw ErrorDesembolso::estadoInvalido($s->estado->value, 'ejecutar');
                }
                if ($s->estado !== EstadoSolicitudDesembolso::EnProceso) {
                    $this->bitacora->transicion($s, EstadoSolicitudDesembolso::EnProceso, $operador->id, 'Entrega de documento');
                }
                $this->aplicar($s, fn (SolicitudDesembolso $s) => new ContextoEjecucion(
                    operador: $operador,
                    canal: 'documento',
                    fechaValor: $fecha,
                    dispersadoEn: CarbonImmutable::now(),
                    medio: $this->medioBancario($s),
                    cuentaBancariaId: $s->cuenta_bancaria_id,
                    referenciaBancaria: $referencia,
                ));
            }

            return new ResultadoOperacion($this->resultadoDe($s->refresh())->aArreglo(), 'solicitud_desembolso', $s->id);
        }, $operador->id);

        return ResultadoEjecucion::desdeArreglo($r->respuesta);
    }

    /**
     * @return array{tipo: string, id: int, uuid: string|null, cuenta: string}
     */
    public function medioBancario(SolicitudDesembolso $s): array
    {
        /** @var CuentaBancaria|null $cuenta */
        $cuenta = $s->cuenta_bancaria_id !== null ? CuentaBancaria::query()->find($s->cuenta_bancaria_id) : null;
        if ($cuenta === null) {
            throw new ErrorDesembolso('cuenta_bancaria_requerida', 'El método requiere la cuenta bancaria de la empresa que dispersa.');
        }
        $codigo = $cuenta->cuenta_contable_id !== null ? DB::table('cuentas_contables')->where('id', $cuenta->cuenta_contable_id)->value('codigo') : null;

        return ['tipo' => 'cuenta_bancaria', 'id' => $cuenta->id, 'uuid' => $cuenta->uuid, 'cuenta' => is_string($codigo) ? $codigo : $this->configuracion->cuenta('cuenta_bancos')];
    }

    // ------------------------------------------------------------------ núcleo

    /**
     * Núcleo de la ejecución (requiere transacción abierta y la solicitud bloqueada en en_proceso).
     *
     * @param  Closure(SolicitudDesembolso, Credito, string): ContextoEjecucion  $contexto  se invoca con los créditos ya bloqueados
     */
    public function aplicar(SolicitudDesembolso $s, Closure $contexto): Desembolso
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('ServicioDesembolsos::aplicar requiere una transacción abierta.');
        }
        if ($s->estado !== EstadoSolicitudDesembolso::EnProceso) {
            throw ErrorDesembolso::estadoInvalido($s->estado->value, 'aplicar');
        }
        $descuentos = DescuentoDesembolso::query()->where('solicitud_desembolso_id', $s->id)->orderBy('id')->get();

        // 1) Créditos en orden de id ascendente (nuevo + anteriores a liquidar).
        $ids = array_values(array_unique(array_merge([$s->credito_id], $descuentos->pluck('credito_liquidado_id')->filter()->map(fn ($v) => (int) $v)->all())));
        sort($ids);
        $bloqueados = Credito::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        /** @var Credito $credito */
        $credito = $bloqueados->get($s->credito_id);
        if ($credito->estado !== EstadoCredito::PendienteDesembolso) {
            throw new ErrorDesembolso('credito_no_pendiente', 'El crédito no está pendiente de desembolso.', ['estado' => $credito->estado->value], 409);
        }

        $desembolsoUuid = (string) Str::uuid7();
        // 2) Medio (sesión de caja + movimiento de efectivo, o cuenta bancaria). Después de bloquear créditos.
        $ctx = $contexto($s, $credito, $desembolsoUuid);

        // 3) Liquidaciones vigentes a la fecha valor: si la cotización cambió, hay que recotizar (nueva ronda).
        foreach ($descuentos->where('tipo', TipoDescuento::LiquidacionCredito) as $d) {
            /** @var Credito $anterior */
            $anterior = $bloqueados->get($d->credito_liquidado_id);
            $vigente = $anterior->estado->esActivo() ? Decimal::monto((string) $this->creditos->cotizarLiquidacion($anterior->uuid, $ctx->fechaValor)['total']) : null;
            if ($vigente === null || ! $vigente->isEqualTo($d->monto)) {
                throw new ErrorDesembolso('liquidacion_desactualizada', 'La liquidación del crédito anterior cambió: recotice la solicitud (requiere nueva autorización).', [
                    'credito' => $anterior->numero_contrato, 'cotizado' => (string) $d->monto, 'vigente' => $vigente !== null ? Decimal::texto($vigente) : null,
                ], 409);
            }
        }

        // Relaciones registradas por Reestructuras (renovación/refinanciamiento/unificación aplicada): se le
        // informa cada liquidación en esta misma transacción. Se consulta antes de activar y de liquidar.
        $relacionados = [];
        if ($descuentos->contains('tipo', TipoDescuento::LiquidacionCredito)) {
            foreach ($this->reestructuras->paraCreditoNuevo($credito->uuid, $ctx->fechaValor)->creditos ?? [] as $c) {
                $relacionados[$c->creditoUuid] = true;
            }
        }

        // 4) Activación del crédito (calendario desde la fecha real de desembolso).
        $activo = $this->creditos->activar($credito->uuid, $ctx->fechaValor, $desembolsoUuid, $ctx->operador);

        // 5) Liquidación de créditos anteriores con pago DESCUENTO (operación refinanciamiento).
        $puente = $this->configuracion->cuenta('cuenta_puente_refinanciamiento');
        $liquidaciones = [];
        foreach ($descuentos->where('tipo', TipoDescuento::LiquidacionCredito) as $d) {
            /** @var Credito $anterior */
            $anterior = $bloqueados->get($d->credito_liquidado_id);
            $origen = (string) Str::uuid7();
            $res = $this->creditos->aplicarPago(new DatosAplicacionPago(
                creditoUuid: $anterior->uuid,
                monto: (string) $d->monto,
                fechaValor: $ctx->fechaValor,
                origenUuid: $origen,
                operador: $ctx->operador,
                clase: ClaseTransaccion::Descuento,
                estrategiaExcedente: EstrategiaExcedente::PagoAdelantado,
                operacion: 'refinanciamiento',
                cuentaMedioPago: $puente,
                origenTipo: 'desembolso_refinanciamiento',
                referencia: $s->folio,
            ));
            if (isset($relacionados[$anterior->uuid])) {
                $this->reestructuras->registrarLiquidacion($anterior->uuid, $credito->uuid, (string) $d->monto, $res->movimientoUuid);
            } else {
                // Renovación tramitada en Originación: la relación entre créditos nace aquí, ya liquidada (G16).
                $tipoRelacion = in_array($credito->origen_credito, ['renovacion', 'refinanciamiento', 'unificacion'], true) ? (string) $credito->origen_credito : 'renovacion';
                $this->reestructuras->registrarRelacionLiquidada($anterior->uuid, $credito->uuid, $tipoRelacion, (string) $d->monto, $res->movimientoUuid, $ctx->fechaValor);
            }
            $liquidaciones[] = ['uuid' => $origen, 'descuento' => $d, 'anterior' => $anterior, 'resultado' => $res];
        }

        // 6) Fondeo: la asignación no detiene el desembolso (ADR 0006); si falla queda observación.
        $observaciones = [];
        $fuenteId = $activo->fuente_fondeo_id;
        if ($fuenteId !== null) {
            try {
                DB::transaction(function () use ($activo, $fuenteId, $ctx): void {
                    /** @var FuenteFondeo $fuente */
                    $fuente = FuenteFondeo::query()->findOrFail($fuenteId);
                    app(AsignadorFuenteFondeo::class)->asignar($activo->id, $fuente, new ContextoElegibilidad(
                        $activo->producto_crediticio_id, $activo->sucursal_id, (string) $activo->monto, null, $activo->moneda, $ctx->fechaValor->toDateString(),
                    ), clienteId: $activo->cliente_id, usuarioId: $ctx->operador->id);
                });
            } catch (ErrorFondeo $e) {
                $observaciones[] = ['codigo' => 'fondeo_no_asignado', 'mensaje' => mb_substr($e->getMessage(), 0, 250)];
            }
        }

        // 7) Póliza (o contabilización pendiente si falta regla).
        $contable = $this->contabilizador->contabilizar($s, $activo, $desembolsoUuid, $ctx->fechaValor, $ctx->medio, $ctx->operador->id);
        if ($contable['estado'] === 'pendiente') {
            $observaciones[] = ['codigo' => 'contabilizacion_pendiente', 'mensaje' => 'Sin regla contable para desembolso.ejecutado: se registró como pendiente.'];
        }
        if (($ctx->metadatos['alerta_efectivo_insuficiente'] ?? false) === true) {
            $observaciones[] = ['codigo' => 'efectivo_insuficiente_continuidad', 'mensaje' => 'Entregado desde sesión de continuidad sin efectivo suficiente: Caja generó alerta.'];
        }

        // 8) Registro inmutable del desembolso.
        $categorias = ['apertura' => Decimal::cero(), 'seguro' => Decimal::cero(), 'subproductos' => Decimal::cero(), 'refinanciamiento' => Decimal::cero(), 'garantia' => Decimal::cero(), 'otros' => Decimal::cero()];
        foreach ($descuentos as $d) {
            $categorias[$d->categoria_lendus] = $categorias[$d->categoria_lendus]->plus($d->total);
        }
        /** @var Desembolso $desembolso */
        $desembolso = Desembolso::query()->create([
            'uuid' => $desembolsoUuid,
            'folio' => $this->folios->siguiente('desembolso', '', 'DS', 8),
            'solicitud_desembolso_id' => $s->id,
            'credito_id' => $credito->id,
            'sucursal_id' => $s->sucursal_id,
            'metodo' => $s->metodo,
            'canal' => $ctx->canal,
            'moneda' => $s->moneda,
            'monto_credito' => $s->monto_credito,
            'descuento_apertura' => Decimal::texto($categorias['apertura']),
            'descuento_seguro' => Decimal::texto($categorias['seguro']),
            'descuento_subproductos' => Decimal::texto($categorias['subproductos']),
            'descuento_refinanciamiento' => Decimal::texto($categorias['refinanciamiento']),
            'descuento_garantia_liquida' => Decimal::texto($categorias['garantia']),
            'descuento_otros' => Decimal::texto($categorias['otros']),
            'total_descuentos' => $s->total_descuentos,
            'monto_neto_entregado' => $s->neto_a_entregar,
            'fecha_valor' => $ctx->fechaValor->toDateString(),
            'dispersado_en' => $ctx->dispersadoEn,
            'registrado_en' => CarbonImmutable::now(),
            'referencia_bancaria' => $ctx->referenciaBancaria,
            'clave_rastreo' => $ctx->claveRastreo,
            'cuenta_bancaria_id' => $ctx->cuentaBancariaId,
            'caja_id' => $ctx->cajaId,
            'sesion_caja_id' => $ctx->sesionCajaId,
            'movimiento_caja_uuid' => $ctx->movimientoCajaUuid,
            'intento_desembolso_id' => $ctx->intentoId,
            'operado_por' => $ctx->operador->id,
            'ruta_id' => $ctx->rutaId ?? $activo->ruta_id,
            'cobertura_id' => $ctx->coberturaId,
            'uuid_operacion_campo' => $ctx->uuidOperacionCampo,
            'cuenta_medio_pago' => $ctx->medio['cuenta'],
            'poliza_uuid' => $contable['poliza_uuid'],
            'contabilizacion' => $contable['estado'],
            'metadatos' => $ctx->metadatos + ($observaciones !== [] ? ['observaciones' => $observaciones] : []),
        ]);

        $tipoRelacion = match ($s->origen_credito) {
            'unificacion' => 'unifica',
            'refinanciamiento' => 'refinancia',
            default => 'renueva',
        };
        foreach ($liquidaciones as $l) {
            /** @var LiquidacionDesembolso $fila */
            $fila = LiquidacionDesembolso::query()->create([
                'uuid' => $l['uuid'],
                'desembolso_id' => $desembolso->id,
                'descuento_desembolso_id' => $l['descuento']->id,
                'credito_anterior_id' => $l['anterior']->id,
                'credito_nuevo_id' => $credito->id,
                'tipo_relacion' => $tipoRelacion,
                'monto' => $l['descuento']->monto,
                'movimiento_credito_uuid' => $l['resultado']->movimientoUuid,
                'liquidado' => $l['resultado']->liquidado,
                'estado_credito_anterior' => $l['resultado']->estadoCredito,
            ]);
            if (! $l['resultado']->liquidado) {
                $observaciones[] = ['codigo' => 'liquidacion_incompleta', 'mensaje' => 'El crédito '.$l['anterior']->numero_contrato.' no quedó liquidado.'];
            }
            // Evento propio (consumidores de reportes/notificaciones); la relación en Reestructuras ya se marcó arriba si existía.
            $this->outbox->registrar('desembolsos.credito_liquidado_por_renovacion', 'desembolso', $desembolso->id, [
                'liquidacion_uuid' => $fila->uuid,
                'desembolso_uuid' => $desembolso->uuid,
                'credito_anterior_uuid' => $l['anterior']->uuid,
                'credito_nuevo_uuid' => $credito->uuid,
                'tipo_relacion' => $tipoRelacion,
                'monto' => (string) $fila->monto,
                'liquidado' => $fila->liquidado,
                'movimiento_credito_uuid' => $fila->movimiento_credito_uuid,
                'fecha_valor' => $ctx->fechaValor->toDateString(),
            ]);
        }

        // 9) Solicitud ejecutada.
        foreach ($observaciones as $o) {
            $this->bitacora->evento($s, 'observacion', $o['codigo'], $o['mensaje'], $ctx->operador->id);
        }
        $this->bitacora->transicion($s, EstadoSolicitudDesembolso::Ejecutada, $ctx->operador->id, null, ['desembolso_uuid' => $desembolso->uuid, 'canal' => $ctx->canal]);
        $this->auditoria->registrar('desembolsos.desembolso.ejecutar', $desembolso, null, [
            'folio' => $desembolso->folio, 'monto_credito' => (string) $desembolso->monto_credito,
            'monto_neto_entregado' => (string) $desembolso->monto_neto_entregado, 'metodo' => $desembolso->metodo->value, 'canal' => $desembolso->canal,
        ], ['solicitud_desembolso_uuid' => $s->uuid, 'credito_uuid' => $credito->uuid]);
        $this->outbox->registrar('desembolsos.desembolso_ejecutado', 'desembolso', $desembolso->id, [
            'desembolso_uuid' => $desembolso->uuid,
            'folio' => $desembolso->folio,
            'solicitud_desembolso_uuid' => $s->uuid,
            'credito_uuid' => $credito->uuid,
            'numero_contrato' => $credito->numero_contrato,
            'persona_id' => $s->persona_id,
            'cliente_id' => $s->cliente_id,
            'sucursal_id' => $s->sucursal_id,
            'metodo' => $desembolso->metodo->value,
            'canal' => $desembolso->canal,
            'monto_credito' => (string) $desembolso->monto_credito,
            'total_descuentos' => (string) $desembolso->total_descuentos,
            'monto_neto_entregado' => (string) $desembolso->monto_neto_entregado,
            'fecha_valor' => $ctx->fechaValor->toDateString(),
            'registrado_en' => $desembolso->registrado_en->toIso8601String(),
            'poliza_uuid' => $desembolso->poliza_uuid,
            'contabilizacion' => $desembolso->contabilizacion,
            'operado_por' => $ctx->operador->id,
        ]);

        return $desembolso;
    }

    public function resultadoDe(SolicitudDesembolso $s): ResultadoEjecucion
    {
        /** @var Desembolso|null $d */
        $d = Desembolso::query()->where('solicitud_desembolso_id', $s->id)->first();
        /** @var Credito $credito */
        $credito = Credito::query()->findOrFail($s->credito_id);
        $observaciones = array_map(fn (array $o) => ['codigo' => (string) $o['codigo'], 'mensaje' => (string) $o['mensaje']], $s->observaciones);

        return new ResultadoEjecucion(
            solicitudUuid: $s->uuid,
            estado: $s->estado->value,
            desembolsoUuid: $d?->uuid,
            folio: $d?->folio,
            montoNeto: $d !== null ? (string) $d->monto_neto_entregado : null,
            creditoUuid: $credito->uuid,
            estadoCredito: $credito->estado->value,
            claveRastreo: $d?->clave_rastreo,
            observaciones: $observaciones,
        );
    }
}
