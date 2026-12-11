<?php

namespace App\Dominios\Originacion\Http\Recursos;

use App\Dominios\Originacion\Modelos\AvalSolicitud;
use App\Dominios\Originacion\Modelos\Contrapropuesta;
use App\Dominios\Originacion\Modelos\EtiquetaSolicitud;
use App\Dominios\Originacion\Modelos\EvaluacionCrediticia;
use App\Dominios\Originacion\Modelos\Garantia;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Modelos\VisitaInvestigacion;
use App\Dominios\Originacion\Servicios\RegistroCondicionesAprobadas;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Solicitud de crédito. Solo uuid públicos (usuarios, fuente de fondeo, grupo, ruta): nunca ids internos.
 *
 * @mixin SolicitudCredito
 */
final class SolicitudRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'folio' => $this->folio,
            'estado' => $this->estado->value,
            'estado_cambiado_en' => $this->estado_cambiado_en->toIso8601String(),
            'subestatus' => $this->subestatus,
            'etiquetas' => $this->whenLoaded('etiquetas', fn () => $this->etiquetas->map(fn (EtiquetaSolicitud $e) => $e->etiqueta)->sort()->values()->all()),
            'cliente' => $this->whenLoaded('cliente', fn () => ['uuid' => $this->cliente->uuid, 'numero_cliente' => $this->cliente->numero_cliente]),
            'solicitante' => $this->whenLoaded('persona', fn () => ['uuid' => $this->persona->uuid, 'nombre' => $this->persona->nombre_completo]),
            'producto' => $this->whenLoaded('producto', fn () => ['uuid' => $this->producto->uuid, 'clave' => $this->producto->clave, 'nombre' => $this->producto->nombre]),
            'version_producto' => $this->whenLoaded('versionProducto', fn () => ['uuid' => $this->versionProducto->uuid, 'numero_version' => $this->versionProducto->numero_version]),
            'sucursal' => $this->whenLoaded('sucursal', fn () => ['uuid' => $this->sucursal->uuid, 'nombre' => $this->sucursal->nombre]),
            'nodo' => $this->whenLoaded('nodo', fn () => $this->nodo === null ? null : ['uuid' => $this->nodo->uuid, 'nombre' => $this->nodo->nombre]),
            'ejecutivo' => Presentador::uuidUsuario($this->ejecutivo_usuario_id),
            'gestor' => Presentador::uuidUsuario($this->gestor_usuario_id),
            'analista' => Presentador::uuidUsuario($this->analista_usuario_id),
            'capturado_por' => Presentador::uuidUsuario($this->capturado_por),
            'promotor' => Presentador::uuidUsuario($this->promotor_usuario_id),
            'coordinador' => Presentador::uuidUsuario($this->coordinador_usuario_id),
            'origen_credito' => $this->origen_credito,
            'fuente_fondeo_uuid' => Presentador::uuidDe('fuentes_fondeo', $this->fuente_fondeo_id),
            'grupo_uuid' => Presentador::uuidDe('grupos_solidarios', $this->grupo_id),
            'ruta_uuid' => Presentador::uuidDe('rutas', $this->ruta_id),
            'medio_divulgacion' => $this->medio_divulgacion,
            'monto_solicitado' => (string) $this->monto_solicitado,
            'plazo' => $this->plazo,
            'frecuencia' => $this->frecuencia->value,
            'periodos_gracia' => $this->periodos_gracia,
            'destino' => $this->destino,
            'destino_detalle' => $this->destino_detalle,
            'canal' => $this->canal,
            'fecha_solicitud' => $this->fecha_solicitud->format('Y-m-d'),
            'fecha_desembolso_estimada' => $this->fecha_desembolso_estimada->format('Y-m-d'),
            'fecha_primer_pago_estimada' => $this->fecha_primer_pago_estimada?->format('Y-m-d'),
            'instancia_aprobacion' => $this->instancia_aprobacion,
            'aprobaciones_requeridas' => $this->aprobaciones_requeridas,
            'ronda_aprobacion' => $this->ronda_aprobacion,
            'avales' => $this->whenLoaded('avales', fn () => $this->avales->map(fn (AvalSolicitud $a) => Presentador::aval($a))->values()->all()),
            'garantias' => $this->whenLoaded('garantias', fn () => $this->garantias->map(fn (Garantia $g) => Presentador::garantia($g))->values()->all()),
            'estudio_socioeconomico' => $this->whenLoaded('estudio', fn () => $this->estudio === null ? null : Presentador::estudio($this->estudio)),
            'visitas' => $this->whenLoaded('visitas', fn () => $this->visitas->map(fn (VisitaInvestigacion $v) => Presentador::visita($v))->values()->all()),
            'evaluaciones' => $this->whenLoaded('evaluaciones', fn () => $this->evaluaciones->map(fn (EvaluacionCrediticia $e) => Presentador::evaluacion($e))->values()->all()),
            'dictamen' => $this->whenLoaded('dictamen', fn () => $this->dictamen === null ? null : Presentador::dictamen($this->dictamen)),
            'contrapropuestas' => $this->whenLoaded('contrapropuestas', fn () => $this->contrapropuestas->map(fn (Contrapropuesta $c) => Presentador::contrapropuesta($c))->values()->all()),
            'condiciones_aprobadas' => $this->whenLoaded('condicionesAprobadas', fn () => $this->condicionesAprobadas === null ? null : RegistroCondicionesAprobadas::aArreglo($this->condicionesAprobadas, false)),
            'contrato' => $this->whenLoaded('contratos', function () {
                $c = $this->contratoVigente();

                return $c === null ? null : (new ContratoRecurso($c))->resolve();
            }),
            'creado_en' => $this->created_at?->toIso8601String(),
            'actualizado_en' => $this->updated_at?->toIso8601String(),
        ];
    }
}
