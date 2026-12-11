<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\EvidenciaVisita;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Modelos\VisitaInvestigacion;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Personas\Modelos\Domicilio;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Visitas de investigación (solo con la solicitud en investigación).
 *
 * registrarResultado(): guarda resultado, geolocalización (geography Point 4326, coordenadas como
 * cadena, nunca interpoladas en SQL) con precisión y origen, metadatos de evidencias y la
 * distancia PostGIS (ST_Distance sobre geography = metros) al domicilio declarado.
 */
final class GestionarVisitas
{
    public function __construct(
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly Auditoria $auditoria,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @param  array{tipo: string, programada_para: string, investigador_usuario_id: int, domicilio_id?: int|null}  $datos
     */
    public function programar(SolicitudCredito $s, array $datos, User $usuario): VisitaInvestigacion
    {
        return DB::transaction(function () use ($s, $datos, $usuario) {
            $fila = $this->exigirInvestigacion($s);
            if (! empty($datos['domicilio_id'])) {
                $domicilio = Domicilio::query()->findOrFail((int) $datos['domicilio_id']);
                if ($domicilio->persona_id !== $fila->persona_id) {
                    throw ErrorOriginacion::validacion(['domicilio' => ['El domicilio no pertenece al solicitante.']]);
                }
            }

            $visita = VisitaInvestigacion::create([
                'solicitud_credito_id' => $fila->id,
                'tipo' => $datos['tipo'],
                'estado' => 'programada',
                'programada_para' => $datos['programada_para'],
                'investigador_usuario_id' => $datos['investigador_usuario_id'],
                'domicilio_id' => $datos['domicilio_id'] ?? null,
                'programada_por' => $usuario->id,
            ]);
            $this->auditoria->registrar('originacion.visita.programada', $visita, null, ['solicitud_uuid' => $fila->uuid, 'tipo' => $visita->tipo]);

            return $visita;
        });
    }

    /**
     * @param  array<string, mixed>  $datos  resultado, realizada_en?, observaciones?, latitud?, longitud?, precision_metros?, origen_ubicacion?, evidencias?
     */
    public function registrarResultado(VisitaInvestigacion $visita, array $datos, User $usuario): VisitaInvestigacion
    {
        return DB::transaction(function () use ($visita, $datos, $usuario) {
            /** @var SolicitudCredito $s */
            $s = SolicitudCredito::query()->findOrFail($visita->solicitud_credito_id);
            $this->exigirInvestigacion($s);

            /** @var VisitaInvestigacion $fila */
            $fila = VisitaInvestigacion::query()->whereKey($visita->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado !== 'programada') {
                throw ErrorOriginacion::conflicto("La visita ya está {$fila->estado}.", 'visita_cerrada');
            }

            $tieneUbicacion = isset($datos['latitud'], $datos['longitud']);
            $fila->forceFill([
                'estado' => 'realizada',
                'resultado' => $datos['resultado'],
                'realizada_en' => isset($datos['realizada_en']) ? Carbon::parse((string) $datos['realizada_en']) : Carbon::now(),
                'observaciones' => $datos['observaciones'] ?? null,
                'precision_metros' => $tieneUbicacion ? ($datos['precision_metros'] ?? null) : null,
                'origen_ubicacion' => $tieneUbicacion ? ($datos['origen_ubicacion'] ?? null) : null,
            ])->save();

            if ($tieneUbicacion) {
                DB::update(
                    'UPDATE visitas_investigacion v
                        SET ubicacion = ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326)::geography,
                            distancia_domicilio_metros = (
                                SELECT round(ST_Distance(ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326)::geography, d.ubicacion)::numeric, 2)
                                  FROM domicilios d WHERE d.id = v.domicilio_id AND d.empresa_id = v.empresa_id AND d.ubicacion IS NOT NULL)
                      WHERE v.id = ?',
                    [$datos['longitud'], $datos['latitud'], $datos['longitud'], $datos['latitud'], $fila->id]
                );
                $fila->refresh();
            }

            $prefijo = 'empresas/'.Empresa::query()->whereKey($this->contexto->idRequerido())->value('uuid').'/';
            foreach ((array) ($datos['evidencias'] ?? []) as $e) {
                if (! str_starts_with((string) $e['ruta'], $prefijo)) {
                    throw ErrorOriginacion::validacion(['evidencias' => ['La ruta de la evidencia debe estar bajo la carpeta de la empresa.']]);
                }
                EvidenciaVisita::create([
                    'visita_investigacion_id' => $fila->id,
                    'tipo' => $e['tipo'],
                    'disco' => $e['disco'] ?? (string) config('documentos.disco', 'local'),
                    'ruta' => $e['ruta'],
                    'mime' => $e['mime'],
                    'tamano_bytes' => (int) $e['tamano_bytes'],
                    'hash_sha256' => strtolower((string) $e['hash_sha256']),
                    'capturada_en' => $e['capturada_en'] ?? Carbon::now(),
                    'descripcion' => $e['descripcion'] ?? null,
                ]);
            }

            $this->auditoria->registrar('originacion.visita.realizada', $fila, ['estado' => 'programada'], [
                'estado' => 'realizada', 'resultado' => $fila->resultado,
                'distancia_domicilio_metros' => $fila->distancia_domicilio_metros === null ? null : (string) $fila->distancia_domicilio_metros,
            ], ['registrada_por' => $usuario->id]);

            return $fila;
        });
    }

    public function cancelar(VisitaInvestigacion $visita, User $usuario, string $motivo): VisitaInvestigacion
    {
        return DB::transaction(function () use ($visita, $usuario, $motivo) {
            /** @var VisitaInvestigacion $fila */
            $fila = VisitaInvestigacion::query()->whereKey($visita->id)->lockForUpdate()->firstOrFail();
            if ($fila->estado !== 'programada') {
                throw ErrorOriginacion::conflicto("La visita ya está {$fila->estado}.", 'visita_cerrada');
            }
            $fila->forceFill(['estado' => 'cancelada', 'observaciones' => $motivo])->save();
            $this->auditoria->registrar('originacion.visita.cancelada', $fila, ['estado' => 'programada'], ['estado' => 'cancelada', 'motivo' => $motivo], ['usuario_id' => $usuario->id]);

            return $fila;
        });
    }

    private function exigirInvestigacion(SolicitudCredito $s): SolicitudCredito
    {
        $fila = $this->maquina->bloquear($s);
        if ($fila->estado !== EstadoSolicitud::EnInvestigacion) {
            throw ErrorOriginacion::conflicto('Las visitas solo se gestionan con la solicitud en investigación.', 'estado_no_permite');
        }

        return $fila;
    }
}
