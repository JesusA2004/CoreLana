<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Datos\DatosCastigo;
use App\Dominios\Creditos\Datos\DatosMovimiento;
use App\Dominios\Creditos\Datos\DatosNuevaVersionCondiciones;
use App\Dominios\Creditos\Datos\ProyeccionNuevaVersion;
use App\Dominios\Creditos\Datos\RenglonLibro;
use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Enums\ClaseTransaccion;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\TipoMovimientoCredito;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\ConceptoCuota;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\MovimientoCredito;
use App\Dominios\MotorFinanciero\Datos\Cuota as CuotaMotor;
use App\Dominios\MotorFinanciero\Datos\ParametrosTabla;
use App\Dominios\MotorFinanciero\Datos\TablaAmortizacion;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\PeriodicidadConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\GeneradorCalendario;
use App\Dominios\MotorFinanciero\Servicios\GeneradorTablaAmortizacion;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * API de Créditos para el dominio Reestructuras (docs/creditos.md §11). Cambios ADITIVOS: no altera el
 * comportamiento de ServicioCredito.
 *
 * Reestructura del mismo crédito (nueva versión de condiciones + calendario, las anteriores se conservan):
 *  - Fecha efectiva F. Cuotas VENCIDAS (vencimiento < F) con saldo: su capital pasa al nuevo principal;
 *    su interés/IVA y moratorio/IVA pasan a capital solo si se capitalizan; lo demás (y los cargos)
 *    queda exigible en esas cuotas, que siguen vigentes. Si una vencida queda en cero se reemplaza.
 *  - Cuota EN CURSO y FUTURAS (vencimiento ≥ F): se reemplazan. Su capital pasa al principal; los cargos
 *    por evento (programado 0) pasan a la primera cuota nueva; el interés y los cargos programados se
 *    regeneran con la nueva tabla. No se admite si tienen abonos a conceptos distintos de capital.
 *  - El calendario nuevo inicia en el inicio de la cuota en curso (o en F si todo estaba vencido): el
 *    interés del periodo en curso se cobra una sola vez, en la primera cuota nueva.
 *  - Movimiento tipo recalculo (operacion reestructura, origen reestructura/uuid) con ajustes (−saldo) en
 *    lo reemplazado y cargos de lo nuevo: Σ detalles = proyección (VerificadorIntegridad).
 *  - El estado NO cambia (cartera vencida reestructurada sigue vencida hasta pago sostenido, criterio CNBV);
 *    subestatus = reestructurado y se abre la observación de pago sostenido (ServicioPagoSostenido).
 *  - Devengo: la cuota en curso reemplazada se congela en F y la primera cuota nueva hereda lo devengado
 *    (ConciliadorDevengo): el periodo partido se devenga una sola vez. Contabilidad: reestructura.capitalizada (capitalización de intereses).
 */
final class ReestructuradorCredito
{
    public const EVENTO_CAPITALIZACION = 'reestructura.capitalizada';

    public function __construct(
        private readonly LibroCredito $libro,
        private readonly ConstructorCalendario $constructor,
        private readonly ConfiguracionMotorCredito $configuracion,
        private readonly CalculoMoratorioCredito $moratorio,
        private readonly ContabilizadorCreditos $contabilizador,
        private readonly ServicioCredito $creditos,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly ConciliadorDevengo $devengo,
        private readonly ServicioPagoSostenido $pagoSostenido,
    ) {}

    /** Proyección de lectura (no asienta nada; el moratorio pendiente se suma a los vencidos). */
    public function proyectar(Credito $credito, DatosNuevaVersionCondiciones $d): ProyeccionNuevaVersion
    {
        if (! $credito->estado->esActivo()) {
            throw ErrorCredito::noActivo($credito->estado->value);
        }
        $f = $d->fecha;
        if ($credito->fecha_desembolso !== null && $f->lessThan($credito->fecha_desembolso)) {
            throw new ErrorCredito('fecha_invalida', 'La fecha de la reestructura no puede ser anterior al desembolso.', [], 422);
        }
        $version = $this->creditos->versionVigente($credito);
        $cuotas = $this->libro->cuotasVigentes($credito);
        $pendiente = [];
        foreach ($this->moratorio->pendiente($credito, $version, $cuotas, $f) as $m) {
            $pendiente[$m['cuota']->id] = $m['moratorio'];
        }

        $cero = Decimal::monto(0);
        $capital = $capInteres = $capMoratorio = $remanente = $cero;
        /** @var array<string, BigDecimal> $vencidos */
        $vencidos = [];
        /** @var array<string, array{categoria: string, tipo: string, codigo: string, monto: BigDecimal}> $trasladados */
        $trasladados = [];
        $reemplazadas = [];
        $vencidas = [];
        $offset = 0;
        $inicio = null;
        $sumar = function (string $categoria, BigDecimal $monto) use (&$vencidos): void {
            $vencidos[$categoria] = ($vencidos[$categoria] ?? Decimal::monto(0))->plus($monto);
        };

        foreach ($cuotas as $cuota) {
            $m = $pendiente[$cuota->id] ?? null;
            if ($cuota->fecha_vencimiento->lessThan($f)) {
                $saldoCuota = $cero;
                foreach ($cuota->conceptos as $cc) {
                    $saldoCuota = $saldoCuota->plus($cc->saldo);
                }
                if (! $saldoCuota->isPositive() && $m === null) {
                    $offset = max($offset, $cuota->numero);

                    continue;
                }
                $vencidas[] = $cuota->id;
                $quedan = $cero;
                foreach ($cuota->conceptos as $cc) {
                    if (! $cc->saldo->isPositive()) {
                        continue;
                    }
                    $sumar($cc->categoria->value, $cc->saldo);
                    match (true) {
                        $cc->categoria === CategoriaConcepto::Capital => $capital = $capital->plus($cc->saldo),
                        $d->capitalizarIntereses && $this->esInteres($cc->categoria) => $capInteres = $capInteres->plus($cc->saldo),
                        $d->capitalizarMoratorios && $this->esMoratorio($cc->categoria) => $capMoratorio = $capMoratorio->plus($cc->saldo),
                        default => $quedan = $quedan->plus($cc->saldo),
                    };
                }
                if ($m !== null) {
                    $sumar(CategoriaConcepto::InteresMoratorio->value, $m->interes);
                    $sumar(CategoriaConcepto::IvaInteresMoratorio->value, $m->iva);
                    if ($d->capitalizarMoratorios) {
                        $capMoratorio = $capMoratorio->plus($m->interes)->plus($m->iva);
                    } else {
                        $quedan = $quedan->plus($m->interes)->plus($m->iva);
                    }
                }
                $remanente = $remanente->plus($quedan);
                if ($quedan->isPositive()) {
                    $offset = max($offset, $cuota->numero);
                } else {
                    $reemplazadas[] = $cuota->id;
                }

                continue;
            }

            // En curso y futuras: se reemplazan.
            $inicio ??= $cuota->fecha_inicio;
            $reemplazadas[] = $cuota->id;
            foreach ($cuota->conceptos as $cc) {
                if ($cc->categoria !== CategoriaConcepto::Capital && $cc->monto_programado->isPositive()
                    && ($cc->pagado->isPositive() || $cc->condonado->isPositive())) {
                    throw new ErrorCredito('reestructura_con_abonos_adelantados', "La cuota {$cuota->numero} tiene abonos a conceptos distintos de capital: reverse o aplique esos pagos antes de reestructurar.", ['cuota' => $cuota->numero], 409);
                }
                if (! $cc->saldo->isPositive()) {
                    continue;
                }
                if ($cc->categoria === CategoriaConcepto::Capital) {
                    $capital = $capital->plus($cc->saldo);
                } elseif (! $cc->monto_programado->isPositive()) {
                    $t = $trasladados[$cc->codigo] ?? ['categoria' => $cc->categoria->value, 'tipo' => $cc->tipo_concepto->value, 'codigo' => $cc->codigo, 'monto' => $cero];
                    $t['monto'] = $t['monto']->plus($cc->saldo);
                    $trasladados[$cc->codigo] = $t;
                }
            }
        }

        $principal = $capital->plus($capInteres)->plus($capMoratorio);
        if (! $principal->isPositive()) {
            throw new ErrorCredito('sin_saldo_reestructurable', 'El crédito no tiene capital pendiente que reestructurar.', [], 409);
        }
        $inicioCalendario = $inicio === null || $inicio->greaterThan($f) ? $f : $inicio;
        $tasa = $d->tasaAnual ?? $version->tasa_anual;
        $frecuencia = $d->frecuencia ?? $version->frecuencia;
        $tabla = $this->tabla($credito, $principal, $tasa, $frecuencia, $d->plazo, $inicioCalendario, $d->fechaPrimerPago, $offset);
        if (! CarbonImmutable::instance($tabla->cuotas[0]->fechaVencimiento)->greaterThan($f)) {
            throw new ErrorCredito('primer_pago_requerido', 'El primer vencimiento del calendario nuevo quedaría en o antes de la fecha efectiva: indique una fecha de primer pago posterior.', ['primer_vencimiento' => $tabla->cuotas[0]->fechaVencimiento->format('Y-m-d')], 422);
        }

        return new ProyeccionNuevaVersion(
            fecha: $f,
            inicio: $inicioCalendario,
            capitalTrasladado: $capital,
            vencidos: $vencidos,
            interesCapitalizado: $capInteres,
            moratorioCapitalizado: $capMoratorio,
            nuevoPrincipal: $principal,
            remanenteExigible: $remanente,
            conceptosTrasladados: array_values($trasladados),
            offset: $offset,
            tabla: $tabla,
            cuotasReemplazadas: $reemplazadas,
            cuotasVencidas: $vencidas,
            tasaAnual: $tasa,
            frecuencia: $frecuencia,
            plazo: $d->plazo,
            carteraVencida: $credito->estado === EstadoCredito::Vencido,
        );
    }

    /**
     * Aplica la reestructura (una transacción; bloquea la fila del crédito). Idempotente por origenUuid.
     *
     * @return array<string, mixed>
     */
    public function aplicarNuevaVersionCondiciones(DatosNuevaVersionCondiciones $d): array
    {
        if ($d->origenUuid === '') {
            throw new ErrorCredito('origen_requerido', 'La reestructura requiere el uuid de origen (idempotencia).');
        }

        return DB::transaction(function () use ($d): array {
            $credito = $this->libro->bloquear($d->creditoUuid);
            $previo = $this->libro->existente($credito, TipoMovimientoCredito::Recalculo, 'reestructura', $d->origenUuid);
            if ($previo !== null) {
                return ['repetida' => true] + (array) ($previo->metadatos['resultado'] ?? []);
            }
            if (! $credito->estado->esActivo()) {
                throw ErrorCredito::noActivo($credito->estado->value);
            }
            $usuarioId = $d->operador?->id;
            $version = $this->creditos->versionVigente($credito);
            $this->creditos->asentarMoratorio($credito, $version, $d->fecha, $usuarioId);
            $p = $this->proyectar($credito, $d);

            // 1) Ajustes sobre lo que se traslada o se reemplaza.
            $renglones = [];
            $capInteres = ['interes' => Decimal::monto(0), 'iva_interes' => Decimal::monto(0), 'moratorio' => Decimal::monto(0), 'iva_moratorio' => Decimal::monto(0)];
            $vencidas = array_flip($p->cuotasVencidas);
            foreach (ConceptoCuota::query()->whereIn('cuota_id', array_unique([...$p->cuotasVencidas, ...$p->cuotasReemplazadas]))->orderBy('id')->get() as $cc) {
                if (! $cc->saldo->isPositive()) {
                    continue;
                }
                if (isset($vencidas[$cc->cuota_id])) {
                    $mueve = $cc->categoria === CategoriaConcepto::Capital
                        || ($d->capitalizarIntereses && $this->esInteres($cc->categoria))
                        || ($d->capitalizarMoratorios && $this->esMoratorio($cc->categoria));
                    if (! $mueve) {
                        continue;
                    }
                    $clave = match ($cc->categoria) {
                        CategoriaConcepto::InteresOrdinario => 'interes',
                        CategoriaConcepto::IvaInteresOrdinario => 'iva_interes',
                        CategoriaConcepto::InteresMoratorio => 'moratorio',
                        CategoriaConcepto::IvaInteresMoratorio => 'iva_moratorio',
                        default => null,
                    };
                    if ($clave !== null) {
                        $capInteres[$clave] = $capInteres[$clave]->plus($cc->saldo);
                    }
                }
                $renglones[] = new RenglonLibro($cc, 'ajuste', $cc->saldo->negated());
            }
            if ($p->cuotasReemplazadas !== []) {
                DB::table('cuotas')->whereIn('id', $p->cuotasReemplazadas)->update(['estado' => 'reemplazada', 'vigente' => false, 'updated_at' => Carbon::now()]);
            }

            // 2) Versión y calendario nuevos.
            $primera = $p->tabla->cuotas[0];
            $nueva = $this->constructor->crearVersion($credito, [
                'motivo' => $d->motivo,
                'fecha_inicio' => $p->inicio->toDateString(),
                'monto_principal' => $p->nuevoPrincipal,
                'saldo_capital_inicial' => $p->nuevoPrincipal,
                'tasa_anual' => $p->tasaAnual,
                'tasa_moratoria_anual' => $version->tasa_moratoria_anual,
                'regla_tasa_id' => $d->tasaAnual !== null ? 'reestructura' : $version->regla_tasa_id,
                'regla_tasa_descripcion' => $d->tasaAnual !== null ? mb_substr('Tasa pactada en reestructura '.$d->origenUuid, 0, 300) : $version->regla_tasa_descripcion,
                'frecuencia' => $p->frecuencia,
                'numero_cuotas' => count($p->tabla->cuotas),
                'plazo_meses' => Decimal::dividir($p->plazo * 12, $p->frecuencia->periodosPorAnio(), 4),
                'metodo_amortizacion' => $version->metodo_amortizacion,
                'convencion_dias' => $version->convencion_dias,
                'base_moratorio' => $version->base_moratorio,
                'iva_tasa' => $version->iva_tasa,
                'iva_sobre_interes' => $version->iva_sobre_interes,
                'iva_sobre_moratorios' => $version->iva_sobre_moratorios,
                'cuota' => $primera->capital->plus($primera->interes)->plus($primera->ivaInteres),
                'cuota_cargos_calendario' => $primera->total->minus($primera->capital)->minus($primera->interes)->minus($primera->ivaInteres),
                'cuota_total' => $primera->total,
                'cuota_nivelada' => $p->tabla->cuotaNivelada,
                'capital_por_periodo' => $p->tabla->capitalPorPeriodo,
                'creado_por' => $usuarioId,
            ]);
            $plan = $this->constructor->crearCalendario($credito, $nueva, $p->tabla->cuotas, $d->motivo, $credito->dias_tolerancia);
            foreach ($plan['conceptos'] as $c) {
                $renglones[] = new RenglonLibro($c, 'cargo', $c->monto_programado);
            }
            $cuotaUno = $plan['cuotas'][0];
            foreach ($p->conceptosTrasladados as $t) {
                $codigo = ConceptoCuota::query()->where('cuota_id', $cuotaUno->id)->where('codigo', $t['codigo'])->exists() ? 'reest_'.$t['codigo'] : $t['codigo'];
                $cc = $this->constructor->crearConcepto($credito, $cuotaUno, CategoriaConcepto::from($t['categoria']), TipoConcepto::from($t['tipo']), $codigo, Decimal::monto(0));
                $renglones[] = new RenglonLibro($cc, 'cargo', $t['monto']);
            }

            $ultima = end($plan['cuotas']);
            $resultado = [
                'credito_uuid' => $credito->uuid,
                'version_condiciones_uuid' => $nueva->uuid,
                'calendario_uuid' => $plan['calendario']->uuid,
                'fecha' => $p->fecha->toDateString(),
                'inicio_calendario' => $p->inicio->toDateString(),
                'capital_trasladado' => Decimal::texto($p->capitalTrasladado),
                'interes_capitalizado' => Decimal::texto($p->interesCapitalizado),
                'moratorio_capitalizado' => Decimal::texto($p->moratorioCapitalizado),
                'nuevo_principal' => Decimal::texto($p->nuevoPrincipal),
                'remanente_exigible' => Decimal::texto($p->remanenteExigible),
                'conceptos_trasladados' => array_map(fn (array $t) => ['categoria' => $t['categoria'], 'codigo' => $t['codigo'], 'monto' => Decimal::texto($t['monto'])], $p->conceptosTrasladados),
                'numero_cuotas' => count($plan['cuotas']),
                'primera_cuota' => $cuotaUno->numero,
                'cuota' => Decimal::texto($nueva->cuota_total ?? $primera->total),
                'fecha_vencimiento' => $ultima !== false ? $ultima->fecha_vencimiento->toDateString() : null,
                'cuotas_reemplazadas' => count($p->cuotasReemplazadas),
                'estado_credito' => $credito->estado->value,
            ];

            $movimiento = $this->libro->registrar($credito, new DatosMovimiento(
                tipo: TipoMovimientoCredito::Recalculo,
                monto: $p->nuevoPrincipal,
                fechaValor: $p->fecha,
                origenTipo: 'reestructura',
                origenUuid: $d->origenUuid,
                operacion: 'reestructura',
                operadoPor: $usuarioId,
                motivo: $d->motivo,
                autorizadoPor: $d->autorizadoPor?->id,
                metadatos: ['version_condiciones_uuid' => $nueva->uuid, 'resultado' => $resultado],
            ), $renglones);
            // Devengo: la cuota en curso reemplazada quedó congelada en F (LibroCredito); la primera cuota
            // nueva hereda lo devengado hasta F y solo devenga el resto (sin doble conteo ni huecos).
            $this->devengo->heredar($cuotaUno->id, $p->cuotasReemplazadas, $p->fecha);

            $credito->forceFill([
                'version_condiciones_vigente_id' => $nueva->id,
                'calendario_vigente_id' => $plan['calendario']->id,
                'fecha_vencimiento' => $ultima !== false ? $ultima->fecha_vencimiento->toDateString() : $credito->fecha_vencimiento,
                'subestatus' => 'reestructurado',
            ])->save();
            $hoy = $this->libro->fechaReferencia($credito);
            $this->libro->recalcularSaldos($credito, $p->fecha->greaterThan($hoy) ? $p->fecha : $hoy, $p->fecha);
            $this->devengo->conciliar($credito, $movimiento->uuid);
            // Pago sostenido (CNBV): observación desde la fecha efectiva de la reestructura.
            $this->pagoSostenido->iniciar($credito, 'reestructura', $p->fecha, $d->origenUuid);

            $sufijo = $p->carteraVencida ? '_vencido' : '';
            $poliza = $this->contabilizador->contabilizar($credito, self::EVENTO_CAPITALIZACION, $movimiento->uuid, $p->fecha, [
                'interes'.$sufijo => $capInteres['interes'],
                'iva_interes'.$sufijo => $capInteres['iva_interes'],
                'moratorio'.$sufijo => $capInteres['moratorio'],
                'iva_moratorio'.$sufijo => $capInteres['iva_moratorio'],
            ], 'Reestructura (capitalización)', $usuarioId);

            $this->auditoria->registrar('creditos.credito.reestructurado', $credito, ['version_condiciones_uuid' => $version->uuid], ['version_condiciones_uuid' => $nueva->uuid, 'nuevo_principal' => $resultado['nuevo_principal']], ['origen_uuid' => $d->origenUuid]);
            $this->outbox->registrar('creditos.credito_reestructurado', 'credito', $credito->id, $resultado + ['movimiento_uuid' => $movimiento->uuid, 'origen_uuid' => $d->origenUuid]);

            return ['repetida' => false, 'movimiento_uuid' => $movimiento->uuid, 'poliza_uuid' => $poliza['poliza_uuid'], 'contabilizacion' => $poliza['estado']] + $resultado;
        });
    }

    /**
     * Castiga un crédito en cartera vencida: el saldo permanece en el libro para cobranza (recuperación)
     * y se registra en cuentas de orden. Idempotente por origenUuid.
     *
     * @return array<string, mixed>
     */
    public function castigar(DatosCastigo $d): array
    {
        return DB::transaction(function () use ($d): array {
            $credito = $this->libro->bloquear($d->creditoUuid);
            $previo = $this->libro->existente($credito, TipoMovimientoCredito::Castigo, 'castigo', $d->origenUuid);
            if ($previo !== null) {
                return ['repetida' => true, 'movimiento_uuid' => $previo->uuid] + (array) ($previo->metadatos['resultado'] ?? []);
            }
            if ($credito->estado !== EstadoCredito::Vencido) {
                throw new ErrorCredito('castigo_requiere_cartera_vencida', 'Solo se castigan créditos en cartera vencida.', ['estado' => $credito->estado->value], 409);
            }
            $this->creditos->asentarMoratorio($credito, $this->creditos->versionVigente($credito), $d->fecha, $d->operador->id);
            $hoy = $this->libro->fechaReferencia($credito);
            $referencia = $d->fecha->greaterThan($hoy) ? $d->fecha : $hoy;
            $saldo = $this->libro->recalcularSaldos($credito, $referencia);

            $porCategoria = DB::table('saldos_credito_conceptos')->where('credito_id', $credito->id)->get(['categoria', 'saldo', 'atrasado'])->keyBy('categoria');
            $leer = fn (string $cat, string $col): BigDecimal => Decimal::monto((string) ($porCategoria[$cat]->{$col} ?? '0'));
            $capital = $saldo->saldo_capital;
            $interes = $leer('interes_ordinario', 'atrasado');
            $ivaInteres = $leer('iva_interes_ordinario', 'atrasado');
            $moratorio = $leer('interes_moratorio', 'saldo');
            if ($d->capitalNoReservado->isGreaterThan($capital)) {
                throw new ErrorCredito('monto_invalido', 'El capital no reservado excede el saldo de capital.', ['saldo_capital' => (string) $capital], 422);
            }
            $total = $capital->plus($interes)->plus($ivaInteres)->plus($moratorio);
            $resultado = [
                'credito_uuid' => $credito->uuid,
                'fecha' => $d->fecha->toDateString(),
                'capital' => Decimal::texto($capital),
                'interes' => Decimal::texto($interes),
                'iva_interes' => Decimal::texto($ivaInteres),
                'moratorio' => Decimal::texto($moratorio),
                'capital_no_reservado' => Decimal::texto($d->capitalNoReservado),
                'total_castigado' => Decimal::texto($total),
                'saldo_total_libro' => Decimal::texto($saldo->saldo_total),
                'dias_vencido' => $saldo->dias_vencido,
            ];
            $movimiento = $this->libro->registrar($credito, new DatosMovimiento(
                tipo: TipoMovimientoCredito::Castigo,
                monto: $total,
                fechaValor: $d->fecha,
                origenTipo: 'castigo',
                origenUuid: $d->origenUuid,
                clase: ClaseTransaccion::Castigo,
                operacion: 'castigo',
                operadoPor: $d->operador->id,
                motivo: $d->motivo,
                autorizadoPor: $d->autorizadoPor?->id,
                metadatos: ['resultado' => $resultado],
            ), []);
            $this->libro->cambiarEstado($credito, EstadoCredito::Castigado, $d->motivo, $d->operador->id, $d->fecha, ['castigado_en' => Carbon::now()], ['movimiento_uuid' => $movimiento->uuid, 'origen_uuid' => $d->origenUuid]);
            $this->libro->recalcularSaldos($credito, $referencia);

            $poliza = $this->contabilizador->contabilizar($credito, 'castigo.aplicado', $movimiento->uuid, $d->fecha, [
                'capital' => $capital->minus($d->capitalNoReservado),
                'capital_no_reservado' => $d->capitalNoReservado,
                'interes' => $interes,
                'iva_interes' => $ivaInteres,
                'moratorio' => $moratorio,
                'registro_orden' => $total,
            ], 'Castigo de cartera', $d->operador->id);

            $this->auditoria->registrar('creditos.credito.castigado', $credito, ['estado' => 'vencido'], ['estado' => 'castigado', 'total_castigado' => $resultado['total_castigado']], ['origen_uuid' => $d->origenUuid, 'autorizado_por' => $d->autorizadoPor?->id]);
            $this->outbox->registrar('creditos.credito_castigado', 'credito', $credito->id, $resultado + ['movimiento_uuid' => $movimiento->uuid, 'origen_uuid' => $d->origenUuid]);

            return ['repetida' => false, 'movimiento_uuid' => $movimiento->uuid, 'poliza_uuid' => $poliza['poliza_uuid'], 'contabilizacion' => $poliza['estado']] + $resultado;
        });
    }

    /** Movimiento de reestructura previo (para consultas de Reestructuras). */
    public function movimientoReestructura(Credito $credito, string $origenUuid): ?MovimientoCredito
    {
        return $this->libro->existente($credito, TipoMovimientoCredito::Recalculo, 'reestructura', $origenUuid);
    }

    private function tabla(Credito $credito, BigDecimal $principal, BigDecimal $tasa, Frecuencia $frecuencia, int $plazo, CarbonImmutable $inicio, ?CarbonImmutable $primerPago, int $offset): TablaAmortizacion
    {
        $vp = $this->configuracion->versionProducto($credito);
        $traductor = $this->configuracion->traductor();
        try {
            $base = $traductor->parametrosTabla($vp, $principal, $tasa, $frecuencia, $plazo, $inicio, $primerPago, 0);
            // Solo conceptos periódicos: los cargos al inicio ya se cobraron en la originación.
            $conceptos = array_values(array_filter($base->conceptos, fn ($c) => $c->periodicidad === PeriodicidadConcepto::PorCuota));
            $parametros = new ParametrosTabla($principal, $tasa, $base->metodo, $base->calendario, $base->convencion, $base->tasaIva, $base->ivaSobreInteres, $conceptos, null, $base->redondeo, $base->cuotaIncluyeIva);
            $tabla = (new GeneradorTablaAmortizacion(new GeneradorCalendario($traductor->calendarioHabil($vp))))->generar($parametros);
        } catch (ExcepcionMotorFinanciero $e) {
            throw new ErrorCredito('parametros_invalidos', 'El motor financiero rechazó las condiciones: '.$e->getMessage(), [], 422);
        }
        if ($offset === 0) {
            return $tabla;
        }
        $cuotas = array_map(fn (CuotaMotor $c) => new CuotaMotor(
            numero: $c->numero + $offset,
            fechaInicio: $c->fechaInicio,
            fechaVencimiento: $c->fechaVencimiento,
            dias: $c->dias,
            saldoInicial: $c->saldoInicial,
            capital: $c->capital,
            interes: $c->interes,
            ivaInteres: $c->ivaInteres,
            conceptos: $c->conceptos,
            total: $c->total,
            saldoFinal: $c->saldoFinal,
            interesCapitalizado: $c->interesCapitalizado,
            esGracia: $c->esGracia,
        ), $tabla->cuotas);

        return new TablaAmortizacion($tabla->montoSolicitado, $tabla->principal, $tabla->desembolsoNeto, $cuotas, $tabla->cargosIniciales, $tabla->cuotaNivelada, $tabla->capitalPorPeriodo, $tabla->totales);
    }

    private function esInteres(CategoriaConcepto $c): bool
    {
        return $c === CategoriaConcepto::InteresOrdinario || $c === CategoriaConcepto::IvaInteresOrdinario;
    }

    private function esMoratorio(CategoriaConcepto $c): bool
    {
        return $c === CategoriaConcepto::InteresMoratorio || $c === CategoriaConcepto::IvaInteresMoratorio;
    }
}
