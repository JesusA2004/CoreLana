<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Servicios;

use App\Dominios\Creditos\Datos\DatosNuevaVersionCondiciones;
use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\CalculoMoratorioCredito;
use App\Dominios\Creditos\Servicios\ConfiguracionMotorCredito;
use App\Dominios\Creditos\Servicios\LibroCredito;
use App\Dominios\Creditos\Servicios\ReestructuradorCredito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\MotorFinanciero\Datos\TablaAmortizacion;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\GeneradorCalendario;
use App\Dominios\MotorFinanciero\Servicios\GeneradorTablaAmortizacion;
use App\Dominios\MotorFinanciero\Servicios\SimuladorCredito;
use App\Dominios\Reestructuras\Enums\TipoReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Calcula (sin persistir) la simulación comparativa de una solicitud a su fecha efectiva:
 *  - saldo actual por crédito y concepto (cotización de liquidación de Créditos),
 *  - condiciones anteriores y nuevas, nueva tabla del Motor Financiero y CAT (SimuladorCredito::cat),
 *  - costo restante sin reestructurar vs costo total con las nuevas condiciones y su diferencia.
 *
 * Definiciones (docs/reestructuras.md §3):
 *   costo_restante_anterior = Σ saldo de las cuotas vigentes (programado aún no pagado) + moratorio pendiente.
 *   costo_total_nuevo:
 *     reestructura  = Σ total de la nueva tabla + remanente exigible + cargos trasladados;
 *     crédito nuevo = Σ total de la nueva tabla (el cliente recibe además el dinero nuevo);
 *     condonación   = costo_restante_anterior − monto condonado;   castigo = sin cambio para el cliente.
 *   diferencia = costo_total_nuevo − costo_restante_anterior (positivo = costo de la reestructura).
 */
final class SimuladorReestructura
{
    public function __construct(
        private readonly ServicioCredito $creditos,
        private readonly ReestructuradorCredito $reestructurador,
        private readonly ConfiguracionMotorCredito $configuracion,
        private readonly LibroCredito $libro,
        private readonly CalculoMoratorioCredito $moratorio,
    ) {}

    /**
     * @param  Collection<int, Credito>  $creditos
     * @return array<string, mixed>
     */
    public function calcular(SolicitudReestructura $s, Collection $creditos): array
    {
        $fecha = $s->fecha_efectiva;
        $saldos = [];
        $total = Decimal::monto(0);
        $costoAnterior = Decimal::monto(0);
        $anteriores = [];
        foreach ($creditos as $c) {
            $cot = $this->cotizar($c, $fecha);
            $total = $total->plus($cot['total']);
            $restante = $this->costoRestante($c, $fecha);
            $costoAnterior = $costoAnterior->plus($restante);
            $saldos[] = [
                'credito_uuid' => $c->uuid,
                'numero_contrato' => $c->numero_contrato,
                'estado' => $c->estado->value,
                'dias_vencido' => ApoyoSolicitudes::diasVencido($c, $fecha),
                'cotizacion' => $cot,
                'saldos' => $this->saldosPorCategoria($c, $fecha),
                'costo_restante' => Decimal::texto($restante),
            ];
            $anteriores[] = $this->condicionesActuales($c);
        }
        $base = [
            'fecha' => $fecha->toDateString(),
            'saldo_actual' => ['creditos' => $saldos, 'total_liquidacion' => Decimal::texto($total)],
            'condiciones_anteriores' => ['creditos' => $anteriores],
            'total_liquidacion' => $total,
            'costo_restante_anterior' => $costoAnterior,
            'cat_anterior' => $creditos->count() === 1 ? $this->catActual($creditos->first()) : null,
        ];

        return $base + match ($s->tipo) {
            TipoReestructura::Reestructura => $this->reestructura($s, $creditos->first() ?? throw ErrorReestructura::noEncontrada('Crédito'), $costoAnterior),
            TipoReestructura::Renovacion, TipoReestructura::Refinanciamiento, TipoReestructura::Unificacion => $this->creditoNuevo($s, $creditos->first() ?? throw ErrorReestructura::noEncontrada('Crédito'), $total, $costoAnterior),
            TipoReestructura::Condonacion => $this->sinTabla($costoAnterior, $s->monto_condonacion ?? Decimal::monto(0), [
                'monto_condonacion' => Decimal::texto($s->monto_condonacion),
                'categorias' => $s->categorias_condonacion ?? [],
            ]),
            TipoReestructura::Castigo => $this->sinTabla($costoAnterior, Decimal::monto(0), [
                'capital_no_reservado' => Decimal::texto($s->monto_no_reservado),
                'nota' => 'El castigo no extingue la deuda: el saldo pasa a cuentas de orden y la cobranza continúa.',
            ]),
        };
    }

    public function datosNuevaVersion(SolicitudReestructura $s, Credito $credito, ?User $operador = null, ?User $autoriza = null): DatosNuevaVersionCondiciones
    {
        return new DatosNuevaVersionCondiciones(
            creditoUuid: $credito->uuid,
            fecha: $s->fecha_efectiva,
            plazo: $s->nuevo_plazo ?? throw new ErrorReestructura('plazo_requerido', 'La reestructura requiere el nuevo plazo.'),
            frecuencia: $s->nueva_frecuencia,
            tasaAnual: $s->nueva_tasa_anual,
            fechaPrimerPago: $s->fecha_primer_pago,
            capitalizarIntereses: $s->capitalizar_intereses,
            capitalizarMoratorios: $s->capitalizar_moratorios,
            origenUuid: $s->uuid,
            motivo: 'reestructura',
            operador: $operador,
            autorizadoPor: $autoriza,
        );
    }

    /** @return array<string, mixed> */
    private function reestructura(SolicitudReestructura $s, Credito $credito, BigDecimal $costoAnterior): array
    {
        $p = $this->reestructurador->proyectar($credito, $this->datosNuevaVersion($s, $credito));
        $tabla = $this->tablaArreglo($p->tabla);
        $trasladados = Decimal::monto(0);
        foreach ($p->conceptosTrasladados as $t) {
            $trasladados = $trasladados->plus($t['monto']);
        }
        $nuevo = BigDecimal::of($tabla['totales']['total'])->plus($p->remanenteExigible)->plus($trasladados);
        $cat = $this->cat($p->tabla, $p->frecuencia);

        return [
            'condiciones_nuevas' => [
                'tipo' => 'reestructura',
                'inicio_calendario' => $p->inicio->toDateString(),
                'capital_trasladado' => Decimal::texto($p->capitalTrasladado),
                'interes_capitalizado' => Decimal::texto($p->interesCapitalizado),
                'moratorio_capitalizado' => Decimal::texto($p->moratorioCapitalizado),
                'nuevo_principal' => Decimal::texto($p->nuevoPrincipal),
                'remanente_exigible' => Decimal::texto($p->remanenteExigible),
                'conceptos_trasladados' => array_map(fn (array $t) => ['categoria' => $t['categoria'], 'codigo' => $t['codigo'], 'monto' => Decimal::texto($t['monto'])], $p->conceptosTrasladados),
                'vencidos' => array_map(fn (BigDecimal $v) => Decimal::texto($v), $p->vencidos),
                'tasa_anual' => (string) $p->tasaAnual,
                'frecuencia' => $p->frecuencia->value,
                'plazo' => $p->plazo,
                'primera_cuota' => $p->offset + 1,
                'cuota' => $tabla['cuotas'][0]['total'] ?? '0.00',
                'cat' => $cat === null ? null : (string) $cat,
                'capitalizar_intereses' => $s->capitalizar_intereses,
                'capitalizar_moratorios' => $s->capitalizar_moratorios,
            ],
            'tabla_nueva' => $tabla,
            'monto_capitalizado' => $p->capitalizado(),
            'nuevo_principal' => $p->nuevoPrincipal,
            'costo_total_nuevo' => $nuevo,
            'diferencia' => $nuevo->minus($costoAnterior),
            'cat_nuevo' => $cat,
            'cuota_nueva' => $tabla['cuotas'][0]['total'] ?? '0.00',
            'periodos_por_anio' => $p->frecuencia->periodosPorAnio(),
        ];
    }

    /** @return array<string, mixed> */
    private function creditoNuevo(SolicitudReestructura $s, Credito $referencia, BigDecimal $liquidacion, BigDecimal $costoAnterior): array
    {
        $principal = $liquidacion->plus($s->dinero_nuevo);
        if (! $principal->isPositive()) {
            throw new ErrorReestructura('monto_invalido', 'El crédito nuevo debe tener un monto mayor a cero.');
        }
        $version = $this->creditos->versionVigente($referencia);
        $frecuencia = $s->nueva_frecuencia ?? $version->frecuencia;
        $tasa = $s->nueva_tasa_anual ?? $version->tasa_anual;
        $plazo = $s->nuevo_plazo ?? $referencia->plazo;
        $vp = $this->configuracion->versionProducto($referencia);
        $traductor = $this->configuracion->traductor();
        try {
            $parametros = $traductor->parametrosTabla($vp, $principal, $tasa, $frecuencia, $plazo, $s->fecha_efectiva, $s->fecha_primer_pago, 0);
            $tablaMotor = (new GeneradorTablaAmortizacion(new GeneradorCalendario($traductor->calendarioHabil($vp))))->generar($parametros);
        } catch (ExcepcionMotorFinanciero $e) {
            throw new ErrorReestructura('parametros_invalidos', 'El motor financiero rechazó las condiciones: '.$e->getMessage());
        }
        $tabla = $this->tablaArreglo($tablaMotor);
        $nuevo = BigDecimal::of($tabla['totales']['total']);
        $cat = $this->cat($tablaMotor, $frecuencia);

        return [
            'condiciones_nuevas' => [
                'tipo' => $s->tipo->value,
                'monto_liquidacion' => Decimal::texto($liquidacion),
                'dinero_nuevo' => Decimal::texto($s->dinero_nuevo),
                'monto_credito_nuevo' => Decimal::texto($principal),
                'desembolso_neto_estimado' => Decimal::texto($tablaMotor->desembolsoNeto->minus($liquidacion)),
                'tasa_anual' => (string) $tasa,
                'frecuencia' => $frecuencia->value,
                'plazo' => $plazo,
                'cuota' => $tabla['cuotas'][0]['total'] ?? '0.00',
                'cat' => $cat === null ? null : (string) $cat,
                'producto_version_id' => $vp->id,
                'nota' => 'Simulación con la versión de producto del crédito origen; la tasa y los cargos definitivos los resuelve Originación al capturar la solicitud del crédito nuevo.',
            ],
            'tabla_nueva' => $tabla,
            'monto_capitalizado' => Decimal::monto(0),
            'nuevo_principal' => $principal,
            'costo_total_nuevo' => $nuevo,
            'diferencia' => $nuevo->minus($costoAnterior),
            'cat_nuevo' => $cat,
            'cuota_nueva' => $tabla['cuotas'][0]['total'] ?? '0.00',
            'periodos_por_anio' => $frecuencia->periodosPorAnio(),
        ];
    }

    /**
     * @param  array<string, mixed>  $condiciones
     * @return array<string, mixed>
     */
    private function sinTabla(BigDecimal $costoAnterior, BigDecimal $reduccion, array $condiciones): array
    {
        $nuevo = Decimal::max($costoAnterior->minus($reduccion), Decimal::monto(0));

        return [
            'condiciones_nuevas' => $condiciones,
            'tabla_nueva' => ['cuotas' => [], 'totales' => null],
            'monto_capitalizado' => Decimal::monto(0),
            'nuevo_principal' => Decimal::monto(0),
            'costo_total_nuevo' => $nuevo,
            'diferencia' => $nuevo->minus($costoAnterior),
            'cat_nuevo' => null,
            'cuota_nueva' => null,
            'periodos_por_anio' => null,
        ];
    }

    /** @return array<string, mixed> */
    public function cotizar(Credito $c, CarbonImmutable $fecha): array
    {
        if ($c->estado->esActivo()) {
            return $this->creditos->cotizarLiquidacion($c->uuid, $fecha);
        }
        // Castigado: no hay liquidación anticipada; se informa el saldo del libro.
        $saldo = SaldoCredito::query()->where('credito_id', $c->id)->value('saldo_total');

        return ['credito_uuid' => $c->uuid, 'numero_contrato' => $c->numero_contrato, 'fecha' => $fecha->toDateString(), 'total' => Decimal::texto((string) ($saldo ?? '0'))];
    }

    public function costoRestante(Credito $c, CarbonImmutable $fecha): BigDecimal
    {
        if ($c->version_condiciones_vigente_id === null) {
            return Decimal::monto(0);
        }
        $cuotas = $this->libro->cuotasVigentes($c);
        $total = Decimal::monto(0);
        foreach ($cuotas as $cuota) {
            foreach ($cuota->conceptos as $cc) {
                $total = $total->plus($cc->saldo);
            }
        }
        if ($c->estado->esActivo()) {
            foreach ($this->moratorio->pendiente($c, $this->creditos->versionVigente($c), $cuotas, $fecha) as $m) {
                $total = $total->plus($m['moratorio']->interes)->plus($m['moratorio']->iva);
            }
        }

        return $total;
    }

    /** @return array<string, string> */
    private function saldosPorCategoria(Credito $c, CarbonImmutable $fecha): array
    {
        $r = [];
        $cuotas = $this->libro->cuotasVigentes($c);
        foreach ($cuotas as $cuota) {
            foreach ($cuota->conceptos as $cc) {
                $r[$cc->categoria->value] = ($r[$cc->categoria->value] ?? Decimal::monto(0))->plus($cc->saldo);
            }
        }
        if ($c->estado->esActivo()) {
            foreach ($this->moratorio->pendiente($c, $this->creditos->versionVigente($c), $cuotas, $fecha) as $m) {
                $r[CategoriaConcepto::InteresMoratorio->value] = ($r[CategoriaConcepto::InteresMoratorio->value] ?? Decimal::monto(0))->plus($m['moratorio']->interes);
                $r[CategoriaConcepto::IvaInteresMoratorio->value] = ($r[CategoriaConcepto::IvaInteresMoratorio->value] ?? Decimal::monto(0))->plus($m['moratorio']->iva);
            }
        }
        ksort($r);

        return array_map(fn (BigDecimal $v) => Decimal::texto($v), $r);
    }

    /** @return array<string, mixed> */
    public function condicionesActuales(Credito $c): array
    {
        $v = $c->version_condiciones_vigente_id !== null ? $this->creditos->versionVigente($c) : null;
        /** @var SaldoCredito|null $saldo */
        $saldo = SaldoCredito::query()->where('credito_id', $c->id)->first();

        return [
            'credito_uuid' => $c->uuid,
            'numero_contrato' => $c->numero_contrato,
            'estado' => $c->estado->value,
            'monto_original' => (string) $c->monto,
            'tasa_anual' => (string) ($v->tasa_anual ?? $c->tasa_anual),
            'frecuencia' => ($v->frecuencia ?? $c->frecuencia)->value,
            'numero_cuotas' => $v->numero_cuotas ?? $c->plazo,
            'cuotas_pendientes' => $saldo->cuotas_pendientes ?? null,
            'cuota' => $v?->cuota_total !== null ? (string) $v->cuota_total : null,
            'saldo_capital' => $saldo !== null ? (string) $saldo->saldo_capital : null,
            'dias_vencido' => $saldo->dias_vencido ?? 0,
            'fecha_vencimiento' => $c->fecha_vencimiento?->toDateString(),
            'version_condiciones' => $v?->numero,
        ];
    }

    private function catActual(?Credito $c): ?BigDecimal
    {
        if ($c === null || $c->version_condiciones_vigente_id === null) {
            return null;
        }
        try {
            $v = $this->creditos->versionVigente($c);
            $tabla = $this->configuracion->tablaDesdeCuotas($c, $v, $this->libro->cuotasVigentes($c));

            return $this->cat($tabla, $v->frecuencia);
        } catch (Throwable) {
            return null;
        }
    }

    private function cat(TablaAmortizacion $tabla, Frecuencia $frecuencia): ?BigDecimal
    {
        try {
            return (new SimuladorCredito)->cat($tabla, $frecuencia->periodosPorAnio())->cat;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{cuotas: list<array<string, mixed>>, totales: array<string, string>} */
    public function tablaArreglo(TablaAmortizacion $t): array
    {
        $cuotas = [];
        $sum = ['capital' => Decimal::monto(0), 'interes' => Decimal::monto(0), 'iva_interes' => Decimal::monto(0), 'otros' => Decimal::monto(0), 'total' => Decimal::monto(0)];
        foreach ($t->cuotas as $c) {
            $otros = $c->montoConceptos()->plus($c->ivaConceptos());
            $cuotas[] = [
                'numero' => $c->numero,
                'fecha_inicio' => $c->fechaInicio->format('Y-m-d'),
                'fecha_vencimiento' => $c->fechaVencimiento->format('Y-m-d'),
                'dias' => $c->dias,
                'saldo_inicial' => Decimal::texto($c->saldoInicial),
                'capital' => Decimal::texto($c->capital),
                'interes' => Decimal::texto($c->interes),
                'iva_interes' => Decimal::texto($c->ivaInteres),
                'otros' => Decimal::texto($otros),
                'total' => Decimal::texto($c->total),
                'saldo_final' => Decimal::texto($c->saldoFinal),
            ];
            $sum['capital'] = $sum['capital']->plus($c->capital);
            $sum['interes'] = $sum['interes']->plus($c->interes);
            $sum['iva_interes'] = $sum['iva_interes']->plus($c->ivaInteres);
            $sum['otros'] = $sum['otros']->plus($otros);
            $sum['total'] = $sum['total']->plus($c->total);
        }

        return ['cuotas' => $cuotas, 'totales' => array_map(fn (BigDecimal $v) => Decimal::texto($v), $sum)];
    }
}
