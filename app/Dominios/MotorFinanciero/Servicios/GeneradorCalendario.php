<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Contratos\CalendarioHabil;
use App\Dominios\MotorFinanciero\Datos\ConfiguracionCalendario;
use App\Dominios\MotorFinanciero\Datos\Periodo;
use App\Dominios\MotorFinanciero\Enums\AjusteDiaInhabil;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\ReglaQuincenal;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use DateTimeImmutable;

/**
 * Genera las fechas de vencimiento y los periodos de cálculo de un crédito.
 * Función pura: mismas entradas → mismas fechas.
 */
final readonly class GeneradorCalendario
{
    private const MAX_DIAS_BUSQUEDA_HABIL = 60;

    private CalendarioHabil $calendarioHabil;

    public function __construct(?CalendarioHabil $calendarioHabil = null)
    {
        $this->calendarioHabil = $calendarioHabil ?? CalendarioHabilEnMemoria::todosHabiles();
    }

    /**
     * @return list<Periodo>
     */
    public function generar(ConfiguracionCalendario $config): array
    {
        // Sin primer pago explícito el ancla es el desembolso (desplazamiento 1): así un
        // desembolso el 28-ene vence el 28 de cada mes y no "fin de mes" por pasar por febrero.
        $ancla = $config->fechaPrimerPago ?? $config->fechaDesembolso;
        $desplazamiento = $config->fechaPrimerPago === null ? 1 : 0;
        if ($config->fechaPrimerPago === null && $config->frecuencia === Frecuencia::Quincenal && $config->reglaQuincenal === ReglaQuincenal::DiaQuinceYFinDeMes) {
            $ancla = $this->primeraQuincena($config->fechaDesembolso);
            $desplazamiento = 0;
        }

        $periodos = [];
        $inicio = $config->fechaDesembolso;
        for ($k = 0; $k < $config->plazo; $k++) {
            $nominal = $this->fechaNominal($config, $ancla, $k + $desplazamiento);
            $vencimiento = $this->ajustar($nominal, $config->ajusteInhabil);

            if ($vencimiento <= $inicio) {
                throw new ExcepcionMotorFinanciero(sprintf(
                    'El ajuste por día inhábil produjo un vencimiento (%s) no posterior al inicio del periodo (%s) en la cuota %d.',
                    Fechas::texto($vencimiento),
                    Fechas::texto($inicio),
                    $k + 1,
                ));
            }

            $periodos[] = new Periodo($k + 1, $inicio, $vencimiento, null, $nominal);
            $inicio = $vencimiento;
        }

        return $periodos;
    }

    public function ajustar(DateTimeImmutable $fecha, AjusteDiaInhabil $ajuste): DateTimeImmutable
    {
        if ($ajuste === AjusteDiaInhabil::Ninguno || $this->calendarioHabil->esHabil($fecha)) {
            return $fecha;
        }

        $paso = $ajuste === AjusteDiaInhabil::SiguienteHabil ? 1 : -1;
        $candidata = $fecha;
        for ($i = 0; $i < self::MAX_DIAS_BUSQUEDA_HABIL; $i++) {
            $candidata = Fechas::sumarDias($candidata, $paso);
            if ($this->calendarioHabil->esHabil($candidata)) {
                return $candidata;
            }
        }

        throw new ExcepcionMotorFinanciero('No se encontró un día hábil cercano a '.Fechas::texto($fecha).'.');
    }

    /**
     * Primer día 15 o fin de mes estrictamente posterior a la fecha.
     */
    private function primeraQuincena(DateTimeImmutable $d): DateTimeImmutable
    {
        $dia = (int) $d->format('j');
        if ($dia < 15) {
            return Fechas::de($d->format('Y-m-15'));
        }
        if (! Fechas::esUltimoDiaDelMes($d)) {
            return Fechas::ultimoDiaDelMes($d);
        }

        return Fechas::sumarDias($d, 15); // último día + 15 = día 15 del mes siguiente
    }

    private function fechaNominal(ConfiguracionCalendario $config, DateTimeImmutable $ancla, int $k): DateTimeImmutable
    {
        return match ($config->frecuencia) {
            Frecuencia::Diaria => Fechas::sumarDias($ancla, $k),
            Frecuencia::Semanal => Fechas::sumarDias($ancla, 7 * $k),
            Frecuencia::Catorcenal => Fechas::sumarDias($ancla, 14 * $k),
            Frecuencia::Quincenal => $config->reglaQuincenal === ReglaQuincenal::CadaQuinceDias
                ? Fechas::sumarDias($ancla, 15 * $k)
                : $this->quincena($ancla, $k),
            Frecuencia::Mensual => Fechas::sumarMeses($ancla, $k, $config->reglaFinDeMes),
            Frecuencia::Bimestral => Fechas::sumarMeses($ancla, 2 * $k, $config->reglaFinDeMes),
            Frecuencia::Trimestral => Fechas::sumarMeses($ancla, 3 * $k, $config->reglaFinDeMes),
            Frecuencia::Semestral => Fechas::sumarMeses($ancla, 6 * $k, $config->reglaFinDeMes),
            Frecuencia::Anual => Fechas::sumarMeses($ancla, 12 * $k, $config->reglaFinDeMes),
        };
    }

    /**
     * Secuencia alternada día 15 / último día del mes a partir de un ancla que debe ser
     * día 15 o fin de mes.
     */
    private function quincena(DateTimeImmutable $ancla, int $k): DateTimeImmutable
    {
        $primerDiaMes = Fechas::de($ancla->format('Y-m-01'));

        if ((int) $ancla->format('j') === 15) {
            $mes = Fechas::sumarMeses($primerDiaMes, intdiv($k, 2), false);

            return $k % 2 === 0 ? Fechas::de($mes->format('Y-m-15')) : Fechas::ultimoDiaDelMes($mes);
        }

        if (Fechas::esUltimoDiaDelMes($ancla)) {
            $mes = Fechas::sumarMeses($primerDiaMes, intdiv($k + 1, 2), false);

            return $k % 2 === 0 ? Fechas::ultimoDiaDelMes($mes) : Fechas::de($mes->format('Y-m-15'));
        }

        throw new ExcepcionMotorFinanciero('Con la regla quincenal día 15 / fin de mes, el primer pago debe ser día 15 o último día del mes.');
    }
}
