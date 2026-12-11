<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\Dictamen;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Originacion\Servicios\ResolutorNivelAprobacion;
use App\Dominios\Personas\Servicios\ConflictosDeInteres;
use App\Dominios\Productos\Servicios\ConsultaConfiguracionProducto;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;

/**
 * en_analisis → dictaminada. El analista (usuario actual) no puede ser capturista, ejecutivo,
 * gestor ni promotor de la solicitud, ni el solicitante. Fija el nivel de aprobación requerido
 * por monto (niveles_autorizacion_producto de la versión de la solicitud).
 */
final class DictaminarSolicitud
{
    public function __construct(
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly ConflictosDeInteres $conflictos,
        private readonly ResolutorNivelAprobacion $niveles,
        private readonly ConsultaConfiguracionProducto $productos,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  Validados: recomendacion, justificacion, monto_propuesto?, plazo_propuesto?, frecuencia_propuesta?, condiciones_propuestas?
     */
    public function ejecutar(SolicitudCredito $s, array $datos, User $analista): Dictamen
    {
        $dictamen = null;
        $this->maquina->ejecutar($s, EstadoSolicitud::Dictaminada, $analista, 'Dictamen: '.(string) $datos['recomendacion'], function (SolicitudCredito $fila) use ($datos, $analista, &$dictamen) {
            if (in_array($analista->id, $fila->participantes(), true)) {
                throw new AuthorizationException('Segregación de funciones: el analista no puede dictaminar una solicitud que capturó o promueve.');
            }
            if ($this->conflictos->usuarioEsTitular($analista, $fila->persona_id)) {
                throw new AuthorizationException('Conflicto de interés: el analista es el solicitante.');
            }

            $evaluacion = $fila->evaluacionVigente();
            if ($evaluacion === null) {
                throw ErrorOriginacion::conflicto('La solicitud no tiene evaluación crediticia.', 'sin_evaluacion');
            }
            if ($datos['recomendacion'] === 'contraproponer' && (empty($datos['monto_propuesto']) || empty($datos['plazo_propuesto']) || empty($datos['frecuencia_propuesta']))) {
                throw ErrorOriginacion::validacion(['monto_propuesto' => ['Una recomendación de contrapropuesta debe indicar monto, plazo y frecuencia propuestos.']]);
            }

            $dictamen = Dictamen::create([
                'solicitud_credito_id' => $fila->id,
                'analista_usuario_id' => $analista->id,
                'evaluacion_crediticia_id' => $evaluacion->id,
                'recomendacion' => $datos['recomendacion'],
                'monto_propuesto' => isset($datos['monto_propuesto']) ? Decimal::desdeEntrada($datos['monto_propuesto']) : null,
                'plazo_propuesto' => $datos['plazo_propuesto'] ?? null,
                'frecuencia_propuesta' => isset($datos['frecuencia_propuesta']) ? Frecuencia::from((string) $datos['frecuencia_propuesta']) : null,
                'condiciones_propuestas' => $datos['condiciones_propuestas'] ?? null,
                'justificacion' => $datos['justificacion'],
                'dictaminado_en' => Carbon::now(),
            ]);

            $nivel = $this->niveles->resolver($this->productos->versionCompleta($fila->version_producto_id), $fila->monto_solicitado);
            $fila->forceFill([
                'analista_usuario_id' => $analista->id,
                'instancia_aprobacion' => $nivel->instancia,
                'aprobaciones_requeridas' => $nivel->aprobacionesRequeridas,
            ])->save();

            return ['dictamen_uuid' => $dictamen->uuid, 'evaluacion_uuid' => $evaluacion->uuid, 'instancia_aprobacion' => $nivel->instancia];
        });

        /** @var Dictamen $dictamen */
        return $dictamen;
    }
}
