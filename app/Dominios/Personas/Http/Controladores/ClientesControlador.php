<?php

namespace App\Dominios\Personas\Http\Controladores;

use App\Dominios\Personas\Acciones\GestionarInvitaciones;
use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Contratos\SeccionVistaIntegralCliente;
use App\Dominios\Personas\Enums\EstadoCliente;
use App\Dominios\Personas\Http\Recursos\DatoPersonaRecurso;
use App\Dominios\Personas\Http\Recursos\PersonaRecurso;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\InvitacionRegistro;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Servicios\ConflictosDeInteres;
use App\Dominios\Personas\Servicios\HasherPii;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class ClientesControlador extends Controller
{
    use AutorizaPersonas;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, 'personas.cliente.buscar');
        $datos = $request->validate([
            'q' => ['nullable', 'string', 'min:3', 'max:200'],
            'numero_cliente' => ['nullable', 'string', 'max:40'],
            'estado' => ['nullable', Rule::enum(EstadoCliente::class)],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $consulta = Cliente::query()->with('persona')
            ->when($datos['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->when($datos['numero_cliente'] ?? null, fn ($q, $n) => $q->where('numero_cliente', $n))
            ->when($datos['q'] ?? null, fn ($q, $t) => $q->whereHas('persona', fn ($p) => $p->whereRaw('nombre_completo_busqueda % ?', [HasherPii::nombreBusqueda($t)])));

        return DatoPersonaRecurso::collection($consulta->orderBy('uuid')->cursorPaginate($datos['por_pagina'] ?? 25));
    }

    public function store(Request $request, GestionarRoles $roles): JsonResponse
    {
        $this->autorizar($request, 'personas.cliente.crear');
        $datos = $request->validate([
            'persona_uuid' => ['required', 'uuid'],
            'segmento' => ['nullable', 'string', 'max:40'],
            'clasificacion' => ['nullable', 'string', 'max:40'],
            'estado' => ['nullable', Rule::in([EstadoCliente::Prospecto->value, EstadoCliente::Activo->value])],
        ]);
        $persona = Persona::query()->where('uuid', $datos['persona_uuid'])->firstOrFail();

        $cliente = $roles->altaCliente($persona, $datos, $this->usuario($request)->id);

        return (new DatoPersonaRecurso($cliente->load('persona')))->response()->setStatusCode(201);
    }

    public function show(Request $request, Cliente $cliente): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.cliente.ver', $cliente->sucursal_id);

        return new DatoPersonaRecurso($cliente->load('persona'));
    }

    public function update(Request $request, Cliente $cliente, Auditoria $auditoria): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.cliente.editar', $cliente->sucursal_id);
        $datos = $request->validate([
            'segmento' => ['sometimes', 'nullable', 'string', 'max:40'],
            'clasificacion' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        DB::transaction(function () use ($cliente, $datos, $auditoria) {
            $antes = $cliente->only(array_keys($datos));
            $cliente->fill($datos)->save();
            $auditoria->registrar('personas.cliente.editado', $cliente, $antes, $datos);
        });

        return new DatoPersonaRecurso($cliente->load('persona'));
    }

    public function cambiarEstado(Request $request, Cliente $cliente, GestionarRoles $roles): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.cliente.cambiar_estado', $cliente->sucursal_id);
        $datos = $request->validate([
            'estado' => ['required', Rule::enum(EstadoCliente::class)],
            'motivo' => ['required', 'string', 'min:5', 'max:300'],
        ]);

        return new DatoPersonaRecurso($roles->cambiarEstadoCliente($cliente, EstadoCliente::from($datos['estado']), $datos['motivo'])->load('persona'));
    }

    /**
     * Vista integral: persona (enmascarada salvo permiso), roles, bloqueos, documentos,
     * domicilios, conflictos de interés + secciones de otros dominios (extensión).
     */
    public function vistaIntegral(Request $request, Cliente $cliente, ConflictosDeInteres $conflictos, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, 'personas.cliente.vista_integral', $cliente->sucursal_id);
        $persona = $cliente->persona->load(['fisica', 'moral', 'cliente', 'colaborador', 'personaDestino']);
        $this->resolverSensibles($request, $persona);
        DB::transaction(fn () => $auditoria->registrar('personas.cliente.vista_integral_consultada', $cliente));

        $secciones = [];
        foreach (app()->tagged(SeccionVistaIntegralCliente::ETIQUETA) as $seccion) {
            /** @var SeccionVistaIntegralCliente $seccion */
            $datos = $seccion->datos($cliente, $this->usuario($request));
            if ($datos !== null) {
                $secciones[$seccion->clave()] = $datos;
            }
        }

        $col = fn ($items) => DatoPersonaRecurso::collection($items)->resolve($request);

        return response()->json(['data' => [
            'cliente' => (new DatoPersonaRecurso($cliente))->resolve($request),
            'persona' => (new PersonaRecurso($persona))->resolve($request),
            'domicilios' => $col($persona->domicilios()->where('vigente', true)->get()),
            'contactos' => $col($persona->contactos()->where('vigente', true)->get()),
            'documentos' => $col($persona->documentos()->latest('id')->get()),
            'bloqueos' => $col($persona->bloqueos()->latest('id')->get()),
            'conflictos_interes' => array_map(fn (array $c) => ['tipo' => $c['tipo'], 'colaborador_uuid' => $c['colaborador_uuid']], $conflictos->conflictosDeInteres($persona->id)),
            'secciones' => (object) $secciones,
        ]]);
    }

    public function emitirInvitacion(Request $request, Cliente $cliente, GestionarInvitaciones $invitaciones): JsonResponse
    {
        $this->autorizar($request, 'personas.invitacion.emitir', $cliente->sucursal_id);
        $emitida = $invitaciones->emitir($cliente, $this->usuario($request));

        // El token en claro solo viaja en esta respuesta (no se puede recuperar después).
        return response()->json(['data' => [
            'invitacion' => (new DatoPersonaRecurso($emitida->invitacion))->resolve($request),
            'url' => $emitida->url,
            'qr_svg' => $emitida->qrSvg,
        ]], 201)->header('Cache-Control', 'no-store');
    }

    public function invitaciones(Request $request, Cliente $cliente): AnonymousResourceCollection
    {
        $this->autorizar($request, 'personas.invitacion.ver', $cliente->sucursal_id);

        return DatoPersonaRecurso::collection(InvitacionRegistro::query()->where('cliente_id', $cliente->id)->orderByDesc('uuid')->cursorPaginate(25));
    }

    public function revocarInvitacion(Request $request, InvitacionRegistro $invitacion, GestionarInvitaciones $invitaciones): DatoPersonaRecurso
    {
        $this->autorizar($request, 'personas.invitacion.revocar');
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:300']]);

        return new DatoPersonaRecurso($invitaciones->revocar($invitacion, $this->usuario($request), $datos['motivo']));
    }
}
