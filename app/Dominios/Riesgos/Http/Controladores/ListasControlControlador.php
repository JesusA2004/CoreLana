<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Http\Controladores;

use App\Dominios\Riesgos\Enums\TipoListaControl;
use App\Dominios\Riesgos\Modelos\ListaControl;
use App\Dominios\Riesgos\Permisos;
use App\Dominios\Riesgos\Servicios\CribadoListas;
use App\Dominios\Riesgos\Servicios\ImportadorListaControl;
use App\Dominios\Riesgos\Servicios\ParametrosRiesgos;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Listas de control PLD: importación CSV, consulta y cribado de una persona.
 */
final class ListasControlControlador extends ControladorRiesgos
{
    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::LISTA_VER);

        return response()->json(['data' => ListaControl::query()->orderByDesc('id')->limit(500)->get()
            ->map(fn (ListaControl $l) => Presentador::lista($l))->all()]);
    }

    public function show(Request $request, string $lista): JsonResponse
    {
        $this->autorizar($request, Permisos::LISTA_VER);

        return response()->json(['data' => Presentador::lista($this->porUuid(ListaControl::class, $lista, 'lista'))]);
    }

    public function store(Request $request, ImportadorListaControl $importador): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::LISTA_IMPORTAR);
        $datos = $request->validate([
            'archivo' => ['required', 'file', 'mimes:csv,txt', 'max:'.ParametrosRiesgos::maxBytesListaCsv()],
            'tipo' => ['required', Rule::in(TipoListaControl::valores())],
            'nombre' => ['required', 'string', 'max:150'],
            'fuente' => ['nullable', 'string', 'max:300'],
        ]);
        /** @var UploadedFile $archivo */
        $archivo = $datos['archivo'];
        $r = $importador->importar((string) $archivo->getRealPath(), $archivo->getClientOriginalName(), TipoListaControl::from($datos['tipo']),
            $datos['nombre'], $datos['fuente'] ?? null, $usuario->id);

        return response()->json(['data' => Presentador::lista($r['lista']) + ['coincidencias_nuevas' => $r['coincidencias'], 'errores' => $r['errores']]], 201);
    }

    public function cribarPersona(Request $request, string $persona, CribadoListas $cribado, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, Permisos::LISTA_CRIBAR);
        $modelo = $this->persona($persona);
        $nuevas = $cribado->cribar(null, $modelo->id);
        $auditoria->registrar('riesgos.lista.persona_cribada', $modelo, null, ['coincidencias_nuevas' => $nuevas]);

        return response()->json(['data' => ['persona_uuid' => $modelo->uuid, 'coincidencias_nuevas' => $nuevas]]);
    }
}
