<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\VersionCondicionesCredito;
use App\Dominios\MotorFinanciero\Datos\ConfiguracionPrelacion;
use App\Dominios\MotorFinanciero\Datos\Cuota as CuotaMotor;
use App\Dominios\MotorFinanciero\Datos\MontoConcepto;
use App\Dominios\MotorFinanciero\Datos\ParametrosMoratorio;
use App\Dominios\MotorFinanciero\Datos\ParametrosTabla;
use App\Dominios\MotorFinanciero\Datos\Redondeo;
use App\Dominios\MotorFinanciero\Datos\TablaAmortizacion;
use App\Dominios\MotorFinanciero\Datos\TotalesTabla;
use App\Dominios\MotorFinanciero\Enums\BaseMoratorio;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\ConsultaConfiguracionProducto;
use App\Dominios\Productos\Servicios\TraductorConfiguracionMotor;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Traduce un crédito persistido (versión de producto fijada + versión de condiciones + cuotas) a los
 * DTO del Motor Financiero. No calcula: solo arma entradas (Productos: TraductorConfiguracionMotor).
 */
final class ConfiguracionMotorCredito
{
    /** @var array<int, VersionProducto> */
    private array $versiones = [];

    public function __construct(
        private readonly ConsultaConfiguracionProducto $consulta,
        private readonly TraductorConfiguracionMotor $traductor,
    ) {}

    public function traductor(): TraductorConfiguracionMotor
    {
        return $this->traductor;
    }

    public function versionProducto(Credito $credito): VersionProducto
    {
        return $this->versionPorId($credito->version_producto_id);
    }

    public function versionPorId(int $versionProductoId): VersionProducto
    {
        return $this->versiones[$versionProductoId] ??= $this->consulta->versionCompleta($versionProductoId);
    }

    /**
     * Prelación del producto. Los tipos que tengan adeudo y no estén en el orden configurado (p. ej.
     * un cargo por evento en un producto sin cargos eventuales) se agregan AL FINAL en el orden por
     * defecto del motor, para no bloquear la cobranza (documentado en docs/creditos.md §4).
     */
    public function prelacion(Credito $credito): ConfiguracionPrelacion
    {
        $base = $this->traductor->prelacion($this->versionProducto($credito));
        $orden = $base->orden;
        foreach (TipoConcepto::prelacionPorDefecto() as $tipo) {
            if (! in_array($tipo, $orden, true)) {
                $orden[] = $tipo;
            }
        }

        return new ConfiguracionPrelacion($base->estrategia, $orden);
    }

    public function redondeo(Credito $credito): Redondeo
    {
        return $this->traductor->redondeo($this->versionProducto($credito));
    }

    public function parametrosMoratorio(Credito $credito, VersionCondicionesCredito $v): ParametrosMoratorio
    {
        $red = $this->redondeo($credito);

        return new ParametrosMoratorio(
            tasaAnual: $v->tasa_moratoria_anual,
            convencion: ConvencionDias::tryFrom($v->convencion_dias) ?? ConvencionDias::Real360,
            base: BaseMoratorio::tryFrom($v->base_moratorio) ?? BaseMoratorio::CapitalVencido,
            tasaIva: $v->iva_tasa,
            causaIva: $v->iva_sobre_moratorios,
            redondeo: $red,
            redondeoIva: $red,
        );
    }

    /** Parámetros de la tabla original (con la fecha real del desembolso). */
    public function parametrosTabla(Credito $credito, CarbonImmutable $fechaDesembolso, ?CarbonImmutable $fechaPrimerPago, ?BigDecimal $tasaAnual = null): ParametrosTabla
    {
        return $this->traductor->parametrosTabla(
            $this->versionProducto($credito),
            $credito->monto,
            $tasaAnual ?? $credito->tasa_anual,
            $credito->frecuencia,
            $credito->plazo,
            $fechaDesembolso,
            $fechaPrimerPago,
            $credito->periodos_gracia,
        );
    }

    /**
     * Tabla del motor reconstruida desde las cuotas vigentes persistidas (plan programado).
     *
     * @param  Collection<int, Cuota>|iterable<Cuota>  $cuotas  con conceptos cargados
     */
    public function tablaDesdeCuotas(Credito $credito, VersionCondicionesCredito $v, iterable $cuotas): TablaAmortizacion
    {
        $lista = [];
        foreach ($cuotas as $c) {
            $lista[] = $this->cuotaMotor($c);
        }

        return new TablaAmortizacion(
            montoSolicitado: $credito->monto,
            principal: $v->monto_principal,
            desembolsoNeto: $credito->desembolso_neto,
            cuotas: $lista,
            cargosIniciales: [],
            cuotaNivelada: $v->cuota_nivelada,
            capitalPorPeriodo: $v->capital_por_periodo,
            totales: TotalesTabla::desde($lista),
        );
    }

    public function cuotaMotor(Cuota $c): CuotaMotor
    {
        $capital = $interes = $iva = Decimal::monto(0);
        /** @var array<string, array{tipo: TipoConcepto, monto: BigDecimal, iva: BigDecimal}> $otros */
        $otros = [];
        foreach ($c->conceptos as $cc) {
            match ($cc->categoria) {
                CategoriaConcepto::Capital => $capital = $capital->plus($cc->monto_programado),
                CategoriaConcepto::InteresOrdinario => $interes = $interes->plus($cc->monto_programado),
                CategoriaConcepto::IvaInteresOrdinario => $iva = $iva->plus($cc->monto_programado),
                default => null,
            };
            if (! in_array($cc->categoria, [CategoriaConcepto::Capital, CategoriaConcepto::InteresOrdinario, CategoriaConcepto::IvaInteresOrdinario, CategoriaConcepto::InteresMoratorio, CategoriaConcepto::IvaInteresMoratorio], true)
                && $cc->monto_programado->isPositive()) {
                $codigo = str_starts_with($cc->codigo, 'iva_') ? substr($cc->codigo, 4) : $cc->codigo;
                $otros[$codigo] ??= ['tipo' => $cc->tipo_concepto, 'monto' => Decimal::monto(0), 'iva' => Decimal::monto(0)];
                if ($cc->categoria->esIva()) {
                    $otros[$codigo]['iva'] = $otros[$codigo]['iva']->plus($cc->monto_programado);
                } else {
                    $otros[$codigo]['tipo'] = $cc->tipo_concepto;
                    $otros[$codigo]['monto'] = $otros[$codigo]['monto']->plus($cc->monto_programado);
                }
            }
        }
        $conceptos = [];
        $total = $capital->plus($interes)->plus($iva);
        foreach ($otros as $codigo => $o) {
            $conceptos[] = new MontoConcepto((string) $codigo, $o['tipo'], $o['monto'], $o['iva']);
            $total = $total->plus($o['monto'])->plus($o['iva']);
        }

        return new CuotaMotor(
            numero: $c->numero,
            fechaInicio: $c->fecha_inicio->toDateTimeImmutable(),
            fechaVencimiento: $c->fecha_vencimiento->toDateTimeImmutable(),
            dias: $c->dias,
            saldoInicial: $c->saldo_capital_inicial,
            capital: $capital,
            interes: $interes,
            ivaInteres: $iva,
            conceptos: $conceptos,
            total: $total,
            saldoFinal: $c->saldo_capital_final,
            interesCapitalizado: Decimal::monto(0),
            esGracia: $c->es_gracia,
        );
    }
}
