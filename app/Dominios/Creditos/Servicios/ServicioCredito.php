<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Datos\AplicacionDetalle;
use App\Dominios\Creditos\Datos\DatosAplicacionPago;
use App\Dominios\Creditos\Datos\DatosCargo;
use App\Dominios\Creditos\Datos\DatosCondonacion;
use App\Dominios\Creditos\Datos\DatosMovimiento;
use App\Dominios\Creditos\Datos\RenglonLibro;
use App\Dominios\Creditos\Datos\ResultadoAplicacion;
use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Enums\ClaseTransaccion;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Enums\TipoMovimientoCredito;
use App\Dominios\Creditos\Enums\UsoSaldoAFavor;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\ConceptoCuota;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\DetalleMovimientoCredito;
use App\Dominios\Creditos\Modelos\MovimientoCredito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Modelos\VersionCondicionesCredito;
use App\Dominios\MotorFinanciero\Datos\AdeudoConcepto;
use App\Dominios\MotorFinanciero\Datos\AdeudoCuota;
use App\Dominios\MotorFinanciero\Datos\ConfiguracionPrelacion;
use App\Dominios\MotorFinanciero\Datos\Cuota as CuotaMotor;
use App\Dominios\MotorFinanciero\Datos\SolicitudPrepago;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoRecalculoPrepago;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\AplicadorPagos;
use App\Dominios\MotorFinanciero\Servicios\CalculadoraPrepago;
use App\Dominios\MotorFinanciero\Servicios\GeneradorCalendario;
use App\Dominios\MotorFinanciero\Servicios\GeneradorTablaAmortizacion;
use App\Dominios\Originacion\Modelos\CondicionesAprobadas;
use App\Dominios\Originacion\Modelos\Contrato;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Tesoreria\Servicios\GeneradorReferenciaPago;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Contrato público del dominio Créditos para Originación, Desembolsos, Pagos, Cobranza y Reestructuras.
 *
 * Todas las operaciones que mueven saldos:
 *  - abren (o se unen a) una transacción y bloquean la fila del crédito (FOR UPDATE) ANTES que
 *    cualquier otra fila financiera. Pagos llama aplicarPago() dentro de su propia transacción
 *    después de bloquear el crédito y luego la sesión de caja (orden: crédito → sesión de caja).
 *  - son idempotentes por (tipo, origen_tipo, origen_uuid): repetir devuelve el resultado original.
 *  - registran auditoría, outbox `creditos.*` y contabilidad en la misma transacción.
 */
final class ServicioCredito
{
    public function __construct(
        private readonly LibroCredito $libro,
        private readonly ConstructorCalendario $constructor,
        private readonly ConfiguracionMotorCredito $configuracion,
        private readonly CalculoMoratorioCredito $moratorio,
        private readonly CotizadorCredito $cotizador,
        private readonly ContabilizadorCreditos $contabilizador,
        private readonly ServicioCartera $cartera,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Autorizador $autorizador,
        private readonly FechaNegocio $fechas,
        private readonly ConciliadorDevengo $devengo,
        private readonly PoliticasCartera $politicas,
        private readonly ServicioPagoSostenido $pagoSostenido,
        private readonly AplicadorPagos $aplicador = new AplicadorPagos,
    ) {}

    // ------------------------------------------------------------------ alta y activación

    /**
     * Crea el crédito en pendiente_desembolso a partir de la solicitud lista para desembolso
     * (evento originacion.solicitud_lista_para_desembolso). Idempotente por solicitud.
     */
    public function crearDesdeSolicitud(string $solicitudUuid, ?int $usuarioId = null): Credito
    {
        return DB::transaction(function () use ($solicitudUuid, $usuarioId): Credito {
            /** @var SolicitudCredito $solicitud */
            $solicitud = SolicitudCredito::query()->where('uuid', $solicitudUuid)->lockForUpdate()->firstOrFail();

            /** @var Credito|null $existente */
            $existente = Credito::query()->where('solicitud_credito_id', $solicitud->id)->first();
            if ($existente !== null) {
                return $existente;
            }

            $condiciones = $solicitud->condicionesAprobadas ?? throw new ErrorCredito('sin_condiciones', 'La solicitud no tiene condiciones aprobadas.', [], 409);
            /** @var Contrato|null $contrato */
            $contrato = Contrato::query()->where('solicitud_credito_id', $solicitud->id)->where('estado', '<>', 'cancelado')->latest('id')->first();
            if ($contrato === null) {
                throw new ErrorCredito('sin_contrato', 'La solicitud no tiene contrato vigente.', [], 409);
            }
            $vp = $this->configuracion->versionPorId($condiciones->version_producto_id);

            $ciclo = (int) DB::table('clientes')->where('id', $solicitud->cliente_id)->value('ciclo') + 1;
            $zonaId = DB::table('sucursales')->where('id', $solicitud->sucursal_id)->value('zona_id');
            $etiquetas = DB::table('etiquetas_solicitud')->where('solicitud_credito_id', $solicitud->id)->orderBy('etiqueta')->pluck('etiqueta')->all();

            /** @var Credito $credito */
            $credito = Credito::query()->create([
                'numero_contrato' => $contrato->numero_contrato,
                'solicitud_credito_id' => $solicitud->id,
                'condiciones_aprobadas_id' => $condiciones->id,
                'contrato_id' => $contrato->id,
                'cliente_id' => $solicitud->cliente_id,
                'persona_id' => $solicitud->persona_id,
                'producto_crediticio_id' => $solicitud->producto_crediticio_id,
                'version_producto_id' => $condiciones->version_producto_id,
                'sucursal_id' => $solicitud->sucursal_id,
                'nodo_id' => $solicitud->nodo_id,
                'zona_id' => $zonaId,
                'ruta_id' => $solicitud->ruta_id,
                'promotor_usuario_id' => $condiciones->promotor_usuario_id,
                'coordinador_usuario_id' => $condiciones->coordinador_usuario_id,
                'fuente_fondeo_id' => $condiciones->fuente_fondeo_id,
                'grupo_id' => $condiciones->grupo_id,
                'ciclo' => max(1, $ciclo),
                'tipo_cliente' => $ciclo > 1 || $condiciones->origen_credito !== 'nuevo' ? 'renovacion' : 'nuevo',
                'origen_credito' => $condiciones->origen_credito,
                'estado' => EstadoCredito::PendienteDesembolso,
                'estado_cambiado_en' => Carbon::now(),
                'monto' => $condiciones->monto,
                'principal' => $condiciones->principal,
                'desembolso_neto' => $condiciones->desembolso_neto,
                'tasa_anual' => $condiciones->tasa_anual,
                'tasa_moratoria_anual' => $condiciones->tasa_moratoria_anual,
                'frecuencia' => $condiciones->frecuencia,
                'plazo' => $condiciones->plazo,
                'periodos_gracia' => $condiciones->periodos_gracia,
                'metodo_amortizacion' => $condiciones->metodo_amortizacion,
                'convencion_dias' => $condiciones->convencion_dias,
                'dias_tolerancia' => $vp->tolerancia_dias_moratorio,
                'fecha_desembolso_estimada' => $condiciones->fecha_desembolso_estimada,
                'fecha_primer_pago_estimada' => $condiciones->fecha_primer_pago_estimada,
                'etiquetas' => array_values(array_map('strval', $etiquetas)),
                'creado_por' => $usuarioId,
            ]);

            $this->libro->cambiarEstadoInicial($credito, $usuarioId);
            // Titular de la cartera: el gestor indicado; si no, el titular de la ruta del crédito (la meta de
            // cobranza es de quien cobra la ruta, G14); solo sin ruta, quien promovió el crédito.
            $titularRuta = $solicitud->ruta_id !== null
                ? DB::table('rutas')->where('empresa_id', $credito->empresa_id)->where('id', $solicitud->ruta_id)->value('gestor_titular_id')
                : null;
            $titular = $solicitud->gestor_usuario_id ?? ($titularRuta !== null ? (int) $titularRuta : null) ?? $condiciones->promotor_usuario_id;
            $this->cartera->asignarInicial($credito, $titular, $usuarioId);

            $this->auditoria->registrar('creditos.credito.creado', $credito, null, ['numero_contrato' => $credito->numero_contrato, 'monto' => (string) $credito->monto]);
            $this->outbox->registrar('creditos.credito_creado', 'credito', $credito->id, [
                'credito_uuid' => $credito->uuid,
                'numero_contrato' => $credito->numero_contrato,
                'solicitud_uuid' => $solicitud->uuid,
                'monto' => (string) $credito->monto,
                'desembolso_neto' => (string) $credito->desembolso_neto,
                'sucursal_id' => $credito->sucursal_id,
            ]);

            return $credito;
        });
    }

    /**
     * Activa el crédito con la fecha REAL del desembolso: genera versión 1 de condiciones, el
     * calendario desde esa fecha y asienta el adeudo total (movimiento desembolso). Idempotente por
     * desembolsoUuid. La contabilización desembolso.ejecutado la hace el dominio Desembolsos.
     */
    public function activar(string $creditoUuid, CarbonImmutable|string $fechaDesembolso, string $desembolsoUuid, ?User $usuario = null): Credito
    {
        $fecha = is_string($fechaDesembolso) ? FechaNegocio::de($fechaDesembolso) : $fechaDesembolso->startOfDay();

        return DB::transaction(function () use ($creditoUuid, $fecha, $desembolsoUuid, $usuario): Credito {
            $credito = $this->libro->bloquear($creditoUuid);
            if ($credito->estado !== EstadoCredito::PendienteDesembolso) {
                if ($credito->desembolso_uuid === $desembolsoUuid) {
                    return $credito;
                }
                throw ErrorCredito::transicionInvalida($credito->estado->value, EstadoCredito::Vigente->value);
            }

            /** @var CondicionesAprobadas $condiciones */
            $condiciones = CondicionesAprobadas::query()->findOrFail($credito->condiciones_aprobadas_id);
            $primerPago = $credito->fecha_primer_pago_estimada;
            // La primera fecha pactada solo se respeta si el desembolso ocurre en la fecha estimada;
            // si no, el calendario se genera desde la fecha real (regla del motor por frecuencia).
            if ($primerPago !== null && (! $primerPago->greaterThan($fecha) || ! $credito->fecha_desembolso_estimada->equalTo($fecha))) {
                $primerPago = null;
            }
            $vp = $this->configuracion->versionProducto($credito);
            $parametros = $this->configuracion->parametrosTabla($credito, $fecha, $primerPago);
            $tabla = (new GeneradorTablaAmortizacion(new GeneradorCalendario($this->configuracion->traductor()->calendarioHabil($vp))))->generar($parametros);

            $version = $this->constructor->crearVersion($credito, [
                'motivo' => 'originacion',
                'fecha_inicio' => $fecha->toDateString(),
                'monto_principal' => $tabla->principal,
                'saldo_capital_inicial' => $tabla->principal,
                'tasa_anual' => $credito->tasa_anual,
                'tasa_moratoria_anual' => $credito->tasa_moratoria_anual,
                'regla_tasa_id' => $condiciones->regla_tasa_id,
                'regla_tasa_descripcion' => $condiciones->regla_tasa_descripcion,
                'frecuencia' => $credito->frecuencia,
                'numero_cuotas' => count($tabla->cuotas),
                'plazo_meses' => Decimal::dividir($credito->plazo * 12, $credito->frecuencia->periodosPorAnio(), 4),
                'metodo_amortizacion' => $credito->metodo_amortizacion,
                'convencion_dias' => $credito->convencion_dias,
                'base_moratorio' => $condiciones->base_moratorio,
                'iva_tasa' => $condiciones->iva_tasa,
                'iva_sobre_interes' => $condiciones->iva_sobre_interes,
                'iva_sobre_moratorios' => $condiciones->iva_sobre_moratorios,
                'cuota' => $tabla->cuotas[0]->capital->plus($tabla->cuotas[0]->interes)->plus($tabla->cuotas[0]->ivaInteres),
                'cuota_cargos_calendario' => $tabla->cuotas[0]->total->minus($tabla->cuotas[0]->capital)->minus($tabla->cuotas[0]->interes)->minus($tabla->cuotas[0]->ivaInteres),
                'cuota_total' => $tabla->cuotas[0]->total,
                'cuota_nivelada' => $tabla->cuotaNivelada,
                'capital_por_periodo' => $tabla->capitalPorPeriodo,
                'creado_por' => $usuario?->id,
            ]);
            $plan = $this->constructor->crearCalendario($credito, $version, $tabla->cuotas, 'originacion', $credito->dias_tolerancia);

            $ultima = end($plan['cuotas']);
            $credito->forceFill([
                'version_condiciones_vigente_id' => $version->id,
                'calendario_vigente_id' => $plan['calendario']->id,
                'fecha_desembolso' => $fecha->toDateString(),
                'fecha_primer_pago' => $plan['cuotas'][0]->fecha_vencimiento->toDateString(),
                'fecha_vencimiento' => $ultima !== false ? $ultima->fecha_vencimiento->toDateString() : null,
                'desembolso_uuid' => $desembolsoUuid,
            ]);
            $this->libro->cambiarEstado($credito, EstadoCredito::Vigente, 'Desembolso ejecutado', $usuario?->id, $fecha, metadatos: ['desembolso_uuid' => $desembolsoUuid]);

            $renglones = [];
            $total = Decimal::cero();
            foreach ($plan['conceptos'] as $c) {
                $renglones[] = new RenglonLibro($c, 'cargo', $c->monto_programado);
                $total = $total->plus($c->monto_programado);
            }
            $movimiento = $this->libro->registrar($credito, new DatosMovimiento(
                tipo: TipoMovimientoCredito::Desembolso,
                monto: $total,
                fechaValor: $fecha,
                origenTipo: 'desembolso',
                origenUuid: $desembolsoUuid,
                operadoPor: $usuario?->id,
                metadatos: ['version_condiciones_uuid' => $version->uuid, 'monto_desembolsado' => (string) $credito->monto, 'desembolso_neto' => (string) $tabla->desembolsoNeto],
            ), $renglones);

            $this->libro->recalcularSaldos($credito, $fecha);

            try {
                app(GeneradorReferenciaPago::class)->generar('credito', $credito->id, $credito->uuid, $usuario?->id);
            } catch (\Throwable $e) {
                // La referencia se genera bajo demanda si tesorería no tiene configuración aún.
                report($e);
            }

            $this->auditoria->registrar('creditos.credito.activado', $credito, ['estado' => 'pendiente_desembolso'], ['estado' => 'vigente', 'fecha_desembolso' => $fecha->toDateString()], ['desembolso_uuid' => $desembolsoUuid]);
            $this->outbox->registrar('creditos.credito_activado', 'credito', $credito->id, [
                'credito_uuid' => $credito->uuid,
                'numero_contrato' => $credito->numero_contrato,
                'desembolso_uuid' => $desembolsoUuid,
                'fecha_desembolso' => $fecha->toDateString(),
                'monto' => (string) $credito->monto,
                'principal' => (string) $tabla->principal,
                'total_adeudo' => Decimal::texto($total),
                'numero_cuotas' => count($plan['cuotas']),
                'fecha_vencimiento' => $credito->fecha_vencimiento?->toDateString(),
            ]);

            return $credito->refresh();
        });
    }

    /** Cancela un crédito que nunca se desembolsó (p. ej. desembolso rechazado definitivamente). */
    public function cancelar(string $creditoUuid, string $motivo, ?User $usuario = null): Credito
    {
        return DB::transaction(function () use ($creditoUuid, $motivo, $usuario): Credito {
            $credito = $this->libro->bloquear($creditoUuid);
            if ($credito->estado === EstadoCredito::Cancelado) {
                return $credito;
            }
            $this->libro->cambiarEstado($credito, EstadoCredito::Cancelado, $motivo, $usuario?->id);
            $this->cartera->cerrarAsignaciones($credito, 'credito_cancelado');
            $this->auditoria->registrar('creditos.credito.cancelado', $credito, null, ['motivo' => $motivo]);
            $this->outbox->registrar('creditos.credito_cancelado', 'credito', $credito->id, ['credito_uuid' => $credito->uuid, 'motivo' => $motivo]);

            return $credito;
        });
    }

    // ------------------------------------------------------------------ pagos

    public function aplicarPago(DatosAplicacionPago $d): ResultadoAplicacion
    {
        return DB::transaction(function () use ($d): ResultadoAplicacion {
            $credito = $this->libro->bloquear($d->creditoUuid);

            $previo = $this->libro->existente($credito, TipoMovimientoCredito::Pago, $d->origenTipo, $d->origenUuid);
            if ($previo !== null) {
                return $this->resultadoDe($credito, $previo, true);
            }
            // ADR 0006: un pago recibido NUNCA se rechaza por estado de negocio. Lo que no cuadra se
            // aplica con observación (y alerta) y el remanente queda como saldo a favor.
            $observaciones = [];
            $fechaValor = $d->fechaValor;
            $renglones = [];
            $restante = $d->monto;
            $excedente = Decimal::cero();
            $estrategia = $d->estrategiaExcedente;
            $recalculo = null;
            $liquidacion = false;
            $conSaldo = $credito->version_condiciones_vigente_id !== null
                && SaldoCredito::query()->where('credito_id', $credito->id)->where('saldo_total', '>', 0)->exists();
            $aplicable = $credito->estado->esActivo() || ($credito->estado === EstadoCredito::Castigado && $conSaldo);
            if (! $aplicable) {
                $observaciones[] = 'credito_'.$credito->estado->value;
            } elseif ($credito->estado === EstadoCredito::Castigado) {
                $observaciones[] = 'recuperacion_cartera_castigada';
            }
            if ($credito->fecha_desembolso !== null && $fechaValor->lessThan($credito->fecha_desembolso)) {
                $observaciones[] = 'fecha_valor_anterior_al_desembolso';
                $fechaValor = $credito->fecha_desembolso;
            }

            // Moratorio ya calculado más allá de la fecha valor (pago sincronizado o conciliado días
            // después): se recalcula desde la fecha valor con movimientos compensatorios (determinista).
            $calculadoHasta = $aplicable ? $this->moratorioCalculadoHasta($credito) : null;
            $retroactivo = $calculadoHasta !== null && $calculadoHasta->greaterThan($fechaValor);
            if ($aplicable) {
                $version = $this->versionVigente($credito);
                $this->asentarMoratorio($credito, $version, $fechaValor, $d->operador?->id, true);

                $prelacion = $this->configuracion->prelacion($credito);
                $cuotas = $this->libro->cuotasVigentes($credito);

                // 1) Cuotas exigibles (vencimiento ≤ fecha valor), más antigua primero.
                $restante = $this->aplicarSobre($cuotas->filter(fn (Cuota $c) => ! $c->fecha_vencimiento->greaterThan($fechaValor)), $restante, $prelacion, $fechaValor, false, $renglones);
                $excedente = $restante;

                // 2) Excedente según estrategia (liquidación anticipada si alcanza).
                $politica = $this->configuracion->versionProducto($credito)->politica;
                $permitido = $politica === null || $politica->pago_anticipado_permitido;
                $liquidable = $politica === null || $politica->pago_anticipado_permitido || $politica->liquidacion_anticipada_permitida;
                if ($restante->isPositive() && $estrategia !== EstrategiaExcedente::SaldoAFavor && $credito->estado->esActivo() && $liquidable) {
                    $remanente = $this->intentarLiquidacion($credito, $version, $cuotas, $restante, $fechaValor, $renglones);
                    if ($remanente !== null) {
                        $restante = $remanente;
                        $liquidacion = true;
                    }
                }
                if (! $liquidacion && $restante->isPositive() && $estrategia->esAbonoCapital() && $permitido) {
                    $recalculo = $this->intentarAbonoCapital($credito, $version, $cuotas, $restante, $d->conFechaValor($fechaValor), $renglones);
                    if ($recalculo !== null) {
                        $restante = Decimal::cero();
                    } else {
                        $observaciones[] = 'abono_capital_no_aplicable_se_aplica_adelantado';
                        $estrategia = EstrategiaExcedente::PagoAdelantado;
                    }
                }
                if (! $liquidacion && $restante->isPositive() && $estrategia === EstrategiaExcedente::PagoAdelantado && $permitido) {
                    $restante = $this->aplicarSobre($cuotas->filter(fn (Cuota $c) => $c->fecha_vencimiento->greaterThan($fechaValor)), $restante, $prelacion, $fechaValor, true, $renglones);
                }
            } else {
                $excedente = $restante;
            }
            if ($restante->isPositive()) {
                $renglones[] = new RenglonLibro(null, 'saldo_a_favor', $restante);
                if ($aplicable && $estrategia !== EstrategiaExcedente::SaldoAFavor) {
                    $observaciones[] = 'excedente_a_saldo_a_favor';
                }
            }

            $movimiento = $this->libro->registrar($credito, new DatosMovimiento(
                tipo: TipoMovimientoCredito::Pago,
                monto: $d->monto,
                fechaValor: $fechaValor,
                origenTipo: $d->origenTipo,
                origenUuid: $d->origenUuid,
                clase: $d->clase,
                operacion: $d->operacion,
                operadoPor: $d->operador?->id,
                cajaId: $d->cajaId,
                sesionCajaId: $d->sesionCajaId,
                rutaId: $d->rutaId,
                coberturaId: $d->coberturaId,
                estrategiaExcedente: $excedente->isPositive() ? $estrategia->value : null,
                excedente: $excedente,
                metadatos: array_filter([
                    'referencia' => $d->referencia,
                    'liquidacion_anticipada' => $liquidacion ?: null,
                    'estrategia_solicitada' => $excedente->isPositive() ? $d->estrategiaExcedente->value : null,
                    'version_condiciones_uuid' => $recalculo !== null ? $recalculo['version']->uuid : null,
                    'observaciones' => $observaciones !== [] ? $observaciones : null,
                    'fecha_valor_recibida' => $fechaValor->equalTo($d->fechaValor) ? null : $d->fechaValor->toDateString(),
                    'recalculo_retroactivo' => $retroactivo ? ['desde' => $fechaValor->toDateString(), 'hasta' => $calculadoHasta->toDateString()] : null,
                ]),
            ), $renglones);

            if ($recalculo !== null) {
                $this->asentarRecalculo($credito, $recalculo, $movimiento, $d->conFechaValor($fechaValor));
            }
            if ($retroactivo) {
                // Vuelve a asentar el moratorio hasta donde estaba, ya con la nueva historia de saldos.
                $this->asentarMoratorio($credito, $this->versionVigente($credito), $calculadoHasta, $d->operador?->id);
            }

            $liquidado = false;
            if ($credito->version_condiciones_vigente_id !== null) {
                $saldo = $this->libro->recalcularSaldos($credito, $this->referencia($credito, $fechaValor), $fechaValor);
                if ($aplicable && $credito->estado->esActivo()) {
                    $liquidado = $this->postPago($credito, $saldo, $fechaValor, $d->operador?->id, $movimiento);
                }
                $this->devengo->conciliar($credito, $movimiento->uuid);
            }

            $resultado = $this->resultadoDe($credito, $movimiento, false);
            $poliza = null;
            if ($d->cuentaMedioPago !== null) {
                $poliza = $this->contabilizador->contabilizar($credito, 'pago.aplicado', $movimiento->uuid, $fechaValor, $resultado->importesContables, 'Pago', $d->operador?->id, ['medio_pago' => $d->cuentaMedioPago])['poliza_uuid'];
            }

            $this->auditoria->registrar('creditos.pago.aplicado', $movimiento, null, ['monto' => (string) $d->monto, 'aplicado' => $resultado->aplicado, 'excedente' => $resultado->excedente], ['credito_uuid' => $credito->uuid, 'origen_uuid' => $d->origenUuid]);
            $this->outbox->registrar('creditos.pago_aplicado_credito', 'credito', $credito->id, [
                'credito_uuid' => $credito->uuid,
                'movimiento_uuid' => $movimiento->uuid,
                'origen_tipo' => $d->origenTipo,
                'origen_uuid' => $d->origenUuid,
                'clase_transaccion' => $d->clase->value,
                'monto' => (string) $d->monto,
                'aplicado' => $resultado->aplicado,
                'excedente' => $resultado->excedente,
                'fecha_valor' => $fechaValor->toDateString(),
                'liquidado' => $liquidado,
                'observaciones' => $observaciones,
                'operado_por' => $d->operador?->id,
                'ruta_id' => $d->rutaId ?? $credito->ruta_id,
                'cobertura_id' => $d->coberturaId,
            ]);

            if ($observaciones !== []) {
                // Alerta al supervisor (Comunicaciones/Riesgos consumen el evento).
                $this->outbox->registrar('creditos.pago_con_observacion', 'credito', $credito->id, [
                    'credito_uuid' => $credito->uuid,
                    'numero_contrato' => $credito->numero_contrato,
                    'movimiento_uuid' => $movimiento->uuid,
                    'origen_uuid' => $d->origenUuid,
                    'monto' => (string) $d->monto,
                    'saldo_a_favor' => $resultado->saldoAFavor,
                    'estado_credito' => $credito->estado->value,
                    'observaciones' => $observaciones,
                    'operado_por' => $d->operador?->id,
                    'sucursal_id' => $credito->sucursal_id,
                ]);
            }

            return new ResultadoAplicacion(...[...get_object_vars($resultado), 'polizaUuid' => $poliza]);
        });
    }

    /**
     * Reversa una aplicación (pago, condonación o cargo) identificada por su origen. Restaura
     * exactamente la proyección (detalles negados) e incluye el recálculo que haya provocado.
     * La autorización (permiso pagos.pago.reversar / creditos.*.reversar) la valida el llamador.
     */
    public function reversarAplicacion(string $origenUuid, string $motivo, User $autorizadoPor, string $origenTipo = 'pago', ?string $cuentaMedioPago = null, ?string $creditoUuid = null): ResultadoAplicacion
    {
        if (mb_strlen(trim($motivo)) < 5) {
            throw new ErrorCredito('motivo_requerido', 'El motivo del reverso es obligatorio (mínimo 5 caracteres).', [], 422);
        }

        return DB::transaction(function () use ($origenUuid, $motivo, $autorizadoPor, $origenTipo, $cuentaMedioPago, $creditoUuid): ResultadoAplicacion {
            $consulta = MovimientoCredito::query()->where('origen_tipo', $origenTipo)->where('origen_uuid', $origenUuid)
                ->whereIn('tipo', array_map(fn (TipoMovimientoCredito $t) => $t->value, TipoMovimientoCredito::reversables()));
            if ($creditoUuid !== null) {
                $consulta->whereIn('credito_id', Credito::query()->select('id')->where('uuid', $creditoUuid));
            }
            /** @var MovimientoCredito|null $original */
            $original = $consulta->first();
            if ($original === null) {
                throw new ErrorCredito('aplicacion_no_encontrada', 'No existe una aplicación con ese origen.', [], 404);
            }
            $credito = $this->libro->bloquearPorId($original->credito_id);

            /** @var MovimientoCredito|null $previo */
            $previo = MovimientoCredito::query()->where('movimiento_reversado_id', $original->id)->first();
            if ($previo !== null) {
                return $this->resultadoDe($credito, $previo, true);
            }
            $posteriores = MovimientoCredito::query()->where('credito_id', $credito->id)->where('id', '>', $original->id)
                ->whereIn('tipo', ['pago', 'condonacion', 'aplicacion_saldo'])->whereNotIn('id', MovimientoCredito::query()->select('movimiento_reversado_id')->whereNotNull('movimiento_reversado_id'))
                ->whereNotIn('id', MovimientoCredito::query()->select('id')->where('tipo', 'reverso'))->exists();
            $recalculo = MovimientoCredito::query()->where('credito_id', $credito->id)->where('tipo', 'recalculo')
                ->where('origen_tipo', 'recalculo')->where('origen_uuid', $original->uuid)->first();
            if ($recalculo !== null && $posteriores) {
                throw new ErrorCredito('reverso_no_permitido', 'El pago generó un recálculo de calendario y tiene aplicaciones posteriores: reverse primero las posteriores.', [], 409);
            }

            $aFavorOriginal = BigDecimal::of((string) (DetalleMovimientoCredito::query()->where('movimiento_id', $original->id)->where('efecto', 'saldo_a_favor')->sum('monto') ?: '0'));
            $aFavorActual = BigDecimal::of((string) (DetalleMovimientoCredito::query()->where('credito_id', $credito->id)->where('efecto', 'saldo_a_favor')->sum('monto') ?: '0'));
            if ($aFavorActual->minus($aFavorOriginal)->isNegative()) {
                throw new ErrorCredito('reverso_no_permitido', 'El saldo a favor que generó esta aplicación ya se usó: reverse primero la aplicación del saldo a favor.', ['saldo_a_favor' => Decimal::texto($aFavorActual)], 409);
            }
            $estadoAntes = $credito->estado;
            $tocaSaldos = DetalleMovimientoCredito::query()->where('movimiento_id', $original->id)->where('efecto', '<>', 'saldo_a_favor')->exists();
            if ($estadoAntes === EstadoCredito::Liquidado && $tocaSaldos) {
                $credito->forceFill(['fecha_liquidacion' => null]);
                $this->libro->cambiarEstado($credito, $credito->fecha_traspaso_vencida !== null ? EstadoCredito::Vencido : EstadoCredito::Vigente, 'Reverso del pago que liquidó: '.$motivo, $autorizadoPor->id);
                DB::table('clientes')->where('id', $credito->cliente_id)->where('ciclo', '>', 0)->decrement('ciclo');
            } elseif (! $credito->estado->esActivo() && $tocaSaldos && $credito->estado !== EstadoCredito::Castigado) {
                throw ErrorCredito::noActivo($credito->estado->value);
            }

            if ($recalculo !== null) {
                $this->revertirRecalculo($credito, $recalculo, $autorizadoPor, $motivo);
            }

            $renglones = [];
            /** @var Collection<int, DetalleMovimientoCredito> $detalles */
            $detalles = DetalleMovimientoCredito::query()->where('movimiento_id', $original->id)->get();
            $conceptos = ConceptoCuota::query()->whereIn('id', $detalles->pluck('concepto_cuota_id')->filter()->all())->get()->keyBy('id');
            foreach ($detalles as $det) {
                $renglones[] = new RenglonLibro(
                    $det->concepto_cuota_id !== null ? $conceptos[$det->concepto_cuota_id] : null,
                    $det->efecto,
                    $det->monto->negated(),
                    $det->es_pago_adelantado,
                    $det->dias_vencido_cuota,
                );
            }

            $fecha = $this->fechas->hoy();
            $reverso = $this->libro->registrar($credito, new DatosMovimiento(
                tipo: TipoMovimientoCredito::Reverso,
                monto: $original->monto,
                fechaValor: $original->fecha_valor,
                origenTipo: 'reverso',
                origenUuid: $original->uuid,
                clase: ClaseTransaccion::Reverso,
                operacion: $original->operacion,
                operadoPor: $autorizadoPor->id,
                cajaId: $original->caja_id,
                sesionCajaId: $original->sesion_caja_id,
                rutaId: $original->ruta_id,
                coberturaId: $original->cobertura_id,
                movimientoReversadoId: $original->id,
                motivo: $motivo,
                autorizadoPor: $autorizadoPor->id,
                excedente: $original->excedente,
                metadatos: ['tipo_reversado' => $original->tipo->value, 'origen_uuid' => $origenUuid],
            ), $renglones);

            if ($credito->version_condiciones_vigente_id !== null) {
                // El moratorio ya calculado se recalcula con la historia sin la aplicación reversada.
                $calculadoHasta = $this->moratorioCalculadoHasta($credito);
                if ($calculadoHasta !== null && $credito->estado->esActivo()) {
                    $this->asentarMoratorio($credito, $this->versionVigente($credito), $calculadoHasta, $autorizadoPor->id);
                }
                $saldo = $this->libro->recalcularSaldos($credito, $this->referencia($credito, $fecha));
                $this->evaluarRegresoVigente($credito, $saldo, $autorizadoPor->id);
                $this->devengo->conciliar($credito, $reverso->uuid);
            }

            $resultado = $this->resultadoDe($credito, $reverso, false);
            $tipoContable = match ($original->tipo) {
                TipoMovimientoCredito::Pago => 'pago.reversado',
                default => null,
            };
            if ($original->tipo === TipoMovimientoCredito::AplicacionSaldoAFavor) {
                $importes = $this->importesContables($credito, $original, $estadoAntes === EstadoCredito::Vencido);
                unset($importes['excedente']);
                $this->contabilizador->contabilizar($credito, 'pago.reversado', $reverso->uuid, $fecha, $importes, 'Reverso de aplicación de saldo a favor', $autorizadoPor->id, ['medio_pago' => '2.3.03']);
            } elseif ($tipoContable !== null && $cuentaMedioPago !== null) {
                $this->contabilizador->contabilizar($credito, $tipoContable, $reverso->uuid, $fecha, $this->importesContables($credito, $original, $estadoAntes === EstadoCredito::Vencido), 'Reverso de pago', $autorizadoPor->id, ['medio_pago' => $cuentaMedioPago]);
            }

            $this->auditoria->registrar('creditos.aplicacion.reversada', $reverso, null, ['monto' => (string) $original->monto], ['credito_uuid' => $credito->uuid, 'movimiento_original' => $original->uuid, 'motivo' => $motivo]);
            $this->outbox->registrar('creditos.aplicacion_reversada', 'credito', $credito->id, [
                'credito_uuid' => $credito->uuid,
                'movimiento_uuid' => $reverso->uuid,
                'movimiento_reversado_uuid' => $original->uuid,
                'tipo_reversado' => $original->tipo->value,
                'origen_uuid' => $origenUuid,
                'monto' => (string) $original->monto,
                'fecha_valor' => $original->fecha_valor->toDateString(),
            ]);

            return $resultado;
        });
    }

    // ------------------------------------------------------------------ condonación y cargos

    public function condonar(DatosCondonacion $d): ResultadoAplicacion
    {
        if (mb_strlen(trim($d->motivo)) < 5) {
            throw new ErrorCredito('motivo_requerido', 'El motivo de la condonación es obligatorio.', [], 422);
        }

        return DB::transaction(function () use ($d): ResultadoAplicacion {
            $credito = $this->libro->bloquear($d->creditoUuid);
            $previo = $this->libro->existente($credito, TipoMovimientoCredito::Condonacion, 'condonacion', $d->origenUuid);
            if ($previo !== null) {
                return $this->resultadoDe($credito, $previo, true);
            }
            if (! $credito->estado->esActivo()) {
                throw ErrorCredito::noActivo($credito->estado->value);
            }
            $this->autorizador->verificar($d->solicitante, 'creditos.condonacion.solicitar', $credito->ambito());
            $this->autorizador->verificarAprobacion($d->autorizadoPor, $d->solicitante->id, 'creditos.condonacion.autorizar', $credito->ambito(), $d->monto);

            $version = $this->versionVigente($credito);
            $this->asentarMoratorio($credito, $version, $d->fechaValor, $d->solicitante->id);

            $categorias = $d->categorias;
            $cuotas = $this->libro->cuotasVigentes($credito)
                ->filter(fn (Cuota $c) => ! $d->soloVencidas || $c->fecha_vencimiento->lessThan($d->fechaValor));
            if ($categorias !== []) {
                foreach ($cuotas as $c) {
                    $c->setRelation('conceptos', $c->conceptos->filter(fn (ConceptoCuota $cc) => in_array($cc->categoria, $categorias, true))->values());
                }
            }
            $renglones = [];
            $restante = $this->aplicarSobre($cuotas, $d->monto, $this->configuracion->prelacion($credito), $d->fechaValor, false, $renglones, 'condonacion');
            if ($restante->isPositive()) {
                throw new ErrorCredito('condonacion_excede_saldo', 'El monto a condonar excede el saldo de los conceptos seleccionados.', ['excedente' => Decimal::texto($restante)], 422);
            }

            $movimiento = $this->libro->registrar($credito, new DatosMovimiento(
                tipo: TipoMovimientoCredito::Condonacion,
                monto: $d->monto,
                fechaValor: $d->fechaValor,
                origenTipo: 'condonacion',
                origenUuid: $d->origenUuid,
                clase: ClaseTransaccion::Condonacion,
                operacion: $d->operacion,
                operadoPor: $d->solicitante->id,
                motivo: $d->motivo,
                autorizadoPor: $d->autorizadoPor->id,
                metadatos: ['categorias' => array_map(fn (CategoriaConcepto $c) => $c->value, $categorias)],
            ), $renglones);

            $saldo = $this->libro->recalcularSaldos($credito, $this->referencia($credito, $d->fechaValor), $d->fechaValor);
            $liquidado = $this->postPago($credito, $saldo, $d->fechaValor, $d->autorizadoPor->id, $movimiento);

            $importes = [];
            foreach (DetalleMovimientoCredito::query()->where('movimiento_id', $movimiento->id)->get() as $det) {
                $clave = match (CategoriaConcepto::tryFrom($det->categoria)) {
                    CategoriaConcepto::Capital => 'capital',
                    CategoriaConcepto::InteresOrdinario => 'interes',
                    CategoriaConcepto::IvaInteresOrdinario => 'iva_interes',
                    CategoriaConcepto::InteresMoratorio => 'moratorio',
                    CategoriaConcepto::CargoInicial, CategoriaConcepto::CargoCalendario, CategoriaConcepto::CargoVencimiento, CategoriaConcepto::CargoEvento, CategoriaConcepto::Seguro => $det->tipo_concepto === TipoConcepto::Comision->value ? 'comision' : 'cargo',
                    default => null, // IVA de moratorio/cargos: se causa al cobro, no hay registro contable que revertir.
                };
                if ($clave !== null) {
                    $importes[$clave] = ($importes[$clave] ?? Decimal::monto(0))->plus($det->monto);
                }
            }
            $this->contabilizador->contabilizar($credito, 'condonacion.aplicada', $movimiento->uuid, $d->fechaValor, $importes, 'Condonación', $d->autorizadoPor->id);

            $this->auditoria->registrar('creditos.condonacion.aplicada', $movimiento, null, ['monto' => (string) $d->monto], ['credito_uuid' => $credito->uuid, 'autorizado_por' => $d->autorizadoPor->id, 'motivo' => $d->motivo]);
            $this->outbox->registrar('creditos.condonacion_aplicada', 'credito', $credito->id, [
                'credito_uuid' => $credito->uuid,
                'movimiento_uuid' => $movimiento->uuid,
                'monto' => (string) $d->monto,
                'fecha_valor' => $d->fechaValor->toDateString(),
                'liquidado' => $liquidado,
            ]);

            return $this->resultadoDe($credito, $movimiento, false);
        });
    }

    public function registrarCargo(DatosCargo $d): ResultadoAplicacion
    {
        return DB::transaction(function () use ($d): ResultadoAplicacion {
            $credito = $this->libro->bloquear($d->creditoUuid);
            $previo = $this->libro->existente($credito, TipoMovimientoCredito::Cargo, 'cargo', $d->origenUuid);
            if ($previo !== null) {
                return $this->resultadoDe($credito, $previo, true);
            }
            if (! $credito->estado->esActivo()) {
                throw ErrorCredito::noActivo($credito->estado->value);
            }
            $version = $this->versionVigente($credito);
            $cuotas = $this->libro->cuotasVigentes($credito);
            $cuota = $cuotas->first(fn (Cuota $c) => ! $c->fecha_vencimiento->lessThan($d->fechaValor)) ?? $cuotas->last();
            if ($cuota === null) {
                throw new ErrorCredito('sin_cuotas', 'El crédito no tiene cuotas vigentes.', [], 409);
            }
            $tipo = $d->esComision ? TipoConcepto::Comision : ($d->categoria === CategoriaConcepto::CargoInicial ? TipoConcepto::CargoInicial : TipoConcepto::CargoAdicional);
            $concepto = $this->conceptoDe($credito, $cuota, $d->categoria, $tipo, $d->codigo);
            $renglones = [new RenglonLibro($concepto, 'cargo', $d->monto)];
            $iva = Decimal::monto(0);
            if ($d->aplicaIva && $version->iva_tasa->isPositive()) {
                $iva = Decimal::monto($d->monto->multipliedBy($version->iva_tasa));
                $categoriaIva = $d->categoria->iva() ?? CategoriaConcepto::IvaCargoEvento;
                $renglones[] = new RenglonLibro($this->conceptoDe($credito, $cuota, $categoriaIva, $d->esComision ? TipoConcepto::IvaComision : TipoConcepto::IvaCargo, 'iva_'.$d->codigo), 'cargo', $iva);
            }
            $movimiento = $this->libro->registrar($credito, new DatosMovimiento(
                tipo: TipoMovimientoCredito::Cargo,
                monto: $d->monto->plus($iva),
                fechaValor: $d->fechaValor,
                origenTipo: 'cargo',
                origenUuid: $d->origenUuid,
                operacion: $d->operacion,
                operadoPor: $d->operador?->id,
                metadatos: ['codigo' => $d->codigo, 'categoria' => $d->categoria->value],
            ), $renglones);
            $this->libro->recalcularSaldos($credito, $this->referencia($credito, $d->fechaValor));
            $this->contabilizador->contabilizar($credito, 'cargo.devengado', $movimiento->uuid, $d->fechaValor, [$d->esComision ? 'comision' : 'cargo' => $d->monto], 'Cargo '.$d->codigo, $d->operador?->id);

            $this->auditoria->registrar('creditos.cargo.registrado', $movimiento, null, ['monto' => (string) $d->monto, 'codigo' => $d->codigo], ['credito_uuid' => $credito->uuid]);
            $this->outbox->registrar('creditos.cargo_registrado', 'credito', $credito->id, ['credito_uuid' => $credito->uuid, 'movimiento_uuid' => $movimiento->uuid, 'codigo' => $d->codigo, 'monto' => (string) $d->monto, 'iva' => (string) $iva]);

            return $this->resultadoDe($credito, $movimiento, false);
        });
    }

    /**
     * Aplica el saldo a favor del crédito a las cuotas exigibles (vencimiento ≤ fecha; con
     * $incluirFuturas también a las siguientes como pago adelantado) en el orden de prelación del
     * producto. Movimiento `aplicacion_saldo`, clase SALDO_FAVOR (no es dinero nuevo: no cuenta como
     * recuperación), con la traza de los movimientos que generaron el saldo. Idempotente por origen
     * (por omisión: crédito + fecha, así el comando programado no aplica dos veces el mismo día).
     * Devuelve null si no hay saldo a favor o nada exigible.
     */
    public function aplicarSaldoAFavor(string $creditoUuid, CarbonImmutable|string $fecha, ?User $operador = null, ?string $origenUuid = null, bool $incluirFuturas = false): ?ResultadoAplicacion
    {
        $f = is_string($fecha) ? FechaNegocio::de($fecha) : $fecha->startOfDay();

        return DB::transaction(function () use ($creditoUuid, $f, $operador, $origenUuid, $incluirFuturas): ?ResultadoAplicacion {
            $credito = $this->libro->bloquear($creditoUuid);
            $origen = $origenUuid ?? Uuid::uuid5(Uuid::NAMESPACE_URL, 'corelana:creditos:saldo_a_favor:'.$credito->uuid.':'.$f->toDateString())->toString();
            $previo = $this->libro->existente($credito, TipoMovimientoCredito::AplicacionSaldoAFavor, 'saldo_a_favor', $origen);
            if ($previo !== null) {
                return $this->resultadoDe($credito, $previo, true);
            }
            if (! $credito->estado->esActivo()) {
                return null;
            }
            $aFavor = Decimal::monto((string) (DB::table('detalles_movimiento_credito')->where('credito_id', $credito->id)->where('efecto', 'saldo_a_favor')->sum('monto') ?: '0'));
            if (! $aFavor->isPositive()) {
                return null;
            }
            $version = $this->versionVigente($credito);
            $this->asentarMoratorio($credito, $version, $f, $operador?->id);
            $prelacion = $this->configuracion->prelacion($credito);
            $cuotas = $this->libro->cuotasVigentes($credito);
            $renglones = [];
            $restante = $this->aplicarSobre($cuotas->filter(fn (Cuota $c) => ! $c->fecha_vencimiento->greaterThan($f)), $aFavor, $prelacion, $f, false, $renglones);
            if ($incluirFuturas && $restante->isPositive()) {
                $restante = $this->aplicarSobre($cuotas->filter(fn (Cuota $c) => $c->fecha_vencimiento->greaterThan($f)), $restante, $prelacion, $f, true, $renglones);
            }
            $aplicado = $aFavor->minus($restante);
            if (! $aplicado->isPositive()) {
                return null;
            }
            $renglones[] = new RenglonLibro(null, 'saldo_a_favor', $aplicado->negated());
            $origenes = DB::table('detalles_movimiento_credito as d')->join('movimientos_credito as m', 'm.id', '=', 'd.movimiento_id')
                ->where('d.credito_id', $credito->id)->where('d.efecto', 'saldo_a_favor')->where('d.monto', '>', 0)
                ->orderBy('m.id')->pluck('m.uuid')->unique()->values()->all();
            $movimiento = $this->libro->registrar($credito, new DatosMovimiento(
                tipo: TipoMovimientoCredito::AplicacionSaldoAFavor,
                monto: $aplicado,
                fechaValor: $f,
                origenTipo: 'saldo_a_favor',
                origenUuid: $origen,
                clase: ClaseTransaccion::SaldoAFavor,
                operacion: 'aplicacion_saldo_a_favor',
                operadoPor: $operador?->id,
                metadatos: [
                    'saldo_a_favor_antes' => Decimal::texto($aFavor),
                    'saldo_a_favor_despues' => Decimal::texto($restante),
                    'movimientos_origen' => array_values(array_map('strval', $origenes)),
                    'automatico' => $operador === null,
                ],
            ), $renglones);

            $saldo = $this->libro->recalcularSaldos($credito, $this->referencia($credito, $f), $f);
            $liquidado = $this->postPago($credito, $saldo, $f, $operador?->id, $movimiento);
            $this->devengo->conciliar($credito, $movimiento->uuid);

            $importes = [];
            $vencida = $credito->estado === EstadoCredito::Vencido;
            foreach (DetalleMovimientoCredito::query()->where('movimiento_id', $movimiento->id)->where('efecto', 'pago')->get() as $det) {
                $clave = CategoriaConcepto::from($det->categoria)->conceptoContable(TipoConcepto::from((string) $det->tipo_concepto), $vencida);
                $importes[$clave] = ($importes[$clave] ?? Decimal::monto(0))->plus($det->monto);
            }
            // El saldo a favor (pasivo 2.3.03) hace las veces de medio de pago.
            $this->contabilizador->contabilizar($credito, 'pago.aplicado', $movimiento->uuid, $f, $importes, 'Aplicación de saldo a favor', $operador?->id, ['medio_pago' => '2.3.03']);

            $this->auditoria->registrar('creditos.saldo_a_favor.aplicado', $movimiento, ['saldo_a_favor' => Decimal::texto($aFavor)], ['saldo_a_favor' => Decimal::texto($restante), 'aplicado' => Decimal::texto($aplicado)], ['credito_uuid' => $credito->uuid, 'automatico' => $operador === null]);
            $this->outbox->registrar('creditos.saldo_a_favor_aplicado', 'credito', $credito->id, [
                'credito_uuid' => $credito->uuid,
                'numero_contrato' => $credito->numero_contrato,
                'movimiento_uuid' => $movimiento->uuid,
                'clase_transaccion' => ClaseTransaccion::SaldoAFavor->value,
                'monto' => Decimal::texto($aplicado),
                'saldo_a_favor_restante' => Decimal::texto($restante),
                'fecha_valor' => $f->toDateString(),
                'liquidado' => $liquidado,
                'automatico' => $operador === null,
            ]);

            return $this->resultadoDe($credito, $movimiento, false);
        });
    }

    /**
     * Créditos de la empresa en contexto con saldo a favor y política «aplicar al siguiente
     * vencimiento» que tienen una cuota exigible a la fecha (comando programado).
     *
     * @return list<string> uuid de créditos
     */
    public function candidatosSaldoAFavor(CarbonImmutable $fecha): array
    {
        $uuids = [];
        $filas = DB::table('creditos as c')->join('saldos_credito as s', 's.credito_id', '=', 'c.id')
            ->whereIn('c.estado', EstadoCredito::activos())->where('s.saldo_a_favor', '>', 0)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('cuotas as cu')->join('conceptos_cuota as cc', 'cc.cuota_id', '=', 'cu.id')
                ->whereColumn('cu.credito_id', 'c.id')->where('cu.vigente', true)->where('cu.fecha_vencimiento', '<=', $fecha->toDateString())->where('cc.saldo', '>', 0))
            ->where('c.empresa_id', app(ContextoEmpresa::class)->idRequerido())
            ->orderBy('c.id')->get(['c.uuid', 'c.producto_crediticio_id']);
        foreach ($filas as $f) {
            if ($this->politicas->deProducto((int) $f->producto_crediticio_id)->uso_saldo_a_favor === UsoSaldoAFavor::AplicarSiguienteVencimiento) {
                $uuids[] = (string) $f->uuid;
            }
        }

        return $uuids;
    }

    // ------------------------------------------------------------------ consultas

    /** @return array<string, mixed> */
    public function cotizarLiquidacion(string $creditoUuid, CarbonImmutable|string|null $fecha = null): array
    {
        /** @var Credito|null $credito */
        $credito = Credito::query()->where('uuid', $creditoUuid)->first();
        if ($credito === null) {
            throw ErrorCredito::noEncontrado();
        }
        if (! $credito->estado->esActivo()) {
            throw ErrorCredito::noActivo($credito->estado->value);
        }
        $f = $fecha === null ? $this->libro->fechaReferencia($credito) : (is_string($fecha) ? FechaNegocio::de($fecha) : $fecha->startOfDay());
        if ($credito->fecha_desembolso !== null && $f->lessThan($credito->fecha_desembolso)) {
            throw new ErrorCredito('fecha_invalida', 'La fecha de cotización no puede ser anterior al desembolso.', [], 422);
        }

        return ['credito_uuid' => $credito->uuid, 'numero_contrato' => $credito->numero_contrato] + $this->cotizador->cotizar($credito, $f);
    }

    /**
     * Asienta el moratorio pendiente hasta $fecha (llamado por pagos, condonaciones, el job diario y
     * el cálculo de vencidos). Requiere el crédito bloqueado.
     */
    public function asentarMoratorio(Credito $credito, VersionCondicionesCredito $version, CarbonImmutable $fecha, ?int $usuarioId = null, bool $retroactivo = false): ?MovimientoCredito
    {
        $cuotas = $this->libro->cuotasVigentes($credito);
        // Sin $retroactivo nunca se retrocede lo ya calculado (job re-ejecutado con una fecha pasada,
        // condonación o cargo con fecha anterior): se recalcula a la fecha más reciente.
        $hasta = $this->moratorioCalculadoHasta($credito);
        if (! $retroactivo && $hasta !== null && $hasta->greaterThan($fecha)) {
            $fecha = $hasta;
        }
        $pendiente = $this->moratorio->pendiente($credito, $version, $cuotas, $fecha);
        $vencidas = $cuotas->filter(fn (Cuota $c) => $c->fecha_limite->lessThan($fecha))->pluck('id')->all();
        if ($pendiente === []) {
            if ($vencidas !== []) {
                DB::table('cuotas')->whereIn('id', $vencidas)->where(fn ($q) => $q->whereNull('moratorio_calculado_hasta')->orWhere('moratorio_calculado_hasta', '<>', $fecha->toDateString()))
                    ->update(['moratorio_calculado_hasta' => $fecha->toDateString(), 'updated_at' => Carbon::now()]);
            }

            return null;
        }
        $renglones = [];
        $neto = Decimal::cero();
        $cargo = $abono = $liberado = $liberadoIva = Decimal::cero();
        foreach ($pendiente as ['cuota' => $cuota, 'moratorio' => $m]) {
            foreach ([[CategoriaConcepto::InteresMoratorio, TipoConcepto::InteresMoratorio, 'interes_moratorio', $m->interes], [CategoriaConcepto::IvaInteresMoratorio, TipoConcepto::IvaInteresMoratorio, 'iva_interes_moratorio', $m->iva]] as [$categoria, $tipo, $codigo, $diferencia]) {
                if ($diferencia->isZero()) {
                    continue;
                }
                $concepto = $this->conceptoDe($credito, $cuota, $categoria, $tipo, $codigo);
                if ($diferencia->isNegative()) {
                    // Lo capitalizado (ajuste de reestructura) ya no se puede recalcular.
                    $diferencia = Decimal::max($diferencia, $concepto->saldo->plus($concepto->pagado)->plus($concepto->condonado)->negated());
                    if ($diferencia->isZero()) {
                        continue;
                    }
                }
                $neto = $neto->plus($diferencia);
                $renglones[] = new RenglonLibro($concepto, 'cargo', $diferencia, false, $m->dias);
                $esInteres = $categoria === CategoriaConcepto::InteresMoratorio;
                if ($diferencia->isPositive()) {
                    $cargo = $esInteres ? $cargo->plus($diferencia) : $cargo;

                    continue;
                }
                // Moratorio de más (la historia cambió): se reduce lo exigible; lo que ya se cobró de
                // ese excedente se libera a saldo a favor (nunca deja saldos negativos).
                $abono = $esInteres ? $abono->plus($diferencia->negated()) : $abono;
                $exceso = $diferencia->negated()->minus($concepto->saldo);
                $cobrado = Decimal::min(Decimal::max($exceso, Decimal::cero()), $concepto->pagado);
                if ($cobrado->isPositive()) {
                    $renglones[] = new RenglonLibro($concepto, 'pago', $cobrado->negated(), false, $m->dias);
                    $renglones[] = new RenglonLibro(null, 'saldo_a_favor', $cobrado);
                    $esInteres ? $liberado = $liberado->plus($cobrado) : $liberadoIva = $liberadoIva->plus($cobrado);
                }
                if ($exceso->minus($cobrado)->isPositive()) {
                    // Lo condonado de más simplemente deja de estar condonado (no hubo dinero).
                    $renglones[] = new RenglonLibro($concepto, 'condonacion', $exceso->minus($cobrado)->negated(), false, $m->dias);
                }
            }
        }
        $ids = array_values(array_unique([...$vencidas, ...array_map(fn (array $p) => $p['cuota']->id, $pendiente)]));
        if ($renglones === []) {
            DB::table('cuotas')->whereIn('id', $ids)->update(['moratorio_calculado_hasta' => $fecha->toDateString(), 'updated_at' => Carbon::now()]);

            return null;
        }
        $movimiento = $this->libro->registrar($credito, new DatosMovimiento(
            tipo: TipoMovimientoCredito::Moratorio,
            monto: $neto->abs(),
            fechaValor: $fecha,
            origenTipo: 'moratorio',
            origenUuid: (string) Str::uuid7(),
            operadoPor: $usuarioId,
            metadatos: array_filter([
                'hasta' => $fecha->toDateString(),
                'neto' => Decimal::texto($neto),
                'recalculo_retroactivo' => $neto->isNegative() ? true : null,
                'liberado_a_saldo_a_favor' => $liberado->plus($liberadoIva)->isPositive() ? Decimal::texto($liberado->plus($liberadoIva)) : null,
            ]),
        ), $renglones);
        DB::table('cuotas')->whereIn('id', $ids)->update(['moratorio_calculado_hasta' => $fecha->toDateString(), 'updated_at' => Carbon::now()]);
        $this->contabilizador->contabilizar($credito, 'moratorio.devengado', $movimiento->uuid, $fecha, ['moratorio' => $cargo], 'Moratorio', $usuarioId);
        if ($abono->isPositive() || $liberadoIva->isPositive()) {
            $this->contabilizador->contabilizar($credito, 'moratorio.ajustado', $movimiento->uuid, $fecha, [
                'moratorio' => $abono, 'moratorio_liberado' => $liberado, 'iva_moratorio_liberado' => $liberadoIva,
            ], 'Ajuste de moratorio', $usuarioId);
        }

        return $movimiento;
    }

    /** Fecha hasta la que ya se calculó el moratorio (máximo de las cuotas vigentes). */
    public function moratorioCalculadoHasta(Credito $credito): ?CarbonImmutable
    {
        $hasta = Cuota::query()->where('credito_id', $credito->id)->where('vigente', true)->max('moratorio_calculado_hasta');

        return $hasta !== null ? FechaNegocio::de((string) $hasta) : null;
    }

    public function versionVigente(Credito $credito): VersionCondicionesCredito
    {
        return VersionCondicionesCredito::query()->findOrFail($credito->version_condiciones_vigente_id);
    }

    // ------------------------------------------------------------------ internos

    /**
     * Aplica $monto a las cuotas dadas en el orden de prelación del producto. Agrega renglones.
     *
     * @param  iterable<Cuota>  $cuotas
     * @param  list<RenglonLibro>  $renglones
     */
    private function aplicarSobre(iterable $cuotas, BigDecimal $monto, ConfiguracionPrelacion $prelacion, CarbonImmutable $fechaValor, bool $adelantado, array &$renglones, string $efecto = 'pago'): BigDecimal
    {
        if (! $monto->isPositive()) {
            return $monto;
        }
        $adeudos = [];
        $porId = [];
        $cuotaDe = [];
        foreach ($cuotas as $cuota) {
            $conceptos = [];
            foreach ($cuota->conceptos as $cc) {
                if ($cc->saldo->isPositive()) {
                    $conceptos[] = new AdeudoConcepto($cc->tipo_concepto, $cc->saldo, (string) $cc->id);
                    $porId[$cc->id] = $cc;
                    $cuotaDe[$cc->id] = $cuota;
                }
            }
            if ($conceptos !== []) {
                $adeudos[] = new AdeudoCuota($cuota->numero, $cuota->fecha_vencimiento->toDateTimeImmutable(), $conceptos);
            }
        }
        if ($adeudos === []) {
            return $monto;
        }
        $r = $this->aplicador->aplicar($adeudos, $monto, $prelacion);
        foreach ($r->aplicaciones as $a) {
            if (! $a->monto->isPositive()) {
                continue;
            }
            $cc = $porId[(int) $a->codigo];
            $cuota = $cuotaDe[(int) $a->codigo];
            $dias = $cuota->fecha_vencimiento->lessThan($fechaValor) ? (int) $cuota->fecha_vencimiento->diffInDays($fechaValor) : 0;
            $renglones[] = new RenglonLibro($cc, $efecto, $a->monto, $adelantado, $dias);
        }

        return $r->excedente;
    }

    /**
     * Liquidación anticipada: si el excedente cubre el capital de las cuotas no exigibles + el
     * interés devengado (CotizadorCredito::pendienteEnCurso) y los cargos de la cuota en curso, se
     * pagan esos conceptos y el interés/IVA/cargos no devengados de las cuotas futuras se AJUSTAN a
     * cero (no se cobran ni se condonan: nunca se causaron). Devuelve el remanente (→ saldo a favor)
     * o null si no alcanza. Con penalización por liquidación configurada no se liquida en automático
     * (requiere cotización y cargo explícitos).
     *
     * @param  Collection<int, Cuota>  $cuotas
     * @param  list<RenglonLibro>  $renglones
     */
    private function intentarLiquidacion(Credito $credito, VersionCondicionesCredito $version, Collection $cuotas, BigDecimal $restante, CarbonImmutable $fecha, array &$renglones): ?BigDecimal
    {
        $politica = $this->configuracion->versionProducto($credito)->politica;
        if ($politica !== null && $politica->penalizacion_liquidacion->isPositive()) {
            return null;
        }
        $futuras = $cuotas->filter(fn (Cuota $c) => $c->fecha_vencimiento->greaterThan($fecha))->values();
        if ($futuras->isEmpty()) {
            return null;
        }
        $pagos = [];
        $ajustes = [];
        $necesario = Decimal::cero();
        $enCurso = $futuras->first(fn (Cuota $c) => $c->fecha_inicio->lessThan($fecha));
        foreach ($futuras as $cuota) {
            $pendiente = $enCurso !== null && $cuota->id === $enCurso->id ? $this->cotizador->pendienteEnCurso($credito, $version, $cuota, $fecha) : null;
            foreach ($cuota->conceptos as $cc) {
                if (! $cc->saldo->isPositive()) {
                    continue;
                }
                $cobrar = match (true) {
                    $cc->categoria === CategoriaConcepto::Capital => $cc->saldo,
                    $pendiente !== null && $cc->categoria === CategoriaConcepto::InteresOrdinario => Decimal::min($pendiente['interes'], $cc->saldo),
                    $pendiente !== null && $cc->categoria === CategoriaConcepto::IvaInteresOrdinario => Decimal::min($pendiente['iva'], $cc->saldo),
                    $pendiente !== null => $cc->saldo,
                    default => Decimal::cero(),
                };
                if ($cobrar->isPositive()) {
                    $pagos[] = new RenglonLibro($cc, 'pago', $cobrar, true, 0);
                    $necesario = $necesario->plus($cobrar);
                }
                $resto = $cc->saldo->minus($cobrar);
                if ($resto->isPositive()) {
                    $ajustes[] = new RenglonLibro($cc, 'ajuste', $resto->negated());
                }
            }
        }
        if ($restante->isLessThan($necesario)) {
            return null;
        }
        array_push($renglones, ...$pagos, ...$ajustes);

        return $restante->minus($necesario);
    }

    /**
     * Abono a capital con recálculo del calendario restante (Motor: CalculadoraPrepago). Solo si
     * todas las cuotas anteriores están pagadas, la cuota en curso no tiene abonos y la fecha valor
     * cae dentro de su periodo; si no, devuelve null y el excedente se aplica como pago adelantado.
     * Los renglones de pago se cargan al capital de las cuotas reemplazadas, de la última hacia atrás.
     *
     * @param  Collection<int, Cuota>  $cuotas
     * @param  list<RenglonLibro>  $renglones
     * @return array{version: VersionCondicionesCredito, reemplazadas: list<int>, cuotas: list<CuotaMotor>}|null
     */
    private function intentarAbonoCapital(Credito $credito, VersionCondicionesCredito $version, Collection $cuotas, BigDecimal $abono, DatosAplicacionPago $d, array &$renglones): ?array
    {
        $cubierto = [];
        foreach ($renglones as $r) {
            if ($r->concepto !== null) {
                $cubierto[$r->concepto->id] = ($cubierto[$r->concepto->id] ?? Decimal::cero())->plus($r->monto);
            }
        }
        $pendientes = $cuotas->filter(fn (Cuota $c) => $c->conceptos->contains(fn (ConceptoCuota $cc) => $cc->saldo->minus($cubierto[$cc->id] ?? Decimal::cero())->isPositive()));
        $siguiente = $cuotas->first(fn (Cuota $c) => $c->fecha_vencimiento->greaterThan($d->fechaValor));
        if ($siguiente === null || $pendientes->contains(fn (Cuota $c) => $c->numero < $siguiente->numero)) {
            return null;
        }
        if ($siguiente->conceptos->contains(fn (ConceptoCuota $cc) => $cc->pagado->isPositive() || $cc->condonado->isPositive()) || $d->fechaValor->lessThan($siguiente->fecha_inicio)) {
            return null;
        }
        $reemplazadas = $cuotas->filter(fn (Cuota $c) => $c->numero >= $siguiente->numero)->values();
        $saldoCapital = Decimal::monto(0);
        foreach ($reemplazadas as $c) {
            foreach ($c->conceptos as $cc) {
                if ($cc->categoria === CategoriaConcepto::Capital) {
                    $saldoCapital = $saldoCapital->plus($cc->saldo);
                }
            }
        }
        if (! $abono->isLessThan($saldoCapital)) {
            return null;
        }

        $tipo = $d->estrategiaExcedente === EstrategiaExcedente::AbonoCapitalReducePlazo ? TipoRecalculoPrepago::ReduccionPlazo : TipoRecalculoPrepago::ReduccionCuota;
        try {
            $parametros = $this->configuracion->parametrosTabla($credito, $credito->fecha_desembolso ?? $d->fechaValor, $credito->fecha_primer_pago, $version->tasa_anual);
            $tabla = $this->configuracion->tablaDesdeCuotas($credito, $version, $cuotas);
            $resultado = (new CalculadoraPrepago(new GeneradorTablaAmortizacion(new GeneradorCalendario($this->configuracion->traductor()->calendarioHabil($this->configuracion->versionProducto($credito))))))
                ->recalcular(new SolicitudPrepago($parametros, $tabla, $siguiente->numero - 1, $d->fechaValor->toDateTimeImmutable(), $abono, $tipo, $saldoCapital));
        } catch (ExcepcionMotorFinanciero) {
            return null;
        }
        if ($resultado->cuotas === []) {
            return null;
        }

        // Renglones de pago (abono) sobre el capital de las cuotas reemplazadas, de la última hacia atrás.
        $restante = $abono;
        foreach ($reemplazadas->reverse() as $c) {
            foreach ($c->conceptos as $cc) {
                if ($cc->categoria !== CategoriaConcepto::Capital || ! $cc->saldo->isPositive() || ! $restante->isPositive()) {
                    continue;
                }
                $parte = Decimal::min($cc->saldo, $restante);
                $renglones[] = new RenglonLibro($cc, 'pago', $parte, true, 0);
                $restante = $restante->minus($parte);
            }
        }

        $nueva = $this->constructor->crearVersion($credito, [
            'motivo' => $tipo === TipoRecalculoPrepago::ReduccionPlazo ? 'prepago_reduce_plazo' : 'prepago_reduce_cuota',
            'fecha_inicio' => $d->fechaValor->toDateString(),
            'monto_principal' => $version->monto_principal,
            'saldo_capital_inicial' => $resultado->saldoNuevo,
            'tasa_anual' => $version->tasa_anual,
            'tasa_moratoria_anual' => $version->tasa_moratoria_anual,
            'regla_tasa_id' => $version->regla_tasa_id,
            'regla_tasa_descripcion' => $version->regla_tasa_descripcion,
            'frecuencia' => $version->frecuencia,
            'numero_cuotas' => $siguiente->numero - 1 + count($resultado->cuotas),
            'plazo_meses' => $version->plazo_meses,
            'metodo_amortizacion' => $version->metodo_amortizacion,
            'convencion_dias' => $version->convencion_dias,
            'base_moratorio' => $version->base_moratorio,
            'iva_tasa' => $version->iva_tasa,
            'iva_sobre_interes' => $version->iva_sobre_interes,
            'iva_sobre_moratorios' => $version->iva_sobre_moratorios,
            'cuota' => $resultado->cuotas[0]->capital->plus($resultado->cuotas[0]->interes)->plus($resultado->cuotas[0]->ivaInteres),
            'cuota_cargos_calendario' => $version->cuota_cargos_calendario,
            'cuota_total' => $resultado->cuotas[0]->total,
            'cuota_nivelada' => $resultado->cuotaNivelada ?? $version->cuota_nivelada,
            'capital_por_periodo' => $resultado->capitalPorPeriodo ?? $version->capital_por_periodo,
            'creado_por' => $d->operador?->id,
        ]);

        return ['version' => $nueva, 'reemplazadas' => array_values(array_map('intval', $reemplazadas->pluck('id')->all())), 'cuotas' => $resultado->cuotas];
    }

    /**
     * @param  array{version: VersionCondicionesCredito, reemplazadas: list<int>, cuotas: list<CuotaMotor>}  $recalculo
     */
    private function asentarRecalculo(Credito $credito, array $recalculo, MovimientoCredito $pago, DatosAplicacionPago $d): void
    {
        $nueva = $recalculo['version'];
        $ids = $recalculo['reemplazadas'];
        $cuotasMotor = $recalculo['cuotas'];

        // Saldo remanente de las cuotas reemplazadas (después del abono) se ajusta a cero.
        $renglones = [];
        foreach (ConceptoCuota::query()->whereIn('cuota_id', $ids)->get() as $cc) {
            if ($cc->saldo->isPositive()) {
                $renglones[] = new RenglonLibro($cc, 'ajuste', $cc->saldo->negated());
            }
        }
        DB::table('cuotas')->whereIn('id', $ids)->update(['estado' => 'reemplazada', 'vigente' => false, 'updated_at' => Carbon::now()]);

        $plan = $this->constructor->crearCalendario($credito, $nueva, $cuotasMotor, $nueva->motivo, $credito->dias_tolerancia);
        foreach ($plan['conceptos'] as $c) {
            $renglones[] = new RenglonLibro($c, 'cargo', $c->monto_programado);
        }
        $neto = Decimal::cero();
        foreach ($renglones as $r) {
            $neto = $neto->plus($r->monto);
        }
        $mov = $this->libro->registrar($credito, new DatosMovimiento(
            tipo: TipoMovimientoCredito::Recalculo,
            monto: $neto->abs(),
            fechaValor: $d->fechaValor,
            origenTipo: 'recalculo',
            origenUuid: $pago->uuid,
            operadoPor: $d->operador?->id,
            metadatos: ['version_condiciones_uuid' => $nueva->uuid, 'cuotas_reemplazadas' => count($ids), 'neto' => Decimal::texto($neto)],
        ), $renglones);
        // La primera cuota nueva hereda lo devengado por la cuota en curso reemplazada hasta la fecha valor.
        $this->devengo->heredar($plan['cuotas'][0]->id, $ids, $d->fechaValor);
        $ultima = end($plan['cuotas']);
        $credito->forceFill([
            'version_condiciones_vigente_id' => $nueva->id,
            'calendario_vigente_id' => $plan['calendario']->id,
            'fecha_vencimiento' => $ultima !== false ? $ultima->fecha_vencimiento->toDateString() : $credito->fecha_vencimiento,
        ])->save();
        $this->outbox->registrar('creditos.calendario_recalculado', 'credito', $credito->id, [
            'credito_uuid' => $credito->uuid, 'version_condiciones_uuid' => $nueva->uuid, 'motivo' => $nueva->motivo, 'pago_movimiento_uuid' => $pago->uuid,
        ]);
    }

    private function revertirRecalculo(Credito $credito, MovimientoCredito $recalculo, User $usuario, string $motivo): void
    {
        $detalles = DetalleMovimientoCredito::query()->where('movimiento_id', $recalculo->id)->get();
        $conceptos = ConceptoCuota::query()->whereIn('id', $detalles->pluck('concepto_cuota_id')->filter()->all())->get()->keyBy('id');
        $renglones = [];
        foreach ($detalles as $det) {
            $renglones[] = new RenglonLibro($conceptos[$det->concepto_cuota_id], $det->efecto, $det->monto->negated());
        }
        $nuevas = $detalles->where('efecto', 'cargo')->pluck('cuota_id')->unique()->values()->all();
        $viejas = $detalles->where('efecto', 'ajuste')->pluck('cuota_id')->unique()->values()->all();
        // Pagos/condonaciones posteriores ya se validaron como inexistentes.
        DB::table('cuotas')->whereIn('id', $nuevas)->update(['estado' => 'reemplazada', 'vigente' => false, 'updated_at' => Carbon::now()]);
        DB::select("SELECT set_config('corelana.creditos_reactivar_cuotas', 'on', true)");
        DB::table('cuotas')->whereIn('id', $viejas)->update(['estado' => 'pendiente', 'vigente' => true, 'updated_at' => Carbon::now()]);
        DB::select("SELECT set_config('corelana.creditos_reactivar_cuotas', 'off', true)");

        $this->libro->registrar($credito, new DatosMovimiento(
            tipo: TipoMovimientoCredito::Reverso,
            monto: $recalculo->monto,
            fechaValor: $recalculo->fecha_valor,
            origenTipo: 'reverso',
            origenUuid: $recalculo->uuid,
            clase: ClaseTransaccion::Reverso,
            operadoPor: $usuario->id,
            movimientoReversadoId: $recalculo->id,
            motivo: $motivo,
            autorizadoPor: $usuario->id,
            metadatos: ['tipo_reversado' => 'recalculo'],
        ), $renglones);
        // Las cuotas del calendario revertido no devengan nada (lo devengado se compensa al conciliar).
        DB::table('conceptos_cuota')->whereIn('cuota_id', $nuevas)->where('categoria', CategoriaConcepto::InteresOrdinario->value)
            ->update(['devengo_monto' => '0', 'updated_at' => Carbon::now()]);

        /** @var VersionCondicionesCredito $actual */
        $actual = VersionCondicionesCredito::query()->findOrFail($credito->version_condiciones_vigente_id);
        /** @var VersionCondicionesCredito $anterior */
        $anterior = VersionCondicionesCredito::query()->where('credito_id', $credito->id)->where('numero', '<', $actual->numero)->orderByDesc('numero')->firstOrFail();
        $calendario = DB::table('calendarios_pago')->where('credito_id', $credito->id)->where('version_condiciones_id', $anterior->id)->orderByDesc('numero_version')->value('id');
        $ultima = Cuota::query()->where('credito_id', $credito->id)->where('vigente', true)->max('fecha_vencimiento');
        $credito->forceFill([
            'version_condiciones_vigente_id' => $anterior->id,
            'calendario_vigente_id' => $calendario,
            'fecha_vencimiento' => $ultima,
        ])->save();
    }

    /**
     * Liquidación automática, regreso a vigente y eventos posteriores a un abono.
     */
    private function postPago(Credito $credito, SaldoCredito $saldo, CarbonImmutable $fechaValor, ?int $usuarioId, MovimientoCredito $movimiento): bool
    {
        if ($saldo->saldo_total->isZero()) {
            $credito->forceFill(['fecha_liquidacion' => $fechaValor->toDateString()]);
            $this->libro->cambiarEstado($credito, EstadoCredito::Liquidado, 'Saldo total cubierto', $usuarioId, $fechaValor, metadatos: ['movimiento_uuid' => $movimiento->uuid]);
            DB::table('clientes')->where('id', $credito->cliente_id)->increment('ciclo');
            $this->cartera->cerrarAsignaciones($credito, 'credito_liquidado');
            $saldo->forceFill(['saldo_liquidar' => Decimal::monto(0)])->save();
            $this->outbox->registrar('creditos.credito_liquidado', 'credito', $credito->id, [
                'credito_uuid' => $credito->uuid,
                'numero_contrato' => $credito->numero_contrato,
                'cliente_id' => $credito->cliente_id,
                'fecha_liquidacion' => $fechaValor->toDateString(),
                'movimiento_uuid' => $movimiento->uuid,
                'saldo_a_favor' => (string) $saldo->saldo_a_favor,
            ]);

            return true;
        }
        $this->evaluarRegresoVigente($credito, $saldo, $usuarioId);

        return false;
    }

    /**
     * Evalúa el pago sostenido (si el crédito está en observación) y el regreso de cartera vencida a
     * vigente: sin atraso (dias_vencido = 0) y, si la política lo exige (por omisión sí), con el pago
     * sostenido alcanzado (ServicioPagoSostenido). Requiere el crédito bloqueado.
     */
    public function evaluarRegresoVigente(Credito $credito, SaldoCredito $saldo, ?int $usuarioId): void
    {
        $alcanzado = $credito->pago_sostenido_requerido
            && $this->pagoSostenido->evaluar($credito, $saldo->calculado_al ?? $this->fechas->hoy(), $saldo);
        if ($credito->estado !== EstadoCredito::Vencido || $saldo->dias_vencido > 0) {
            return;
        }
        if ($credito->pago_sostenido_requerido && ! $alcanzado && $this->politicas->para($credito)->regreso_vigente_requiere_pago_sostenido) {
            return;
        }
        $fecha = $this->fechas->hoy();
        $importes = [
            'capital' => $saldo->saldo_capital,
            'interes' => $saldo->saldo_interes,
            'iva_interes' => $saldo->saldo_iva_interes,
            'moratorio' => $saldo->saldo_moratorio,
        ];
        $credito->forceFill(['fecha_traspaso_vencida' => null]);
        $this->libro->cambiarEstado($credito, EstadoCredito::Vigente, $credito->pago_sostenido_requerido ? 'Pago sostenido alcanzado: regreso a cartera vigente' : 'Sin atraso: regreso a cartera vigente', $usuarioId, $fecha, metadatos: [
            'pago_sostenido_alcanzado_en' => $credito->pago_sostenido_alcanzado_en?->toDateString(),
            'pagos_sostenidos_consecutivos' => $credito->pagos_sostenidos_consecutivos,
        ]);
        $mov = $this->libro->registrar($credito, new DatosMovimiento(
            tipo: TipoMovimientoCredito::TraspasoVigente,
            monto: $saldo->saldo_total,
            fechaValor: $fecha,
            origenTipo: 'traspaso',
            origenUuid: (string) Str::uuid7(),
            operadoPor: $usuarioId,
            metadatos: array_map(fn ($v) => (string) $v, $importes),
        ), []);
        $this->contabilizador->contabilizar($credito, 'cartera.traspasada_vigente', $mov->uuid, $fecha, $importes, 'Traspaso a cartera vigente', $usuarioId);
        $this->outbox->registrar('creditos.credito_regularizado', 'credito', $credito->id, ['credito_uuid' => $credito->uuid, 'fecha' => $fecha->toDateString()]);
    }

    private function conceptoDe(Credito $credito, Cuota $cuota, CategoriaConcepto $categoria, TipoConcepto $tipo, string $codigo): ConceptoCuota
    {
        /** @var ConceptoCuota|null $c */
        $c = ConceptoCuota::query()->where('cuota_id', $cuota->id)->where('codigo', $codigo)->first();

        return $c ?? $this->constructor->crearConcepto($credito, $cuota, $categoria, $tipo, $codigo, Decimal::monto(0));
    }

    private function referencia(Credito $credito, CarbonImmutable $fechaValor): CarbonImmutable
    {
        $hoy = $this->libro->fechaReferencia($credito);

        return $fechaValor->greaterThan($hoy) ? $fechaValor : $hoy;
    }

    /**
     * Importes contables (pago.aplicado / pago.reversado) de un movimiento de pago.
     *
     * @return array<string, BigDecimal>
     */
    public function importesContables(Credito $credito, MovimientoCredito $movimiento, ?bool $carteraVencida = null): array
    {
        $vencida = $carteraVencida ?? $credito->estado === EstadoCredito::Vencido;
        $importes = [];
        foreach (DetalleMovimientoCredito::query()->where('movimiento_id', $movimiento->id)->get() as $det) {
            $monto = $det->monto->abs();
            if ($det->efecto === 'saldo_a_favor') {
                $clave = 'excedente';
            } elseif ($det->efecto === 'pago') {
                $clave = CategoriaConcepto::from($det->categoria)->conceptoContable(TipoConcepto::from((string) $det->tipo_concepto), $vencida);
            } else {
                continue;
            }
            $importes[$clave] = ($importes[$clave] ?? Decimal::monto(0))->plus($monto);
        }

        return $importes;
    }

    private function resultadoDe(Credito $credito, MovimientoCredito $movimiento, bool $repetida): ResultadoAplicacion
    {
        $credito->refresh();
        $detalles = DetalleMovimientoCredito::query()->where('movimiento_id', $movimiento->id)->orderBy('id')->get();
        $cuotas = Cuota::query()->whereIn('id', $detalles->pluck('cuota_id')->filter()->unique()->all())->get()->keyBy('id');
        $codigos = ConceptoCuota::query()->whereIn('id', $detalles->pluck('concepto_cuota_id')->filter()->all())->pluck('codigo', 'id');
        $aplicaciones = [];
        $aFavor = Decimal::monto(0);
        foreach ($detalles as $det) {
            if ($det->efecto === 'saldo_a_favor') {
                $aFavor = $aFavor->plus($det->monto);
            }
            $cuota = $det->cuota_id !== null ? $cuotas[$det->cuota_id] : null;
            $aplicaciones[] = new AplicacionDetalle(
                $cuota?->uuid,
                $cuota?->numero,
                $cuota?->fecha_vencimiento->toDateString(),
                $det->categoria,
                $det->tipo_concepto,
                $det->concepto_cuota_id !== null ? (string) $codigos[$det->concepto_cuota_id] : null,
                (string) $det->monto,
                $det->es_pago_adelantado,
                $det->dias_vencido_cuota,
            );
        }
        $versionUuid = $movimiento->metadatos['version_condiciones_uuid'] ?? null;
        $original = $movimiento->tipo === TipoMovimientoCredito::Reverso && $movimiento->movimiento_reversado_id !== null
            ? MovimientoCredito::query()->find($movimiento->movimiento_reversado_id) : $movimiento;

        return new ResultadoAplicacion(
            movimientoUuid: $movimiento->uuid,
            creditoUuid: $credito->uuid,
            numeroContrato: $credito->numero_contrato,
            monto: (string) $movimiento->monto,
            aplicado: (string) $movimiento->monto_aplicado,
            excedente: (string) $movimiento->excedente,
            saldoAFavor: Decimal::texto($aFavor),
            estadoCredito: $credito->estado->value,
            liquidado: $credito->estado === EstadoCredito::Liquidado,
            diasAtrasoContrato: (int) ($movimiento->dias_atraso_contrato ?? 0),
            aplicaciones: $aplicaciones,
            importesContables: $movimiento->tipo === TipoMovimientoCredito::Pago && $original !== null
                ? array_map(fn (BigDecimal $v) => (string) $v->toScale(2), $this->importesContables($credito, $original))
                : [],
            repetida: $repetida,
            versionCondicionesUuid: is_string($versionUuid) ? $versionUuid : null,
            observaciones: array_values(array_map('strval', (array) ($movimiento->metadatos['observaciones'] ?? []))),
        );
    }
}
