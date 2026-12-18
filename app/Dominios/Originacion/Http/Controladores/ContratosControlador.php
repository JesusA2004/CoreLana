<?php

namespace App\Dominios\Originacion\Http\Controladores;

use App\Dominios\Originacion\Enums\EstadoContrato;
use App\Dominios\Originacion\Http\Recursos\ContratoRecurso;
use App\Dominios\Originacion\Modelos\Contrato;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Permisos;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Documentos\AlmacenDocumentos;
use App\Nucleo\Documentos\DocumentoGenerado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ContratosControlador extends ControladorOriginacion
{
    /**
     * Búsqueda por número de contrato: exacto (?numero_contrato=ORI26S0001) o por prefijo
     * (?numero_contrato=ORI26S&prefijo=1). Usa el índice trigram.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $usuario = $this->autorizarConsulta($request, Permisos::SOLICITUD_VER);
        $v = $request->validate([
            'numero_contrato' => ['sometimes', 'string', 'max:20', 'regex:/^[A-Za-z0-9]+$/'],
            'prefijo' => ['sometimes', 'boolean'],
            'estado' => ['sometimes', Rule::enum(EstadoContrato::class)],
        ]);
        $numero = isset($v['numero_contrato']) ? mb_strtoupper($v['numero_contrato']) : null;

        $q = Contrato::query()
            ->when($numero !== null && ! ($v['prefijo'] ?? false), fn ($q) => $q->where('numero_contrato', $numero))
            ->when($numero !== null && ($v['prefijo'] ?? false), fn ($q) => $q->where('numero_contrato', 'like', $numero.'%'))
            ->when(isset($v['estado']), fn ($q) => $q->where('estado', $v['estado']))
            ->orderByDesc('id');
        // Solo contratos de solicitudes de las sucursales/nodos donde el usuario tiene el permiso.
        $solicitudes = SolicitudCredito::query()->select('solicitudes_credito.id');
        $this->filtrarPorAlcance($solicitudes, $usuario, Permisos::SOLICITUD_VER, 'solicitudes_credito.sucursal_id', 'solicitudes_credito.nodo_id');
        $q->whereIn('solicitud_credito_id', $solicitudes);

        return ContratoRecurso::collection($q->cursorPaginate($this->porPagina($request)));
    }

    public function show(Request $request, Contrato $contrato): ContratoRecurso
    {
        /** @var SolicitudCredito $s */
        $s = SolicitudCredito::query()->findOrFail($contrato->solicitud_credito_id);
        $this->autorizarSolicitud($request, Permisos::SOLICITUD_VER, $s);

        return new ContratoRecurso($contrato);
    }

    /**
     * URL temporal firmada del PDF (no se sirven bytes por la API). Verifica la integridad
     * (SHA-256) antes de entregar la URL y audita la descarga.
     */
    public function descargar(Request $request, Contrato $contrato, AlmacenDocumentos $almacen, Auditoria $auditoria): JsonResponse
    {
        /** @var SolicitudCredito $s */
        $s = SolicitudCredito::query()->findOrFail($contrato->solicitud_credito_id);
        $this->autorizarSolicitud($request, Permisos::CONTRATO_DESCARGAR, $s);

        /** @var DocumentoGenerado $documento */
        $documento = DocumentoGenerado::query()->findOrFail($contrato->documento_generado_id);
        if (! $almacen->verificarIntegridad($documento)) {
            throw new HttpException(409, 'El archivo del contrato no coincide con su huella registrada.');
        }

        $expira = Carbon::now()->addMinutes(max(1, (int) config('documentos.minutos_url_temporal', 5)));
        $url = Storage::disk($contrato->disco)->temporaryUrl($contrato->ruta, $expira);
        DB::transaction(fn () => $auditoria->registrar('originacion.contrato.descargado', $contrato, null, null, ['numero_contrato' => $contrato->numero_contrato]));

        return response()->json(['data' => ['url' => $url, 'expira_en' => $expira->toIso8601String(), 'hash_sha256' => $contrato->hash_sha256]]);
    }
}
