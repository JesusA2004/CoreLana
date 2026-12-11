<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Http\Controladores;

use App\Dominios\Impresion\Acciones\EliminarRecursoTicket;
use App\Dominios\Impresion\Acciones\SubirRecursoTicket;
use App\Dominios\Impresion\Enums\TipoRecurso;
use App\Dominios\Impresion\Http\Recursos\RecursoArchivoTicket;
use App\Dominios\Impresion\Modelos\RecursoTicket;
use App\Dominios\Impresion\Servicios\RasterizadorImagen;
use App\Dominios\Impresion\Servicios\RecursosRaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

final class RecursosTicketControlador extends ControladorImpresion
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, 'impresion.plantilla.ver');
        $request->validate([
            'tipo' => ['nullable', Rule::enum(TipoRecurso::class)],
            'incluir_eliminados' => ['nullable', 'boolean'],
        ]);

        $consulta = RecursoTicket::query()
            ->when($request->filled('tipo'), fn ($q) => $q->where('tipo', $request->string('tipo')->value()))
            ->when(! $request->boolean('incluir_eliminados'), fn ($q) => $q->whereNull('eliminado_en'))
            ->orderByDesc('id');

        return RecursoArchivoTicket::collection($consulta->cursorPaginate(50));
    }

    /** Metadatos + raster PBM en base64 (para la vista previa del estudio). */
    public function show(Request $request, string $recurso, RecursosRaster $raster): JsonResponse
    {
        $this->autorizar($request, 'impresion.vista_previa.ver');
        $modelo = $this->buscar(RecursoTicket::class, $recurso);

        return response()->json(['data' => [
            ...(new RecursoArchivoTicket($modelo))->toArray($request),
            'pbm_base64' => $raster->cargar([$modelo->uuid])[$modelo->uuid]['pbm_base64'],
        ]]);
    }

    public function store(Request $request, SubirRecursoTicket $accion): JsonResponse
    {
        $usuario = $this->autorizar($request, 'impresion.recurso.subir');
        $datos = $request->validate([
            'archivo' => ['required', 'file', 'max:'.intdiv(RasterizadorImagen::MAX_BYTES, 1024), 'mimetypes:'.implode(',', RasterizadorImagen::MIMES)],
            'nombre' => ['required', 'string', 'max:120'],
            'tipo' => ['required', Rule::enum(TipoRecurso::class)],
            'ancho_papel' => ['required', 'integer', 'in:58,80'],
            'ancho_px' => ['nullable', 'integer', 'min:8', 'max:576'],
            'intensidad' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        /** @var UploadedFile $archivo */
        $archivo = $datos['archivo'];
        $tipo = TipoRecurso::from((string) $datos['tipo']);

        $recurso = $this->ejecutar(fn () => $accion->ejecutar(
            (string) $archivo->get(),
            (string) $datos['nombre'],
            $tipo,
            (int) $datos['ancho_papel'],
            isset($datos['ancho_px']) ? (int) $datos['ancho_px'] : null,
            isset($datos['intensidad']) ? (int) $datos['intensidad'] : ($tipo === TipoRecurso::Fondo ? 20 : 100),
            $usuario->id,
        ));

        return (new RecursoArchivoTicket($recurso))->response()->setStatusCode(201);
    }

    public function destroy(Request $request, string $recurso, EliminarRecursoTicket $accion): RecursoArchivoTicket
    {
        $usuario = $this->autorizar($request, 'impresion.recurso.eliminar');
        $modelo = $this->buscar(RecursoTicket::class, $recurso);

        return new RecursoArchivoTicket($this->ejecutar(fn () => $accion->ejecutar($modelo, $usuario->id)));
    }
}
