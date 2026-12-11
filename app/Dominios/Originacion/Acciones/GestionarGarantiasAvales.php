<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\AvalSolicitud;
use App\Dominios\Originacion\Modelos\Garantia;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Personas\Enums\OperacionBloqueo;
use App\Dominios\Personas\Modelos\Documento;
use App\Dominios\Personas\Modelos\RelacionPersona;
use App\Dominios\Personas\Servicios\VerificadorBloqueos;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Avales (vía relaciones_personas vigentes del titular, tipo aval/obligado_solidario) y
 * garantías. Solo mientras la solicitud no está aprobada ni en estado final. Un aval
 * bloqueado para originación se rechaza al agregarlo.
 */
final class GestionarGarantiasAvales
{
    private const ESTADOS_EDITABLES = [
        EstadoSolicitud::Captura, EstadoSolicitud::EnMesaControl, EstadoSolicitud::EnInvestigacion,
        EstadoSolicitud::EnAnalisis, EstadoSolicitud::Dictaminada, EstadoSolicitud::Contrapropuesta,
        EstadoSolicitud::AceptadaPorCliente,
    ];

    public function __construct(
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly VerificadorBloqueos $bloqueos,
        private readonly Auditoria $auditoria,
    ) {}

    public function agregarAval(SolicitudCredito $s, RelacionPersona $relacion, User $usuario): AvalSolicitud
    {
        return DB::transaction(function () use ($s, $relacion, $usuario) {
            $fila = $this->editable($s);
            if ($relacion->persona_id !== $fila->persona_id || ! $relacion->vigente || ! in_array($relacion->tipo, ['aval', 'obligado_solidario'], true)) {
                throw ErrorOriginacion::validacion(['relacion' => ['La relación debe ser un aval u obligado solidario vigente del solicitante.']]);
            }
            if ($this->bloqueos->verificar($relacion->persona_relacionada_id, OperacionBloqueo::Originacion->value) !== []) {
                throw ErrorOriginacion::validacion(['relacion' => ['El aval tiene un bloqueo vigente para originación.']], 'El aval no puede participar.', 'persona_bloqueada');
            }
            if (AvalSolicitud::query()->where('solicitud_credito_id', $fila->id)->where('persona_id', $relacion->persona_relacionada_id)->where('vigente', true)->exists()) {
                throw ErrorOriginacion::conflicto('La persona ya es aval de la solicitud.', 'aval_duplicado');
            }

            $aval = AvalSolicitud::create([
                'solicitud_credito_id' => $fila->id,
                'persona_id' => $relacion->persona_relacionada_id,
                'relacion_persona_id' => $relacion->id,
                'tipo' => $relacion->tipo,
                'vigente' => true,
                'registrado_por' => $usuario->id,
            ]);
            $this->auditoria->registrar('originacion.aval.agregado', $fila, null, ['aval_uuid' => $aval->uuid, 'tipo' => $aval->tipo]);

            return $aval;
        });
    }

    public function retirarAval(AvalSolicitud $aval, User $usuario): AvalSolicitud
    {
        return DB::transaction(function () use ($aval) {
            /** @var SolicitudCredito $s */
            $s = SolicitudCredito::query()->findOrFail($aval->solicitud_credito_id);
            $fila = $this->editable($s);
            $aval->forceFill(['vigente' => false])->save();
            $this->auditoria->registrar('originacion.aval.retirado', $fila, ['vigente' => true], ['aval_uuid' => $aval->uuid, 'vigente' => false]);

            return $aval;
        });
    }

    /**
     * @param  array{tipo: string, descripcion: string, valor_estimado: string, valor_avaluo?: string|null, moneda?: string|null, propietario_persona_id?: int|null, documentos?: list<int>}  $datos
     */
    public function agregarGarantia(SolicitudCredito $s, array $datos, User $usuario): Garantia
    {
        return DB::transaction(function () use ($s, $datos, $usuario) {
            $fila = $this->editable($s);
            $garantia = Garantia::create([
                'solicitud_credito_id' => $fila->id,
                'tipo' => $datos['tipo'],
                'descripcion' => $datos['descripcion'],
                'valor_estimado' => Decimal::desdeEntrada($datos['valor_estimado']),
                'valor_avaluo' => isset($datos['valor_avaluo']) ? Decimal::desdeEntrada($datos['valor_avaluo']) : null,
                'moneda' => $datos['moneda'] ?? 'MXN',
                'propietario_persona_id' => $datos['propietario_persona_id'] ?? null,
                'vigente' => true,
                'registrado_por' => $usuario->id,
            ]);
            $documentos = $datos['documentos'] ?? [];
            if ($documentos !== []) {
                $validos = Documento::query()->whereIn('id', $documentos)->pluck('id')->all();
                $garantia->documentos()->attach(array_fill_keys($validos, ['empresa_id' => $garantia->empresa_id]));
            }
            $this->auditoria->registrar('originacion.garantia.agregada', $fila, null, [
                'garantia_uuid' => $garantia->uuid, 'tipo' => $garantia->tipo, 'valor_estimado' => (string) $garantia->valor_estimado,
            ]);

            return $garantia;
        });
    }

    public function retirarGarantia(Garantia $garantia, User $usuario): Garantia
    {
        return DB::transaction(function () use ($garantia) {
            /** @var SolicitudCredito $s */
            $s = SolicitudCredito::query()->findOrFail($garantia->solicitud_credito_id);
            $fila = $this->editable($s);
            $garantia->forceFill(['vigente' => false])->save();
            $this->auditoria->registrar('originacion.garantia.retirada', $fila, ['vigente' => true], ['garantia_uuid' => $garantia->uuid, 'vigente' => false]);

            return $garantia;
        });
    }

    private function editable(SolicitudCredito $s): SolicitudCredito
    {
        $fila = $this->maquina->bloquear($s);
        if (! in_array($fila->estado, self::ESTADOS_EDITABLES, true)) {
            throw ErrorOriginacion::conflicto("No se modifican avales ni garantías con la solicitud en {$fila->estado->value}.", 'estado_no_permite');
        }

        return $fila;
    }
}
