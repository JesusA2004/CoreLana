<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Http\Controladores;

use App\Dominios\Reportes\Enums\EstadoSolicitudReporte;
use App\Dominios\Reportes\Modelos\SolicitudReporte;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Descarga por URL firmada temporal (disco local; en S3 la URL prefirmada apunta al almacenamiento).
 * La firma la emite POST .../enlace tras verificar permiso; aquí solo se valida firma y vigencia.
 */
final class DescargasControlador
{
    public function archivo(Request $request, string $solicitud, ContextoEmpresa $contexto): StreamedResponse
    {
        /** @var SolicitudReporte|null $s */
        $s = $contexto->ejecutarComoSistema(fn () => SolicitudReporte::query()->where('uuid', $solicitud)->first());
        abort_if($s === null, 404);

        return $contexto->ejecutarEn($s->empresa_id, function () use ($s, $request) {
            abort_if($s->estado !== EstadoSolicitudReporte::Completado || $s->archivo_ruta === null, 410, 'El reporte ya no está disponible.');
            $disco = Storage::disk($s->disco ?? (string) config('filesystems.default'));
            abort_unless($disco->exists($s->archivo_ruta), 410, 'El reporte ya no está disponible.');
            DB::transaction(fn () => app(Auditoria::class)->registrar('reportes.solicitud.descargar', $s, null, null, ['usuario_id' => $request->integer('usuario')]));

            return $disco->download($s->archivo_ruta, $s->nombre_archivo ?? basename($s->archivo_ruta), [
                'Content-Type' => $s->formato->mime(),
                'Cache-Control' => 'private, no-store',
            ]);
        });
    }
}
