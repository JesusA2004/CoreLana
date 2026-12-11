<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\MomentoVerificacion;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Originacion\Servicios\ResolutorNivelAprobacion;
use App\Dominios\Originacion\Servicios\ValidadorReferenciasSolicitud;
use App\Dominios\Originacion\Servicios\VerificadorSolicitud;
use App\Dominios\Productos\Servicios\ConsultaConfiguracionProducto;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Edición de las condiciones solicitadas, solo en captura o devuelta_a_promotor (el trigger lo
 * garantiza también). Re-verifica rangos de la versión fijada y recalcula el nivel de aprobación.
 */
final class EditarSolicitud
{
    private const CAMPOS = ['monto_solicitado', 'plazo', 'frecuencia', 'periodos_gracia', 'destino', 'destino_detalle', 'fecha_desembolso_estimada', 'fecha_primer_pago_estimada',
        'fuente_fondeo_id', 'grupo_id', 'ruta_id'];

    public function __construct(
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly VerificadorSolicitud $verificador,
        private readonly ResolutorNivelAprobacion $niveles,
        private readonly ConsultaConfiguracionProducto $productos,
        private readonly Auditoria $auditoria,
        private readonly ValidadorReferenciasSolicitud $referencias,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  Validados (monto como cadena; fuente_fondeo_id/grupo_id/ruta_id ya resueltos desde uuid)
     */
    public function ejecutar(SolicitudCredito $s, array $datos, User $usuario): SolicitudCredito
    {
        return DB::transaction(function () use ($s, $datos, $usuario) {
            $fila = $this->maquina->bloquear($s);
            if (! in_array($fila->estado, [EstadoSolicitud::Captura, EstadoSolicitud::DevueltaAPromotor], true)) {
                throw ErrorOriginacion::conflicto('La solicitud solo se edita en captura o devuelta al promotor.', 'estado_no_permite');
            }
            $antes = array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : (is_object($v) ? (string) $v : $v), $fila->only(self::CAMPOS));

            if (array_key_exists('monto', $datos)) {
                $datos['monto_solicitado'] = Decimal::desdeEntrada($datos['monto']);
            }
            if (isset($datos['frecuencia'])) {
                $datos['frecuencia'] = Frecuencia::from((string) $datos['frecuencia']);
            }
            $fila->fill(array_intersect_key($datos, array_flip(self::CAMPOS)));
            $this->referencias->validar($fila);

            $version = $this->productos->versionCompleta($fila->version_producto_id);
            VerificadorSolicitud::exigirSinRechazos($this->verificador->verificar($fila, $version, MomentoVerificacion::Captura, [$usuario]));
            $nivel = $this->niveles->resolver($version, $fila->monto_solicitado);
            $fila->forceFill(['instancia_aprobacion' => $nivel->instancia, 'aprobaciones_requeridas' => $nivel->aprobacionesRequeridas])->save();

            $despues = array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : (is_object($v) ? (string) $v : $v), $fila->only(self::CAMPOS));
            $this->auditoria->registrar('originacion.solicitud.editada', $fila, $antes, $despues);

            return $fila;
        });
    }
}
