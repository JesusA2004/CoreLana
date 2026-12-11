<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\EstudioSocioeconomico;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Alta/actualización del estudio socioeconómico (en investigación o evaluación). Las
 * evaluaciones guardan copia de los totales, así que actualizarlo no altera evaluaciones previas.
 */
final class RegistrarEstudioSocioeconomico
{
    public function __construct(private readonly MaquinaEstadosSolicitud $maquina, private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos
     */
    public function ejecutar(SolicitudCredito $s, array $datos, User $usuario): EstudioSocioeconomico
    {
        return DB::transaction(function () use ($s, $datos, $usuario) {
            $fila = $this->maquina->bloquear($s);
            if (! in_array($fila->estado, [EstadoSolicitud::EnInvestigacion, EstadoSolicitud::EnAnalisis], true)) {
                throw ErrorOriginacion::conflicto('El estudio socioeconómico se registra en investigación o evaluación.', 'estado_no_permite');
            }

            $valores = array_intersect_key($datos, array_flip(EstudioSocioeconomico::CAMPOS));
            foreach (EstudioSocioeconomico::MONTOS as $m) {
                if (array_key_exists($m, $valores)) {
                    $valores[$m] = Decimal::desdeEntrada($valores[$m]);
                }
            }

            $estudio = EstudioSocioeconomico::query()->where('solicitud_credito_id', $fila->id)->first();
            $antes = $estudio?->only(EstudioSocioeconomico::MONTOS);
            $estudio ??= new EstudioSocioeconomico(['solicitud_credito_id' => $fila->id]);
            $estudio->fill($valores + ['registrado_por' => $usuario->id])->save();

            $this->auditoria->registrar('originacion.estudio.registrado', $estudio,
                $antes === null ? null : array_map(fn ($v) => (string) $v, $antes),
                array_map(fn ($v) => (string) $v, $estudio->only(EstudioSocioeconomico::MONTOS)));

            return $estudio;
        });
    }
}
