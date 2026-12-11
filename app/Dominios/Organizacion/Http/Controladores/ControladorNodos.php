<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Controladores;

use App\Dominios\Organizacion\Acciones\AsignarResponsableNodo;
use App\Dominios\Organizacion\Acciones\CambiarEstadoNodo;
use App\Dominios\Organizacion\Acciones\GuardarNodoOperativo;
use App\Dominios\Organizacion\Enums\EstadoOperativoNodo;
use App\Dominios\Organizacion\Http\Recursos\RecursoNodo;
use App\Dominios\Organizacion\Http\Solicitudes\ReglasOrganizacion;
use App\Dominios\Organizacion\Http\Solicitudes\SolicitudNodo;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\TipoNodo;
use App\Dominios\Organizacion\Servicios\AmbitosOrganizacion;
use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

final class ControladorNodos extends ControladorBase
{
    private const RELACIONES = ['sucursal', 'tipoNodo', 'responsable'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $alcance = $this->alcance($request, 'organizacion.nodo.ver');
        $consulta = NodoOperativo::query()->with(self::RELACIONES)->orderBy('id');
        FiltroAlcance::aplicarNodos($consulta, $alcance);

        if ($request->filled('sucursal')) {
            $consulta->whereIn('sucursal_id', Sucursal::query()->where('uuid', $request->string('sucursal')->toString())->select('id'));
        }

        if ($request->filled('estado_operativo')) {
            $consulta->where('estado_operativo', $request->string('estado_operativo')->toString());
        }

        return RecursoNodo::collection($consulta->cursorPaginate($this->porPagina($request)));
    }

    public function store(SolicitudNodo $solicitud, GuardarNodoOperativo $accion): JsonResponse
    {
        $sucursal = $this->buscar(Sucursal::class, $solicitud->string('sucursal')->toString());
        $tipo = $this->buscar(TipoNodo::class, $solicitud->string('tipo_nodo')->toString());
        $this->autorizar($solicitud, 'organizacion.nodo.crear', AmbitosOrganizacion::de($sucursal));

        $datos = $solicitud->safe()->only(['codigo', 'nombre', 'limite_efectivo', 'latitud', 'longitud', 'cobertura']);
        $datos['responsable_usuario_id'] = $this->idUsuario($solicitud->input('responsable'));

        $nodo = $this->ejecutar(fn () => $accion->ejecutar(null, $datos, $sucursal, $tipo));

        return (new RecursoNodo($nodo->load(self::RELACIONES)))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $nodo): RecursoNodo
    {
        $modelo = $this->buscar(NodoOperativo::class, $nodo, self::RELACIONES);
        $this->autorizar($request, 'organizacion.nodo.ver', AmbitosOrganizacion::de($modelo));

        return new RecursoNodo($modelo);
    }

    public function update(SolicitudNodo $solicitud, string $nodo, GuardarNodoOperativo $accion): RecursoNodo
    {
        $modelo = $this->buscar(NodoOperativo::class, $nodo);
        $this->autorizar($solicitud, 'organizacion.nodo.editar', AmbitosOrganizacion::de($modelo));

        /** @var TipoNodo|null $tipo */
        $tipo = $this->buscarOpcional(TipoNodo::class, $solicitud->input('tipo_nodo'));
        $datos = $solicitud->safe()->only(['codigo', 'nombre', 'limite_efectivo', 'latitud', 'longitud', 'cobertura']);

        $resultado = $this->ejecutar(fn () => $accion->ejecutar($modelo, $datos, null, $tipo));

        return new RecursoNodo($resultado->load(self::RELACIONES));
    }

    public function estado(Request $request, string $nodo, CambiarEstadoNodo $accion): RecursoNodo
    {
        $datos = $request->validate(['estado_operativo' => ['required', Rule::enum(EstadoOperativoNodo::class)], 'motivo' => ['nullable', 'string', 'max:300']]);
        $modelo = $this->buscar(NodoOperativo::class, $nodo);
        $this->autorizar($request, 'organizacion.nodo.cambiar_estado', AmbitosOrganizacion::de($modelo));

        $resultado = $accion->ejecutar($modelo, EstadoOperativoNodo::from($datos['estado_operativo']), $datos['motivo'] ?? null);

        return new RecursoNodo($resultado->load(self::RELACIONES));
    }

    public function responsable(Request $request, string $nodo, AsignarResponsableNodo $accion): RecursoNodo
    {
        $datos = $request->validate([
            'responsable' => ['present', 'nullable', 'uuid', ReglasOrganizacion::usuarioDeEmpresa()],
            'motivo' => ['nullable', 'string', 'max:300'],
        ]);
        $modelo = $this->buscar(NodoOperativo::class, $nodo);
        $this->autorizar($request, 'organizacion.nodo.asignar_responsable', AmbitosOrganizacion::de($modelo));

        $usuario = $datos['responsable'] === null ? null : User::query()->where('uuid', $datos['responsable'])->firstOrFail();
        $resultado = $accion->ejecutar($modelo, $usuario, $datos['motivo'] ?? null);

        return new RecursoNodo($resultado->load(self::RELACIONES));
    }
}
