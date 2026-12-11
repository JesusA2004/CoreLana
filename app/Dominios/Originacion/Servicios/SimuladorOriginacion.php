<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\MotorFinanciero\Datos\ContextoTasa;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\GeneradorCalendario;
use App\Dominios\MotorFinanciero\Servicios\GeneradorTablaAmortizacion;
use App\Dominios\MotorFinanciero\Servicios\ResolutorTasa;
use App\Dominios\MotorFinanciero\Servicios\SimuladorCredito;
use App\Dominios\Originacion\Datos\ResultadoSimulacionOriginacion;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Productos\Datos\SolicitudSimulacion;
use App\Dominios\Productos\Modelos\ReglaTasa;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\TraductorConfiguracionMotor;
use App\Dominios\Productos\Servicios\ValidadorSolicitudSimulacion;

/**
 * Simula contra una versión CONCRETA de producto (la fijada en la solicitud al capturarla),
 * no contra la vigente. Compone los servicios existentes sin duplicar lógica:
 *   Productos: ValidadorSolicitudSimulacion (rangos/elegibilidad), TraductorConfiguracionMotor (DTO).
 *   Motor:     ResolutorTasa, GeneradorTablaAmortizacion (+ calendario hábil), SimuladorCredito::cat().
 */
final class SimuladorOriginacion
{
    public function __construct(
        private readonly ValidadorSolicitudSimulacion $validador,
        private readonly TraductorConfiguracionMotor $traductor,
        private readonly ResolutorTasa $resolutor,
        private readonly SimuladorCredito $simulador,
    ) {}

    /**
     * Errores de rangos/elegibilidad de la versión (vacío = cumple).
     *
     * @return array<string, list<string>>
     */
    public function errores(VersionProducto $v, SolicitudSimulacion $s): array
    {
        return $this->validador->errores($v, $s);
    }

    /**
     * @throws ErrorOriginacion 422 si el motor rechaza la simulación
     */
    public function simular(VersionProducto $v, SolicitudSimulacion $s): ResultadoSimulacionOriginacion
    {
        try {
            $regla = $this->resolutor->resolver($this->traductor->reglasTasa($v), new ContextoTasa(
                monto: $s->monto,
                plazo: $s->plazo,
                frecuencia: $s->frecuencia,
                fecha: $s->fechaDesembolso,
                ciclo: $s->ciclo,
                segmento: $s->segmento,
                sucursal: $s->sucursalUuid,
            ));

            $parametros = $this->traductor->parametrosTabla($v, $s->monto, $regla->tasaAnual, $s->frecuencia, $s->plazo, $s->fechaDesembolso, $s->fechaPrimerPago, $s->periodosGracia);
            $tabla = (new GeneradorTablaAmortizacion(new GeneradorCalendario($this->traductor->calendarioHabil($v))))->generar($parametros);
            $moratorio = $this->traductor->parametrosMoratorio($v, $regla->tasaAnual, $regla->tasaMoratoriaAnual);
        } catch (ExcepcionMotorFinanciero $e) {
            throw ErrorOriginacion::validacion(['simulacion' => [$e->getMessage()]], 'El motor financiero rechazó la simulación.', 'simulacion_rechazada');
        }

        $cat = null;
        $nota = SimuladorCredito::NOTA_CAT;
        try {
            $cat = $this->simulador->cat($tabla, $s->frecuencia->periodosPorAnio());
        } catch (ExcepcionMotorFinanciero $e) {
            $nota = 'CAT no calculable con la metodología implementada: '.$e->getMessage();
        }

        return new ResultadoSimulacionOriginacion($v, $regla, $this->describirRegla($v, (string) $regla->id), $parametros, $tabla, $moratorio, $cat, $nota);
    }

    private function describirRegla(VersionProducto $v, string $id): string
    {
        if ($id === TraductorConfiguracionMotor::ID_REGLA_BASE) {
            return 'Tasa base de la versión '.$v->numero_version;
        }

        /** @var ReglaTasa|null $r */
        $r = $v->reglasTasa->firstWhere('uuid', $id);

        return $r === null ? "Regla {$id}" : mb_substr(trim(($r->nombre ?? 'Regla').' (prioridad '.$r->prioridad.')'), 0, 300);
    }
}
