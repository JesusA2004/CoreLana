<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\EtiquetaSolicitud;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Etiquetas libres y subestatus (código de catálogo libre, paralelo a la máquina de estados).
 * Se permiten en cualquier estado no final; no alteran el flujo.
 */
final class GestionarEtiquetas
{
    public function __construct(private readonly MaquinaEstadosSolicitud $maquina, private readonly Auditoria $auditoria) {}

    /**
     * @param  list<string>  $agregar
     * @param  list<string>  $quitar
     * @return list<string>
     */
    public function etiquetar(SolicitudCredito $s, array $agregar, array $quitar, User $usuario): array
    {
        return DB::transaction(function () use ($s, $agregar, $quitar, $usuario) {
            $fila = $this->abierta($s);
            $actuales = EtiquetaSolicitud::query()->where('solicitud_credito_id', $fila->id)->pluck('etiqueta')->all();

            EtiquetaSolicitud::query()->where('solicitud_credito_id', $fila->id)->whereIn('etiqueta', $quitar)->delete();
            foreach (array_diff(array_unique($agregar), $actuales, $quitar) as $etiqueta) {
                EtiquetaSolicitud::create(['solicitud_credito_id' => $fila->id, 'etiqueta' => $etiqueta, 'creado_por' => $usuario->id]);
            }

            $nuevas = EtiquetaSolicitud::query()->where('solicitud_credito_id', $fila->id)->orderBy('etiqueta')->pluck('etiqueta')->values()->all();
            sort($actuales);
            $this->auditoria->registrar('originacion.solicitud.etiquetada', $fila, ['etiquetas' => $actuales], ['etiquetas' => $nuevas]);

            /** @var list<string> $nuevas */
            return $nuevas;
        });
    }

    public function cambiarSubestatus(SolicitudCredito $s, ?string $subestatus, User $usuario): SolicitudCredito
    {
        return DB::transaction(function () use ($s, $subestatus) {
            $fila = $this->abierta($s);
            $antes = $fila->subestatus;
            $fila->forceFill(['subestatus' => $subestatus])->save();
            $this->auditoria->registrar('originacion.solicitud.subestatus', $fila, ['subestatus' => $antes], ['subestatus' => $subestatus]);

            return $fila;
        });
    }

    private function abierta(SolicitudCredito $s): SolicitudCredito
    {
        $fila = $this->maquina->bloquear($s);
        if ($fila->estado->esFinal()) {
            throw ErrorOriginacion::conflicto('La solicitud está cerrada.', 'estado_no_permite');
        }

        return $fila;
    }
}
