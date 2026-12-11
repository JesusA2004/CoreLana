<?php

namespace App\Dominios\Personas\Http\Controladores;

use App\Dominios\Personas\Acciones\GestionarBloqueos;
use App\Dominios\Personas\Datos\BloqueoAplicable;
use App\Dominios\Personas\Enums\AlcanceBloqueo;
use App\Dominios\Personas\Enums\OperacionBloqueo;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Personas\Http\Recursos\DatoPersonaRecurso;
use App\Dominios\Personas\Modelos\BloqueoPersona;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Servicios\VerificadorBloqueos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

final class BloqueosControlador extends Controller
{
    use AutorizaPersonas;

    public function index(Request $request, Persona $persona): AnonymousResourceCollection
    {
        $this->autorizar($request, 'personas.bloqueo.ver');

        return DatoPersonaRecurso::collection(BloqueoPersona::query()->where('persona_id', $persona->id)->orderByDesc('uuid')->cursorPaginate(50));
    }

    public function store(Request $request, Persona $persona, GestionarBloqueos $bloqueos): JsonResponse
    {
        $this->autorizar($request, 'personas.bloqueo.crear');
        $datos = $request->validate([
            'tipo' => ['required', Rule::enum(TipoBloqueo::class)],
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
            'alcance' => ['nullable', Rule::enum(AlcanceBloqueo::class)],
            'vigente_desde' => ['nullable', 'date'],
            'vigente_hasta' => ['nullable', 'date', 'after:vigente_desde', 'after:now'],
            'operaciones' => ['nullable', 'array', 'min:1'],
            'operaciones.*' => [Rule::enum(OperacionBloqueo::class)],
        ]);

        $bloqueo = $bloqueos->bloquear(
            $persona,
            TipoBloqueo::from($datos['tipo']),
            $datos['motivo'],
            AlcanceBloqueo::from($datos['alcance'] ?? AlcanceBloqueo::Empresa->value),
            isset($datos['vigente_desde']) ? Carbon::parse($datos['vigente_desde']) : null,
            isset($datos['vigente_hasta']) ? Carbon::parse($datos['vigente_hasta']) : null,
            $datos['operaciones'] ?? null,
            autorizadoPor: $this->usuario($request)->id,
        );

        return (new DatoPersonaRecurso($bloqueo))->response()->setStatusCode(201);
    }

    public function levantar(Request $request, BloqueoPersona $bloqueo, GestionarBloqueos $bloqueos): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.bloqueo.levantar');
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:10', 'max:500']]);

        return new DatoPersonaRecurso($bloqueos->levantar($bloqueo, $datos['motivo'], $this->usuario($request)->id));
    }

    public function verificar(Request $request, Persona $persona, VerificadorBloqueos $verificador): JsonResponse
    {
        $this->autorizar($request, 'personas.bloqueo.ver');
        $datos = $request->validate(['operacion' => ['required', Rule::enum(OperacionBloqueo::class)]]);
        $bloqueos = $verificador->verificar($persona->id, $datos['operacion']);

        return response()->json(['data' => [
            'bloqueada' => $bloqueos !== [],
            'bloqueos' => array_map(fn (BloqueoAplicable $b) => $b->aArreglo(), $bloqueos),
        ]]);
    }
}
