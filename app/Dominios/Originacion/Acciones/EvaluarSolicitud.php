<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\VariableEvaluacion;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\EstudioSocioeconomico;
use App\Dominios\Originacion\Modelos\EvaluacionCrediticia;
use App\Dominios\Originacion\Modelos\ParametrosEvaluacion;
use App\Dominios\Originacion\Modelos\ReglaEvaluacion;
use App\Dominios\Originacion\Modelos\ResultadoReglaEvaluacion;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Modelos\VisitaInvestigacion;
use App\Dominios\Originacion\Servicios\EvaluadorCapacidadPago;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Originacion\Servicios\MotorReglasEvaluacion;
use App\Dominios\Originacion\Servicios\SimuladorOriginacion;
use App\Dominios\Originacion\Servicios\VerificadorSolicitud;
use App\Dominios\Productos\Servicios\ConsultaConfiguracionProducto;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Evaluación crediticia (solicitud en evaluación; repetible: cada corrida crea la evaluación N+1).
 *
 * 1. Simula con la versión de producto de la solicitud (Motor) → cuota periódica máxima.
 * 2. Capacidad de pago con la fórmula de EvaluadorCapacidadPago y parametros_evaluacion.
 * 3. Pre-scoring con las reglas activas (se guarda clave + versión de cada regla).
 * 4. Persiste una evaluación inmutable con decisión SUGERIDA. No cambia el estado: la
 *    sugerencia nunca aprueba ni rechaza (decisión humana en dictamen/aprobación).
 * consulta_buro_id queda NULL hasta que exista el dominio Riesgos (sin datos simulados).
 */
final class EvaluarSolicitud
{
    public function __construct(
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly ConsultaConfiguracionProducto $productos,
        private readonly VerificadorSolicitud $verificador,
        private readonly SimuladorOriginacion $simulador,
        private readonly EvaluadorCapacidadPago $capacidad,
        private readonly MotorReglasEvaluacion $reglas,
        private readonly Auditoria $auditoria,
    ) {}

    public function ejecutar(SolicitudCredito $s, User $usuario): EvaluacionCrediticia
    {
        return DB::transaction(function () use ($s, $usuario) {
            $fila = $this->maquina->bloquear($s);
            if ($fila->estado !== EstadoSolicitud::EnAnalisis) {
                throw ErrorOriginacion::conflicto('Solo se evalúan solicitudes en evaluación.', 'estado_no_permite');
            }

            /** @var EstudioSocioeconomico|null $estudio */
            $estudio = EstudioSocioeconomico::query()->where('solicitud_credito_id', $fila->id)->first();
            if ($estudio === null) {
                throw ErrorOriginacion::conflicto('Registre el estudio socioeconómico antes de evaluar.', 'sin_estudio');
            }

            $version = $this->productos->versionCompleta($fila->version_producto_id);
            $datos = $this->verificador->datosSimulacion($fila);
            $simulacion = $this->simulador->simular($version, $datos);

            $parametros = ParametrosEvaluacion::aplicables($fila->producto_crediticio_id);
            $ratioMaximo = $parametros->ratio_maximo_cuota_ingreso ?? BigDecimal::of(ParametrosEvaluacion::RATIO_MAXIMO_POR_DEFECTO);
            $incluirDeudas = $parametros->incluir_deudas_en_egresos ?? true;
            $puntajeMinimo = $parametros->puntaje_minimo_sugerir_aprobar ?? 0;

            $cap = $this->capacidad->evaluar([
                'ingreso_principal' => $estudio->ingreso_principal_mensual,
                'otros_ingresos' => $estudio->otros_ingresos_mensuales,
                'gastos_familiares' => $estudio->gastos_familiares_mensuales,
                'renta_vivienda' => $estudio->renta_vivienda_mensual,
                'pagos_deudas' => $estudio->pagos_deudas_mensuales,
                'otros_egresos' => $estudio->otros_egresos_mensuales,
            ], $simulacion->cuotaMaxima(), $fila->frecuencia, $ratioMaximo, $incluirDeudas);

            $visitas = VisitaInvestigacion::query()->where('solicitud_credito_id', $fila->id)->where('estado', 'realizada')->get();
            $distancia = $visitas->pluck('distancia_domicilio_metros')->filter()->reduce(fn (?BigDecimal $max, BigDecimal $d) => $max === null || $d->isGreaterThan($max) ? $d : $max);
            $entero = fn (?int $x) => $x === null ? null : BigDecimal::of($x);

            $variables = [
                VariableEvaluacion::RatioCuotaIngreso->value => $cap->ratioCuotaIngreso,
                VariableEvaluacion::IngresoDisponible->value => $cap->ingresoDisponible,
                VariableEvaluacion::IngresoTotal->value => $cap->ingresoTotal,
                VariableEvaluacion::MontoSolicitado->value => $fila->monto_solicitado,
                VariableEvaluacion::Plazo->value => BigDecimal::of($fila->plazo),
                VariableEvaluacion::CicloCliente->value => $entero($datos->ciclo),
                VariableEvaluacion::Edad->value => $entero($datos->edad),
                VariableEvaluacion::AntiguedadNegocioMeses->value => $entero($estudio->antiguedad_negocio_meses),
                VariableEvaluacion::AniosResidencia->value => $entero($estudio->anios_residencia),
                VariableEvaluacion::DependientesEconomicos->value => $entero($estudio->dependientes_economicos),
                VariableEvaluacion::DistanciaVisitaMetros->value => $distancia,
                VariableEvaluacion::VisitasNegativas->value => BigDecimal::of($visitas->where('resultado', 'negativa')->count()),
            ];

            $reglas = ReglaEvaluacion::query()->aplicables($fila->producto_crediticio_id)->get();
            $res = $this->reglas->evaluar($reglas, $variables, $cap->cumple, $puntajeMinimo);

            $numero = (int) EvaluacionCrediticia::query()->where('solicitud_credito_id', $fila->id)->max('numero') + 1;
            $evaluacion = EvaluacionCrediticia::create([
                'solicitud_credito_id' => $fila->id,
                'numero' => $numero,
                'evaluado_por' => $usuario->id,
                'parametros_evaluacion_id' => $parametros?->id,
                'ingreso_total_mensual' => $cap->ingresoTotal,
                'egreso_total_mensual' => $cap->egresoTotal,
                'ingreso_disponible_mensual' => $cap->ingresoDisponible,
                'frecuencia' => $fila->frecuencia,
                'cuota_periodica' => $cap->cuotaPeriodica,
                'cuota_mensual_equivalente' => $cap->cuotaMensual,
                'ratio_maximo_cuota_ingreso' => $cap->ratioMaximo,
                'incluir_deudas_en_egresos' => $incluirDeudas,
                'capacidad_pago_mensual' => $cap->capacidadPago,
                'ratio_cuota_ingreso' => $cap->ratioCuotaIngreso,
                'cumple_capacidad' => $cap->cumple,
                'puntaje_total' => $res->puntajeTotal,
                'puntaje_minimo_sugerir_aprobar' => $puntajeMinimo,
                'decision_sugerida' => $res->decision,
                'consulta_buro_id' => null,
                'evaluado_en' => Carbon::now(),
            ]);

            foreach ($res->detalle as $d) {
                ResultadoReglaEvaluacion::create([
                    'evaluacion_crediticia_id' => $evaluacion->id,
                    'regla_evaluacion_id' => $d['regla']->id,
                    'clave' => $d['regla']->clave,
                    'version' => $d['regla']->version,
                    'valor_observado' => $d['observado'] === null ? null : Decimal::de($d['observado'])->toScale(12, RoundingMode::HalfEven),
                    'cumplida' => $d['cumplida'],
                    'puntaje_aplicado' => $d['puntaje'],
                    'decision_sugerida' => $d['cumplida'] ? $d['regla']->decision_sugerida?->value : null,
                ]);
            }

            $this->auditoria->registrar('originacion.solicitud.evaluada', $fila, null, [
                'evaluacion_uuid' => $evaluacion->uuid,
                'numero' => $numero,
                'cumple_capacidad' => $cap->cumple,
                'puntaje_total' => $res->puntajeTotal,
                'decision_sugerida' => $res->decision->value,
            ]);

            return $evaluacion;
        });
    }
}
