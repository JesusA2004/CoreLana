<?php

namespace App\Dominios\Personas\Http\Controladores;

use App\Dominios\Personas\Acciones\FusionarPersonas;
use App\Dominios\Personas\Acciones\RegistrarPersona;
use App\Dominios\Personas\Enums\TipoPersona;
use App\Dominios\Personas\Http\Recursos\DatoPersonaRecurso;
use App\Dominios\Personas\Http\Recursos\PersonaRecurso;
use App\Dominios\Personas\Http\Solicitudes\GuardarPersonaSolicitud;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Modelos\PersonaFisica;
use App\Dominios\Personas\Modelos\SolicitudFusion;
use App\Dominios\Personas\Servicios\BuscadorDuplicados;
use App\Dominios\Personas\Servicios\HasherPii;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

final class PersonasControlador extends Controller
{
    use AutorizaPersonas;

    private const RELACIONES = ['fisica', 'moral', 'cliente', 'colaborador', 'personaDestino'];

    /**
     * GET /personas?q=&tipo=&curp=&rfc=  — búsqueda trigram por nombre o exacta por hash.
     */
    public function index(Request $request, HasherPii $hasher, ContextoEmpresa $contexto): AnonymousResourceCollection
    {
        $this->autorizar($request, 'personas.persona.buscar');
        $datos = $request->validate([
            'q' => ['nullable', 'string', 'min:3', 'max:200'],
            'tipo' => ['nullable', 'in:fisica,moral'],
            'curp' => ['nullable', 'string', 'max:18'],
            'rfc' => ['nullable', 'string', 'max:13'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $empresaId = $contexto->idRequerido();

        $consulta = Persona::query()->with(self::RELACIONES)->where('estado', '<>', 'fusionada')
            ->when($datos['tipo'] ?? null, fn ($q, $t) => $q->where('tipo', $t))
            ->when($datos['q'] ?? null, fn ($q, $texto) => $q->whereRaw('nombre_completo_busqueda % ?', [HasherPii::nombreBusqueda($texto)]))
            ->when($datos['curp'] ?? null, fn ($q, $c) => $q->whereHas('fisica', fn ($f) => $f->where('curp_hash', $hasher->hash('curp', $c, $empresaId))))
            ->when($datos['rfc'] ?? null, fn ($q, $r) => $q->where(fn ($w) => $w
                ->whereHas('fisica', fn ($f) => $f->where('rfc_hash', $hasher->hash('rfc', $r, $empresaId)))
                ->orWhereHas('moral', fn ($m) => $m->where('rfc_hash', $hasher->hash('rfc', $r, $empresaId)))));

        $this->resolverSensibles($request);

        return PersonaRecurso::collection($consulta->orderBy('uuid')->cursorPaginate($datos['por_pagina'] ?? 25));
    }

    public function store(GuardarPersonaSolicitud $request, RegistrarPersona $accion): JsonResponse
    {
        $this->autorizar($request, 'personas.persona.crear');
        $persona = $accion->ejecutar($request->validated(), $this->usuario($request)->id);
        $this->resolverSensibles($request);

        return (new PersonaRecurso($persona->load(self::RELACIONES)))->response()->setStatusCode(201);
    }

    public function show(Request $request, Persona $persona): PersonaRecurso
    {
        $this->autorizar($request, 'personas.persona.ver');
        $this->resolverSensibles($request, $persona);

        return new PersonaRecurso($persona->load(self::RELACIONES));
    }

    public function update(GuardarPersonaSolicitud $request, Persona $persona, RegistrarPersona $registrar, Auditoria $auditoria): PersonaRecurso
    {
        $this->autorizar($request, 'personas.persona.editar');
        $datos = $request->validated();
        $registrar->verificarDuplicado($persona->tipo, $datos, $persona->id);

        DB::transaction(function () use ($persona, $datos, $auditoria) {
            $detalle = $persona->tipo === TipoPersona::Fisica ? $persona->fisica : $persona->moral;
            abort_if($detalle === null, 409, 'Persona sin detalle.');
            $detalle->fill(RegistrarPersona::camposDetalle($persona->tipo, $datos));
            $cambios = array_keys($detalle->getDirty());
            $detalle->save();

            $nombre = $detalle instanceof PersonaFisica ? $detalle->nombreCompleto() : $detalle->razon_social;
            $persona->forceFill(['nombre_completo' => $nombre, 'nombre_completo_busqueda' => HasherPii::nombreBusqueda($nombre)])->save();

            // Solo nombres de campos: nunca valores de PII.
            $auditoria->registrar('personas.persona.editada', $persona, null, ['campos' => $cambios]);
        });
        $this->resolverSensibles($request);

        return new PersonaRecurso($persona->refresh()->load(self::RELACIONES));
    }

    public function duplicados(Request $request, Persona $persona, BuscadorDuplicados $buscador): JsonResponse
    {
        $this->autorizar($request, 'personas.persona.buscar');

        return response()->json(['data' => array_map(
            fn (array $d) => ['uuid' => $d['uuid'], 'nombre_completo' => $d['nombre_completo'], 'motivo' => $d['motivo'], 'similitud' => $d['similitud']],
            $buscador->dePersona($persona),
        )]);
    }

    public function solicitarFusion(Request $request, Persona $persona, FusionarPersonas $fusion): JsonResponse
    {
        $this->autorizar($request, 'personas.persona.fusionar');
        $datos = $request->validate([
            'persona_destino_uuid' => ['required', 'uuid'],
            'motivo' => ['required', 'string', 'min:10', 'max:500'],
        ]);
        $destino = Persona::query()->where('uuid', $datos['persona_destino_uuid'])->firstOrFail();

        $solicitud = $fusion->solicitar($persona, $destino, $datos['motivo'], $this->usuario($request));

        return (new DatoPersonaRecurso($solicitud))->response()->setStatusCode(201);
    }

    /**
     * Aplica la fusión. La segregación (otro usuario) y el permiso
     * personas.persona.autorizar_fusion los valida la acción con verificarAprobacion.
     */
    public function aplicarFusion(Request $request, SolicitudFusion $solicitud, FusionarPersonas $fusion): DatoPersonaRecurso
    {
        return new DatoPersonaRecurso($fusion->aplicar($solicitud, $this->usuario($request)));
    }
}
