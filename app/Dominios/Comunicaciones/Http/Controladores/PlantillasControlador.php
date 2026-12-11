<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Controladores;

use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Http\Recursos\RecursoPlantilla;
use App\Dominios\Comunicaciones\Modelos\PlantillaMensaje;
use App\Dominios\Comunicaciones\Servicios\CatalogoMarcadores;
use App\Dominios\Comunicaciones\Servicios\PlantillasPredeterminadas;
use App\Dominios\Comunicaciones\Servicios\ServicioPlantillas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

final class PlantillasControlador extends ControladorComunicaciones
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, 'comunicaciones.plantilla.ver');
        $request->validate([
            'clave' => ['nullable', 'string', 'max:80'],
            'canal' => ['nullable', Rule::enum(CanalNotificacion::class)],
            'incluir_inactivas' => ['nullable', 'boolean'],
        ]);

        $consulta = PlantillaMensaje::query()
            ->when($request->filled('clave'), fn ($q) => $q->where('clave', $request->string('clave')->value()))
            ->when($request->filled('canal'), fn ($q) => $q->where('canal', $request->string('canal')->value()))
            ->when(! $request->boolean('incluir_inactivas'), fn ($q) => $q->where('activa', true))
            ->orderByDesc('id');

        return RecursoPlantilla::collection($consulta->cursorPaginate(50));
    }

    public function show(Request $request, string $plantilla): RecursoPlantilla
    {
        $this->autorizar($request, 'comunicaciones.plantilla.ver');

        return new RecursoPlantilla($this->buscar(PlantillaMensaje::class, $plantilla));
    }

    public function store(Request $request, ServicioPlantillas $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.plantilla.crear');
        $datos = $request->validate([
            'clave' => ['required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_.]*$/'],
            'canal' => ['required', Rule::enum(CanalNotificacion::class)],
            'idioma' => ['nullable', 'string', 'in:es,en'],
            'categoria' => ['required', Rule::enum(CategoriaNotificacion::class)],
            'asunto' => ['nullable', 'string', 'max:200'],
            'cuerpo' => ['required', 'string', 'max:10000'],
        ]);

        $plantilla = $this->ejecutar(fn () => $servicio->crear(
            (string) $datos['clave'],
            CanalNotificacion::from((string) $datos['canal']),
            (string) ($datos['idioma'] ?? 'es'),
            CategoriaNotificacion::from((string) $datos['categoria']),
            isset($datos['asunto']) ? (string) $datos['asunto'] : null,
            (string) $datos['cuerpo'],
            $usuario->id,
        ));

        return (new RecursoPlantilla($plantilla))->response()->setStatusCode(201);
    }

    public function update(Request $request, string $plantilla, ServicioPlantillas $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.plantilla.editar');
        $actual = $this->buscar(PlantillaMensaje::class, $plantilla);
        $datos = $request->validate([
            'categoria' => ['nullable', Rule::enum(CategoriaNotificacion::class)],
            'asunto' => ['nullable', 'string', 'max:200'],
            'cuerpo' => ['required', 'string', 'max:10000'],
        ]);

        $nueva = $this->ejecutar(fn () => $servicio->actualizar(
            $actual,
            isset($datos['asunto']) ? (string) $datos['asunto'] : null,
            (string) $datos['cuerpo'],
            isset($datos['categoria']) ? CategoriaNotificacion::from((string) $datos['categoria']) : null,
            $usuario->id,
        ));

        // Nueva versión de un recurso existente: 200 (no 201).
        return (new RecursoPlantilla($nueva))->response()->setStatusCode(200);
    }

    public function desactivar(Request $request, string $plantilla, ServicioPlantillas $servicio): RecursoPlantilla
    {
        $this->autorizar($request, 'comunicaciones.plantilla.desactivar');
        $registro = $this->buscar(PlantillaMensaje::class, $plantilla);
        $servicio->desactivar($registro);

        return new RecursoPlantilla($registro);
    }

    public function previsualizar(Request $request, ServicioPlantillas $servicio): JsonResponse
    {
        $this->autorizar($request, 'comunicaciones.plantilla.previsualizar');
        $datos = $request->validate([
            'canal' => ['required', Rule::enum(CanalNotificacion::class)],
            'asunto' => ['nullable', 'string', 'max:200'],
            'cuerpo' => ['required', 'string', 'max:10000'],
            'datos' => ['nullable', 'array'],
        ]);

        return response()->json(['data' => $this->ejecutar(fn () => $servicio->previsualizar(
            CanalNotificacion::from((string) $datos['canal']),
            isset($datos['asunto']) ? (string) $datos['asunto'] : null,
            (string) $datos['cuerpo'],
            (array) ($datos['datos'] ?? []),
        ))]);
    }

    public function marcadores(Request $request): JsonResponse
    {
        $this->autorizar($request, 'comunicaciones.plantilla.ver');

        $marcadores = [];
        foreach (CatalogoMarcadores::todos() as $clave => $def) {
            $marcadores[] = ['marcador' => '{{'.$clave.'}}'] + $def;
        }

        return response()->json(['data' => [
            'marcadores' => $marcadores,
            'claves_sistema' => array_keys(PlantillasPredeterminadas::todas()),
        ]]);
    }
}
