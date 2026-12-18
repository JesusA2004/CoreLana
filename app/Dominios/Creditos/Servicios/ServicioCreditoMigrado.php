<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Datos\DatosCreditoMigrado;
use App\Dominios\Creditos\Datos\DatosMovimiento;
use App\Dominios\Creditos\Datos\RenglonLibro;
use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Enums\ClaseTransaccion;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\EstadoCuota;
use App\Dominios\Creditos\Enums\TipoMovimientoCredito;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\CalendarioPago;
use App\Dominios\Creditos\Modelos\ConceptoCuota;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\DetalleMovimientoCredito;
use App\Dominios\Creditos\Modelos\HistorialEstadoCredito;
use App\Dominios\Creditos\Modelos\MovimientoCredito;
use App\Dominios\Tesoreria\Servicios\GeneradorReferenciaPago;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Alta ADITIVA de créditos migrados desde el sistema anterior (dominio Migración). No cambia el
 * comportamiento de ServicioCredito: crea el crédito ya vigente o vencido con su calendario REMANENTE y
 * saldos de apertura, sin simular pagos (docs/creditos.md «Créditos migrados»).
 *
 *  - origen_credito = migracion, fecha_corte_migracion = corte, sin solicitud/condiciones de Originación;
 *    numero_contrato = el del sistema anterior tal cual (numero_contrato_origen lo conserva).
 *  - Versión de condiciones 1 (motivo migracion) desde el corte y calendario 1 con las cuotas pendientes
 *    (número y fechas originales). El plan de cada concepto es el SALDO pendiente al corte.
 *  - Saldos: un movimiento inmutable `saldo_inicial_migracion` (clase MIGRACION, fecha valor = corte)
 *    por categoría, con un renglón `cargo` por cuota. Nunca pagos ficticios.
 *  - Devengo: lo devengado en el sistema anterior no se vuelve a devengar (ultimo_devengo = corte;
 *    cuota en curso con devengo_base = parte devengada al corte y devengo_inicio = corte).
 *  - Moratorio: el de Lendus queda asentado; CoreLana lo calcula del corte en adelante
 *    (CalculoMoratorioCredito).
 *  - La contabilidad de apertura (una póliza por lote) la hace Migración con importesApertura().
 *
 * Idempotente por origenUuid (= desembolso_uuid del crédito). Requiere empresa en contexto.
 */
final class ServicioCreditoMigrado
{
    public const ORIGEN = 'migracion';

    public function __construct(
        private readonly LibroCredito $libro,
        private readonly ConstructorCalendario $constructor,
        private readonly ConfiguracionMotorCredito $configuracion,
        private readonly ServicioCartera $cartera,
        private readonly PoliticasCartera $politicas,
        private readonly ServicioPagoSostenido $pagoSostenido,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    public function crearMigrado(DatosCreditoMigrado $d): Credito
    {
        return DB::transaction(function () use ($d): Credito {
            /** @var Credito|null $existente */
            $existente = Credito::query()->where('numero_contrato', $d->numeroContrato)
                ->where('estado', '<>', EstadoCredito::Cancelado->value)->lockForUpdate()->first();
            if ($existente !== null) {
                if ($existente->esMigrado() && $existente->desembolso_uuid === $d->origenUuid) {
                    return $existente;
                }
                throw new ErrorCredito('contrato_duplicado', "El contrato {$d->numeroContrato} ya existe en la empresa.", ['numero_contrato' => $d->numeroContrato], 409);
            }
            $this->validar($d);

            $vp = $this->configuracion->versionPorId($d->versionProductoId);
            $corte = $d->fechaCorte->startOfDay();
            $tolerancia = $vp->tolerancia_dias_moratorio;
            $capitalTotal = Decimal::cero();
            foreach ($d->cuotas as $c) {
                $capitalTotal = $capitalTotal->plus(Decimal::monto($c->conceptos[CategoriaConcepto::Capital->value] ?? '0'));
            }
            $primera = $d->cuotas[0];
            $ultima = $d->cuotas[count($d->cuotas) - 1];
            $zonaId = DB::table('sucursales')->where('id', $d->sucursalId)->value('zona_id');

            /** @var Credito $credito */
            $credito = Credito::query()->create([
                'numero_contrato' => $d->numeroContrato,
                'numero_contrato_origen' => $d->numeroContratoOrigen ?? $d->numeroContrato,
                'fecha_corte_migracion' => $corte->toDateString(),
                'solicitud_credito_id' => null,
                'condiciones_aprobadas_id' => null,
                'contrato_id' => null,
                'cliente_id' => $d->clienteId,
                'persona_id' => $d->personaId,
                'producto_crediticio_id' => $vp->producto_crediticio_id,
                'version_producto_id' => $vp->id,
                'sucursal_id' => $d->sucursalId,
                'nodo_id' => $d->nodoId,
                'zona_id' => $zonaId,
                'ruta_id' => $d->rutaId,
                'promotor_usuario_id' => $d->promotorUsuarioId,
                'coordinador_usuario_id' => $d->coordinadorUsuarioId,
                'ciclo' => max(1, $d->ciclo),
                'tipo_cliente' => $d->tipoCliente === 'renovacion' ? 'renovacion' : 'nuevo',
                'origen_credito' => self::ORIGEN,
                'estado' => EstadoCredito::PendienteDesembolso,
                'subestatus' => $d->subestatus,
                'estado_cambiado_en' => Carbon::now(),
                'monto' => Decimal::monto($d->monto),
                'principal' => Decimal::monto($d->monto),
                'desembolso_neto' => Decimal::monto($d->desembolsoNeto),
                'tasa_anual' => Decimal::tasa($d->tasaAnual),
                'tasa_moratoria_anual' => Decimal::tasa($d->tasaMoratoriaAnual),
                'frecuencia' => $d->frecuencia,
                'plazo' => $d->plazo,
                'periodos_gracia' => 0,
                'metodo_amortizacion' => $vp->metodo_amortizacion->value,
                'convencion_dias' => $vp->convencion_dias->value,
                'dias_tolerancia' => $tolerancia,
                'fecha_desembolso_estimada' => $d->fechaDesembolso->toDateString(),
                'fecha_primer_pago_estimada' => ($d->fechaPrimerPago ?? $primera->fechaVencimiento)->toDateString(),
                'etiquetas' => array_map('strval', $d->etiquetas),
                'comentario' => $d->comentario !== null ? mb_substr($d->comentario, 0, 1000) : null,
                'creado_por' => $d->usuarioId,
            ]);
            HistorialEstadoCredito::query()->create([
                'credito_id' => $credito->id,
                'estado_anterior' => null,
                'estado_nuevo' => EstadoCredito::PendienteDesembolso->value,
                'motivo' => 'Alta por migración desde el sistema anterior',
                'usuario_id' => $d->usuarioId,
                'metadatos' => ['origen_uuid' => $d->origenUuid],
                'ocurrido_en' => Carbon::now(),
            ]);

            $version = $this->constructor->crearVersion($credito, [
                'motivo' => self::ORIGEN,
                'fecha_inicio' => $corte->toDateString(),
                'monto_principal' => Decimal::monto($d->monto),
                'saldo_capital_inicial' => $capitalTotal,
                'tasa_anual' => Decimal::tasa($d->tasaAnual),
                'tasa_moratoria_anual' => Decimal::tasa($d->tasaMoratoriaAnual),
                'regla_tasa_id' => self::ORIGEN,
                'regla_tasa_descripcion' => 'Tasa del sistema anterior (migración)',
                'frecuencia' => $d->frecuencia,
                'numero_cuotas' => count($d->cuotas),
                'plazo_meses' => Decimal::dividir($d->plazo * 12, $d->frecuencia->periodosPorAnio(), 4),
                'metodo_amortizacion' => $credito->metodo_amortizacion,
                'convencion_dias' => $credito->convencion_dias,
                'base_moratorio' => $vp->base_moratorio->value,
                'iva_tasa' => $vp->iva_tasa,
                'iva_sobre_interes' => $vp->iva_sobre_interes,
                'iva_sobre_moratorios' => $vp->iva_sobre_moratorios,
                'cuota' => $d->cuota !== null ? Decimal::monto($d->cuota) : null,
                'cuota_cargos_calendario' => Decimal::monto($d->cuotaCargosCalendario ?? '0'),
                'cuota_total' => $d->cuota !== null ? Decimal::monto($d->cuota)->plus(Decimal::monto($d->cuotaCargosCalendario ?? '0')) : null,
                'creado_por' => $d->usuarioId,
            ]);

            /** @var CalendarioPago $calendario */
            $calendario = CalendarioPago::query()->create([
                'credito_id' => $credito->id,
                'version_condiciones_id' => $version->id,
                'numero_version' => 1,
                'desde_cuota' => $primera->numero,
                'motivo' => self::ORIGEN,
                'created_at' => Carbon::now(),
            ]);

            /** @var array<string, list<RenglonLibro>> $porCategoria */
            $porCategoria = [];
            $saldoCapital = $capitalTotal;
            $vencidas = [];
            foreach ($d->cuotas as $c) {
                $capital = Decimal::monto($c->conceptos[CategoriaConcepto::Capital->value] ?? '0');
                $total = Decimal::cero();
                foreach ($c->conceptos as $monto) {
                    $total = $total->plus(Decimal::monto($monto));
                }
                $vencimiento = $c->fechaVencimiento->startOfDay();
                /** @var Cuota $cuota */
                $cuota = Cuota::query()->create([
                    'credito_id' => $credito->id,
                    'calendario_pago_id' => $calendario->id,
                    'numero' => $c->numero,
                    'fecha_inicio' => $c->fechaInicio->toDateString(),
                    'fecha_vencimiento' => $vencimiento->toDateString(),
                    'fecha_limite' => $vencimiento->addDays($tolerancia)->toDateString(),
                    'dias' => (int) $c->fechaInicio->diffInDays($vencimiento),
                    'saldo_capital_inicial' => $saldoCapital,
                    'saldo_capital_final' => $saldoCapital->minus($capital),
                    'monto_programado' => $total,
                    'es_gracia' => false,
                    'estado' => EstadoCuota::Pendiente,
                    'vigente' => true,
                ]);
                $saldoCapital = $saldoCapital->minus($capital);
                if ($vencimiento->addDays($tolerancia)->lessThan($corte)) {
                    $vencidas[] = $cuota->id;
                }
                foreach (CategoriaConcepto::cases() as $categoria) {
                    $monto = Decimal::monto($c->conceptos[$categoria->value] ?? '0');
                    if (! $monto->isPositive() && $categoria !== CategoriaConcepto::Capital) {
                        continue;
                    }
                    $concepto = $this->constructor->crearConcepto($credito, $cuota, $categoria, $categoria->tipoMotor(), $categoria->value, $monto);
                    if ($categoria === CategoriaConcepto::InteresOrdinario) {
                        $this->prepararDevengo($concepto, $cuota, $corte, $monto);
                    }
                    if ($monto->isPositive()) {
                        $porCategoria[$categoria->value][] = new RenglonLibro($concepto, 'cargo', $monto);
                    }
                }
            }

            $credito->forceFill(['fecha_traspaso_vencida' => $d->estado === EstadoCredito::Vencido ? ($d->fechaTraspasoVencida ?? $corte)->toDateString() : null]);
            $this->libro->cambiarEstado($credito, EstadoCredito::Vigente, 'Saldo inicial de migración', $d->usuarioId, $corte, [
                'version_condiciones_vigente_id' => $version->id,
                'calendario_vigente_id' => $calendario->id,
                'fecha_desembolso' => $d->fechaDesembolso->toDateString(),
                'fecha_primer_pago' => ($d->fechaPrimerPago ?? $primera->fechaVencimiento)->toDateString(),
                'fecha_vencimiento' => $ultima->fechaVencimiento->toDateString(),
                'desembolso_uuid' => $d->origenUuid,
            ], ['origen_uuid' => $d->origenUuid]);
            if ($d->estado === EstadoCredito::Vencido) {
                $this->libro->cambiarEstado($credito, EstadoCredito::Vencido, 'Cartera vencida en el sistema anterior (migración)', $d->usuarioId, $corte);
            }

            foreach ($porCategoria as $categoria => $renglones) {
                $suma = Decimal::cero();
                foreach ($renglones as $r) {
                    $suma = $suma->plus($r->monto);
                }
                $this->libro->registrar($credito, new DatosMovimiento(
                    tipo: TipoMovimientoCredito::SaldoInicialMigracion,
                    monto: $suma,
                    fechaValor: $corte,
                    origenTipo: self::ORIGEN,
                    origenUuid: Uuid::uuid5($d->origenUuid, $categoria)->toString(),
                    clase: ClaseTransaccion::Migracion,
                    operacion: 'saldo_inicial_migracion',
                    operadoPor: $d->usuarioId,
                    metadatos: ['categoria' => $categoria, 'numero_contrato_origen' => $credito->numero_contrato_origen] + $d->metadatos,
                ), $renglones);
            }
            if ($vencidas !== []) {
                DB::table('cuotas')->whereIn('id', $vencidas)->update(['moratorio_calculado_hasta' => $corte->toDateString(), 'updated_at' => Carbon::now()]);
            }

            $saldo = $this->libro->recalcularSaldos($credito, $corte);
            $saldo->forceFill(['ultimo_devengo' => $corte->toDateString()])->save();

            $this->cartera->asignarInicial($credito, $d->gestorUsuarioId ?? $d->promotorUsuarioId, $d->usuarioId);
            if ($d->estado === EstadoCredito::Vencido && $this->politicas->para($credito)->regreso_vigente_requiere_pago_sostenido) {
                $this->pagoSostenido->iniciar($credito, 'cartera_vencida', $corte, $d->origenUuid);
            }
            try {
                app(GeneradorReferenciaPago::class)->generar('credito', $credito->id, $credito->uuid, $d->usuarioId);
            } catch (Throwable $e) {
                report($e); // se genera bajo demanda si Tesorería aún no está configurada
            }

            $this->auditoria->registrar('creditos.credito.migrado', $credito, null, [
                'numero_contrato' => $credito->numero_contrato,
                'estado' => $credito->estado->value,
                'fecha_corte' => $corte->toDateString(),
                'saldo_total' => (string) $saldo->saldo_total,
            ], ['origen_uuid' => $d->origenUuid]);
            $this->outbox->registrar('creditos.credito_migrado', 'credito', $credito->id, [
                'credito_uuid' => $credito->uuid,
                'numero_contrato' => $credito->numero_contrato,
                'estado' => $credito->estado->value,
                'fecha_corte' => $corte->toDateString(),
                'saldo_total' => (string) $saldo->saldo_total,
                'sucursal_id' => $credito->sucursal_id,
            ]);

            return $credito->refresh();
        });
    }

    /**
     * Importes de la póliza de apertura del crédito (lo que la cartera ya tenía reconocido al corte):
     * capital; interés e IVA devengados (cuotas vencidas completas + parte devengada de la cuota en
     * curso); moratorio; cargos de cuotas vencidas. Cartera vencida usa los conceptos *_vencido.
     *
     * @return array<string, BigDecimal> concepto contable => importe
     */
    public function importesApertura(Credito $credito): array
    {
        $corte = $credito->fecha_corte_migracion ?? throw new ErrorCredito('no_migrado', 'El crédito no es migrado.', null, 409);
        $vencida = $credito->estado === EstadoCredito::Vencido;
        $sufijo = $vencida ? '_vencido' : '';
        /** @var array<string, BigDecimal> $importes */
        $importes = [];
        foreach (['capital'.$sufijo, 'interes'.$sufijo, 'iva_interes'.$sufijo, 'moratorio'.$sufijo, 'cargo'] as $clave) {
            $importes[$clave] = Decimal::monto(0);
        }
        $filas = DB::table('detalles_movimiento_credito as d')->join('movimientos_credito as m', 'm.id', '=', 'd.movimiento_id')
            ->join('cuotas as cu', 'cu.id', '=', 'd.cuota_id')
            ->where('d.credito_id', $credito->id)->where('m.tipo', TipoMovimientoCredito::SaldoInicialMigracion->value)
            ->get(['d.categoria', 'd.monto', 'cu.fecha_inicio', 'cu.fecha_vencimiento']);
        foreach ($filas as $f) {
            $monto = Decimal::monto((string) $f->monto);
            $inicio = FechaNegocio::de((string) $f->fecha_inicio);
            $vencimiento = FechaNegocio::de((string) $f->fecha_vencimiento);
            $vencidaCuota = ! $vencimiento->greaterThan($corte);
            $fraccion = $vencidaCuota ? null : self::devengadoAlCorte($monto, $inicio, $vencimiento, $corte);
            switch ($f->categoria) {
                case 'capital':
                    $importes['capital'.$sufijo] = $importes['capital'.$sufijo]->plus($monto);
                    break;
                case 'interes_ordinario':
                    $importes['interes'.$sufijo] = $importes['interes'.$sufijo]->plus($fraccion ?? $monto);
                    break;
                case 'iva_interes_ordinario':
                    $importes['iva_interes'.$sufijo] = $importes['iva_interes'.$sufijo]->plus($fraccion ?? $monto);
                    break;
                case 'interes_moratorio':
                    $importes['moratorio'.$sufijo] = $importes['moratorio'.$sufijo]->plus($monto);
                    break;
                case 'iva_interes_moratorio':
                    break; // el IVA del moratorio se reconoce al cobro (pago.aplicado → 2.2.01)
                default:
                    if ($vencidaCuota && ! str_starts_with((string) $f->categoria, 'iva_')) {
                        $importes['cargo'] = $importes['cargo']->plus($monto);
                    }
            }
        }

        return $importes;
    }

    /**
     * Operaciones del libro de Créditos posteriores a la migración (impiden revertirla).
     *
     * @return list<string>
     */
    public function operacionesPosteriores(Credito $credito): array
    {
        $motivos = [];
        $otros = MovimientoCredito::query()->where('credito_id', $credito->id)
            ->where('tipo', '<>', TipoMovimientoCredito::SaldoInicialMigracion->value)->count();
        if ($otros > 0) {
            $motivos[] = "{$otros} movimiento(s) posteriores en el libro del crédito";
        }
        if (DB::table('devengos')->where('credito_id', $credito->id)->exists()) {
            $motivos[] = 'devengos de interés posteriores al corte';
        }
        if (DB::table('detalle_traspaso_cartera')->where('credito_id', $credito->id)->exists()) {
            $motivos[] = 'traspasos de cartera';
        }

        return $motivos;
    }

    /**
     * Revierte un crédito migrado SIN operaciones posteriores: reverso de cada saldo inicial (renglones
     * negados), cuotas fuera de vigencia, asignaciones cerradas y estado cancelado (libera el número de
     * contrato para reimportarlo). Nada se borra.
     */
    public function revertirMigrado(string $creditoUuid, string $motivo, User $usuario): Credito
    {
        return DB::transaction(function () use ($creditoUuid, $motivo, $usuario): Credito {
            $credito = $this->libro->bloquear($creditoUuid);
            if (! $credito->esMigrado()) {
                throw new ErrorCredito('no_migrado', 'El crédito no es migrado.', null, 409);
            }
            if ($credito->estado === EstadoCredito::Cancelado) {
                return $credito;
            }
            $motivos = $this->operacionesPosteriores($credito);
            if ($motivos !== []) {
                throw new ErrorCredito('migracion_con_operaciones', "El crédito {$credito->numero_contrato} tiene operaciones posteriores a la migración: ".implode('; ', $motivos).'.', ['motivos' => $motivos], 409);
            }
            $corte = $credito->fecha_corte_migracion ?? $this->libro->fechaReferencia($credito);
            $movimientos = MovimientoCredito::query()->where('credito_id', $credito->id)
                ->where('tipo', TipoMovimientoCredito::SaldoInicialMigracion->value)->orderBy('id')->get();
            foreach ($movimientos as $m) {
                $renglones = [];
                foreach (DetalleMovimientoCredito::query()->where('movimiento_id', $m->id)->orderBy('id')->get() as $det) {
                    /** @var ConceptoCuota $concepto */
                    $concepto = ConceptoCuota::query()->findOrFail($det->concepto_cuota_id);
                    $renglones[] = new RenglonLibro($concepto, $det->efecto, $det->monto->negated());
                }
                $this->libro->registrar($credito, new DatosMovimiento(
                    tipo: TipoMovimientoCredito::Reverso,
                    monto: $m->monto,
                    fechaValor: $corte,
                    origenTipo: 'migracion_reverso',
                    origenUuid: Uuid::uuid5($m->uuid, 'reverso')->toString(),
                    clase: ClaseTransaccion::Reverso,
                    operadoPor: $usuario->id,
                    movimientoReversadoId: $m->id,
                    motivo: $motivo,
                    autorizadoPor: $usuario->id,
                ), $renglones);
            }
            DB::table('cuotas')->where('credito_id', $credito->id)->where('vigente', true)
                ->update(['estado' => EstadoCuota::Reemplazada->value, 'vigente' => false, 'updated_at' => Carbon::now()]);
            $this->cartera->cerrarAsignaciones($credito, 'migracion_revertida');

            // Estado final cancelado fuera de la máquina normal (solo para migraciones revertidas).
            $anterior = $credito->estado;
            $credito->forceFill(['estado' => EstadoCredito::Cancelado, 'estado_cambiado_en' => Carbon::now(), 'pago_sostenido_requerido' => false, 'pago_sostenido_motivo' => null, 'pago_sostenido_desde' => null, 'pago_sostenido_alcanzado_en' => null])->save();
            HistorialEstadoCredito::query()->create([
                'credito_id' => $credito->id,
                'estado_anterior' => $anterior->value,
                'estado_nuevo' => EstadoCredito::Cancelado->value,
                'motivo' => mb_substr('Migración revertida: '.$motivo, 0, 500),
                'usuario_id' => $usuario->id,
                'fecha_valor' => $corte->toDateString(),
                'ocurrido_en' => Carbon::now(),
            ]);
            $this->libro->recalcularSaldos($credito, $corte);

            $this->auditoria->registrar('creditos.credito.migracion_revertida', $credito, ['estado' => $anterior->value], ['estado' => 'cancelado'], ['motivo' => $motivo]);
            $this->outbox->registrar('creditos.credito_migrado_revertido', 'credito', $credito->id, [
                'credito_uuid' => $credito->uuid,
                'numero_contrato' => $credito->numero_contrato,
                'motivo' => $motivo,
            ]);

            return $credito->refresh();
        });
    }

    /** Parte lineal (por días) de $monto devengada al corte en una cuota en curso; 0 si aún no inicia. */
    public static function devengadoAlCorte(BigDecimal $monto, CarbonImmutable $inicio, CarbonImmutable $vencimiento, CarbonImmutable $corte): BigDecimal
    {
        if (! $corte->greaterThan($inicio)) {
            return Decimal::monto(0);
        }
        if (! $corte->lessThan($vencimiento)) {
            return Decimal::monto($monto);
        }
        $dias = (int) $inicio->diffInDays($vencimiento);
        $transcurridos = (int) $inicio->diffInDays($corte);

        return $monto->multipliedBy($transcurridos)->dividedBy($dias, 2, RoundingMode::HalfEven);
    }

    /**
     * Devengo del interés de la cuota: vencida al corte = ya devengado (base = todo, no devenga más);
     * en curso = base devengada al corte y devenga el resto del corte al vencimiento; futura = normal.
     */
    private function prepararDevengo(ConceptoCuota $concepto, Cuota $cuota, CarbonImmutable $corte, BigDecimal $monto): void
    {
        $inicio = $cuota->fecha_inicio;
        $vencimiento = $cuota->fecha_vencimiento;
        if (! $corte->greaterThan($inicio)) {
            return;
        }
        $cambios = ! $corte->lessThan($vencimiento)
            ? ['devengo_base' => (string) Decimal::acumulado($monto)]
            : ['devengo_base' => (string) Decimal::acumulado(self::devengadoAlCorte($monto, $inicio, $vencimiento, $corte)), 'devengo_inicio' => $corte->toDateString()];
        DB::table('conceptos_cuota')->where('id', $concepto->id)->update($cambios + ['updated_at' => Carbon::now()]);
    }

    private function validar(DatosCreditoMigrado $d): void
    {
        $errores = [];
        if ($d->cuotas === []) {
            $errores['cuotas'][] = 'El crédito migrado requiere al menos una cuota pendiente.';
        }
        if (! in_array($d->estado, [EstadoCredito::Vigente, EstadoCredito::Vencido], true)) {
            $errores['estado'][] = 'Solo se migran créditos vigentes o vencidos.';
        }
        $anterior = null;
        $capital = Decimal::cero();
        foreach ($d->cuotas as $i => $c) {
            if ($anterior !== null && $c->numero <= $anterior) {
                $errores["cuotas.{$i}.numero"][] = 'Los números de cuota deben ser ascendentes y únicos.';
            }
            $anterior = $c->numero;
            if (! $c->fechaVencimiento->greaterThan($c->fechaInicio)) {
                $errores["cuotas.{$i}.fecha_vencimiento"][] = 'El vencimiento debe ser posterior al inicio de la cuota.';
            }
            foreach ($c->conceptos as $categoria => $monto) {
                if (CategoriaConcepto::tryFrom((string) $categoria) === null) {
                    $errores["cuotas.{$i}.conceptos"][] = "Categoría desconocida: {$categoria}.";

                    continue;
                }
                if (preg_match('/^\d{1,22}(\.\d{1,2})?$/', $monto) !== 1) {
                    $errores["cuotas.{$i}.conceptos.{$categoria}"][] = 'Monto inválido (cadena decimal ≥ 0 con hasta 2 decimales).';
                }
            }
            if (isset($c->conceptos['capital']) && preg_match('/^\d{1,22}(\.\d{1,2})?$/', $c->conceptos['capital']) === 1) {
                $capital = $capital->plus($c->conceptos['capital']);
            }
        }
        if (! $capital->isPositive()) {
            $errores['capital'][] = 'El saldo de capital del crédito migrado debe ser mayor a cero.';
        }
        if ($d->cuotas !== [] && ! $d->cuotas[0]->fechaVencimiento->greaterThan($d->fechaDesembolso)) {
            $errores['fecha_desembolso'][] = 'La fecha de desembolso debe ser anterior al primer vencimiento pendiente.';
        }
        if ($d->fechaPrimerPago !== null && ! $d->fechaPrimerPago->greaterThan($d->fechaDesembolso)) {
            $errores['fecha_primer_pago'][] = 'La fecha del primer pago debe ser posterior al desembolso.';
        }
        if ($errores !== []) {
            throw new ErrorCredito('migracion_invalida', 'Datos del crédito migrado inválidos.', $errores, 422);
        }
    }
}
