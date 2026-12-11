<?php

namespace App\Dominios\Personas\Http\Controladores;

use App\Dominios\Personas\Enums\TipoDocumento;
use App\Dominios\Personas\Http\Recursos\DatoPersonaRecurso;
use App\Dominios\Personas\Modelos\Documento;
use App\Dominios\Personas\Modelos\Persona;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Documentos de la persona: solo metadatos en BD; el archivo vive en el disco configurado
 * (S3 compatible en producción) bajo empresas/{empresa_uuid}/personas/{persona_uuid}/documentos/.
 * La descarga es siempre por URL temporal firmada y auditada.
 */
final class DocumentosControlador extends Controller
{
    use AutorizaPersonas;

    public function index(Request $request, Persona $persona): AnonymousResourceCollection
    {
        $this->autorizar($request, 'personas.documento.ver');

        return DatoPersonaRecurso::collection(Documento::query()->where('persona_id', $persona->id)->orderByDesc('uuid')->cursorPaginate(50));
    }

    public function store(Request $request, Persona $persona, Auditoria $auditoria, ContextoEmpresa $contexto): JsonResponse
    {
        $this->autorizar($request, 'personas.documento.subir');
        $datos = $request->validate([
            'tipo' => ['required', Rule::enum(TipoDocumento::class)],
            'archivo' => ['required', 'file', 'mimes:'.implode(',', (array) config('personas.documentos.mimes')), 'max:'.(int) config('personas.documentos.max_kb')],
            'vigente_hasta' => ['nullable', 'date'],
        ]);
        /** @var UploadedFile $archivo */
        $archivo = $datos['archivo'];

        $disco = (string) config('personas.documentos.disco');
        $empresaUuid = DB::table('empresas')->where('id', $contexto->idRequerido())->value('uuid');
        $uuid = (string) Str::uuid7();
        $extension = strtolower($archivo->guessExtension() ?? $archivo->getClientOriginalExtension());
        $directorio = "empresas/{$empresaUuid}/personas/{$persona->uuid}/documentos";
        $hash = (string) hash_file('sha256', $archivo->getRealPath());

        $ruta = Storage::disk($disco)->putFileAs($directorio, $archivo, "{$uuid}.{$extension}");
        abort_if($ruta === false, 503, 'No fue posible almacenar el documento.');

        try {
            $documento = DB::transaction(function () use ($persona, $datos, $archivo, $disco, $ruta, $uuid, $hash, $request, $auditoria) {
                // uuid fijado de antemano: coincide con el nombre del archivo en el disco.
                $documento = new Documento;
                $documento->forceFill(['uuid' => $uuid]);
                $documento->fill([
                    'persona_id' => $persona->id,
                    'tipo' => $datos['tipo'],
                    'disco' => $disco,
                    'ruta' => $ruta,
                    'nombre_original' => mb_substr($archivo->getClientOriginalName(), 0, 255),
                    'mime' => (string) $archivo->getMimeType(),
                    'tamano_bytes' => (int) $archivo->getSize(),
                    'hash_sha256' => $hash,
                    'estado' => 'pendiente',
                    'vigente_hasta' => $datos['vigente_hasta'] ?? null,
                    'subido_por' => $this->usuario($request)->id,
                ])->save();
                $auditoria->registrar('personas.documento.subido', $documento, null, ['persona_uuid' => $persona->uuid, 'tipo' => $datos['tipo'], 'hash_sha256' => $hash]);

                return $documento;
            });
        } catch (\Throwable $e) {
            Storage::disk($disco)->delete($ruta); // sin archivos huérfanos si falla la BD

            throw $e;
        }

        return (new DatoPersonaRecurso($documento))->response()->setStatusCode(201);
    }

    public function descargar(Request $request, Documento $documento, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, 'personas.documento.ver');
        $minutos = (int) config('personas.documentos.minutos_url_temporal', 10);
        $expira = Carbon::now()->addMinutes($minutos);

        $url = Storage::disk($documento->disco)->temporaryUrl($documento->ruta, $expira);
        DB::transaction(fn () => $auditoria->registrar('personas.documento.descargado', $documento));

        return response()->json(['data' => ['url' => $url, 'expira_en' => $expira->toIso8601String()]])
            ->header('Cache-Control', 'no-store');
    }

    public function validar(Request $request, Documento $documento, Auditoria $auditoria): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.documento.validar');
        $datos = $request->validate([
            'resultado' => ['required', Rule::in(['validado', 'rechazado'])],
            'motivo_rechazo' => ['required_if:resultado,rechazado', 'nullable', 'string', 'max:300'],
        ]);
        abort_if($documento->subido_por === $this->usuario($request)->id, 403, 'No puede validar un documento que usted subió.');

        DB::transaction(function () use ($documento, $datos, $request, $auditoria) {
            $antes = $documento->estado;
            $documento->forceFill([
                'estado' => $datos['resultado'],
                'validado_en' => Carbon::now(),
                'validado_por' => $this->usuario($request)->id,
                'motivo_rechazo' => $datos['motivo_rechazo'] ?? null,
            ])->save();
            $auditoria->registrar('personas.documento.'.$datos['resultado'], $documento, ['estado' => $antes], ['estado' => $datos['resultado']]);
        });

        return new DatoPersonaRecurso($documento);
    }
}
