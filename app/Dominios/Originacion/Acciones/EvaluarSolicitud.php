<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\DecisionSugerida;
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
use App\Dominios\Personas\Modelos\Consentimiento;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Productos\Servicios\ConsultaConfiguracionProducto;
use App\Dominios\Riesgos\Contratos\EvaluacionRiesgoCredito;
use App\Dominios\Riesgos\Datos\MotivoRiesgo;
use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use App\Dominios\Riesgos\Modelos\ConsultaBuro;
use App\Dominios\Riesgos\Servicios\ParametrosRiesgos;
use App\Dominios\Riesgos\Servicios\ServicioConsultasBuro;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Evaluación crediticia (solicitud en evaluación; repetible: cada corrida crea la evaluación N+1).
 *
 * 0. (Opcional) Consulta a buró ANTES de abrir la transacción (ADR 0006 / CLAUDE.md: nunca llamar a
 *    un proveedor externo con filas de solicitud bloqueadas). Usa ServicioConsultasBuro (Riesgos), que
 *    exige consentimiento consulta_buro válido, vigente y PREVIO (falla cerrado), respeta la ventana de
 *    reutilización y el límite diario. Si el proveedor falla la consulta queda 'fallida' y la evaluación
 *    sigue con la última consulta válida (o sin ella: dato faltante ⇒ la política decide).
 * 1. Simula con la versión de producto de la solicitud (Motor) → cuota periódica máxima.
 * 2. Capacidad de pago con la fórmula de EvaluadorCapacidadPago y parametros_evaluacion.
 * 3. Pre-scoring con las reglas activas (se guarda clave + versión de cada regla) → decision_reglas.
 * 4. Motor de políticas de Riesgos (EvaluacionRiesgoCredito) con las variables de la solicitud; las de
 *    buró y listas de control las obtiene Riesgos. Sin política publicada falla cerrado (409
 *    riesgos.sin_politica_publicada). Se guardan evaluación de riesgo, política (clave/versión),
 *    resultado, motivos explicados, score y consulta usada.
 * 5. Persiste una evaluación inmutable con decision_sugerida = la más severa de 3 y 4. No cambia el
 *    estado: la sugerencia nunca aprueba ni rechaza (decisión humana en dictamen/aprobación). Bloqueos
 *    de persona y listas de control (bloqueo PLD) siguen siendo controles duros en captura, aprobación y
 *    lista para desembolso (VerificadorSolicitud), independientes de esta sugerencia.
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
        private readonly EvaluacionRiesgoCredito $riesgos,
        private readonly ServicioConsultasBuro $buro,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @param  bool  $consultarBuro  Consultar buró antes de evaluar (requiere consentimiento previo)
     * @param  int|null  $consentimientoId  Consentimiento consulta_buro; NULL = el más reciente ya otorgado y no revocado de la persona
     */
    public function ejecutar(SolicitudCredito $s, User $usuario, bool $consultarBuro = false, ?int $consentimientoId = null, TipoConsultaBuro $tipoConsulta = TipoConsultaBuro::InformeCompleto): EvaluacionCrediticia
    {
        $consultaSolicitada = $consultarBuro ? $this->consultarBuro($s, $usuario, $consentimientoId, $tipoConsulta) : null;

        return DB::transaction(function () use ($s, $usuario, $consultaSolicitada) {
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

            // Motor de políticas de Riesgos (sin llamadas externas: lee la última consulta válida).
            $endeudamiento = $cap->ingresoTotal->isPositive()
                ? $estudio->pagos_deudas_mensuales->plus($cap->cuotaMensual)->dividedBy($cap->ingresoTotal, 12, RoundingMode::HalfEven)
                : null;
            $riesgo = $this->riesgos->evaluar($fila->persona_id, $fila->producto_crediticio_id, [
                'ratio_cuota_ingreso' => $cap->ratioCuotaIngreso,
                'endeudamiento' => $endeudamiento,
                'edad' => $entero($datos->edad),
                'antiguedad_negocio_meses' => $entero($estudio->antiguedad_negocio_meses),
                'anios_residencia' => $entero($estudio->anios_residencia),
                'monto_solicitado' => $fila->monto_solicitado,
                'ciclo_cliente' => $entero($datos->ciclo),
            ], $fila->id, $usuario->id);
            $resultadoRiesgo = DecisionSugerida::from($riesgo->resultado->value);
            $score = $riesgo->variables['score'] ?? null;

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
                'decision_reglas' => $res->decision,
                'decision_sugerida' => $res->decision->peor($resultadoRiesgo),
                'evaluacion_riesgo_id' => $riesgo->evaluacionId,
                'politica_riesgo_id' => $riesgo->politicaId,
                'politica_riesgo_clave' => $riesgo->politicaClave,
                'politica_riesgo_version' => $riesgo->politicaVersion,
                'resultado_riesgo' => $resultadoRiesgo,
                'motivos_riesgo' => array_map(fn (MotivoRiesgo $m) => $m->aArreglo(), $riesgo->motivos),
                'score_buro' => $score === null ? null : (int) $score,
                'consulta_buro_id' => $riesgo->consultaBuroId,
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
                'decision_reglas' => $res->decision->value,
                'resultado_riesgo' => $resultadoRiesgo->value,
                'politica_riesgo' => $riesgo->politicaClave.' v'.$riesgo->politicaVersion,
                'motivos_riesgo' => array_map(fn (MotivoRiesgo $m) => $m->clave, $riesgo->motivos),
                'decision_sugerida' => $evaluacion->decision_sugerida->value,
                'consulta_buro_solicitada' => $consultaSolicitada?->uuid,
            ]);

            return $evaluacion;
        });
    }

    /**
     * Fase previa FUERA de transacción: valida (sin bloquear) que la solicitud sea evaluable para no
     * gastar una consulta en vano y consulta buró con el consentimiento previo de la persona.
     */
    private function consultarBuro(SolicitudCredito $s, User $usuario, ?int $consentimientoId, TipoConsultaBuro $tipo): ConsultaBuro
    {
        if (DB::transactionLevel() > ParametrosRiesgos::nivelTransaccionBase()) {
            throw new LogicException('La consulta a buró de la evaluación no puede ejecutarse dentro de una transacción (ADR 0006).');
        }
        /** @var SolicitudCredito $actual */
        $actual = SolicitudCredito::query()->whereKey($s->id)->firstOrFail();
        if ($actual->estado !== EstadoSolicitud::EnAnalisis) {
            throw ErrorOriginacion::conflicto('Solo se evalúan solicitudes en evaluación.', 'estado_no_permite');
        }
        if (! EstudioSocioeconomico::query()->where('solicitud_credito_id', $actual->id)->exists()) {
            throw ErrorOriginacion::conflicto('Registre el estudio socioeconómico antes de evaluar.', 'sin_estudio');
        }

        $consentimientoId ??= Consentimiento::query()->where('persona_id', $actual->persona_id)->where('tipo', 'consulta_buro')
            ->whereNull('revocado_en')->where('otorgado_en', '<=', Carbon::now())->orderByDesc('otorgado_en')->orderByDesc('id')->value('id');
        if ($consentimientoId === null) {
            throw ErrorOriginacion::conflicto('La persona no tiene consentimiento previo para consultar buró.', 'sin_consentimiento_buro');
        }

        /** @var Persona $persona */
        $persona = Persona::query()->whereKey($actual->persona_id)->firstOrFail();

        return $this->buro->consultar($persona, (int) $consentimientoId, $tipo, $usuario, $actual->id)->consulta;
    }
}
