<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Controladores;

use App\Dominios\Organizacion\Acciones\EliminarHorario;
use App\Dominios\Organizacion\Acciones\GuardarHorario;
use App\Dominios\Organizacion\Http\Recursos\RecursoHorario;
use App\Dominios\Organizacion\Http\Solicitudes\SolicitudHorario;
use App\Dominios\Organizacion\Modelos\HorarioOperacion;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Servicios\AmbitosOrganizacion;
use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class ControladorHorarios extends ControladorBase
{
    private const RELACIONES = ['sucursal', 'nodoOperativo'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $alcance = $this->alcance($request, 'organizacion.horario.ver');
        $consulta = HorarioOperacion::query()->with(self::RELACIONES)->orderBy('id');
        FiltroAlcance::aplicarSucursalONodo($consulta, $alcance);

        if ($request->filled('sucursal')) {
            $consulta->whereIn('sucursal_id', Sucursal::query()->where('uuid', $request->string('sucursal')->toString())->select('id'));
        }

        if ($request->filled('nodo')) {
            $consulta->whereIn('nodo_operativo_id', NodoOperativo::query()->where('uuid', $request->string('nodo')->toString())->select('id'));
        }

        return RecursoHorario::collection($consulta->cursorPaginate($this->porPagina($request)));
    }

    public function store(SolicitudHorario $solicitud, GuardarHorario $accion): JsonResponse
    {
        $destino = $solicitud->filled('sucursal')
            ? $this->buscar(Sucursal::class, $solicitud->string('sucursal')->toString())
            : $this->buscar(NodoOperativo::class, $solicitud->string('nodo')->toString());
        $this->autorizar($solicitud, 'organizacion.horario.crear', AmbitosOrganizacion::de($destino));

        $horario = $this->ejecutar(fn () => $accion->ejecutar(null, $solicitud->safe()->except(['sucursal', 'nodo']), $destino));

        return (new RecursoHorario($horario->load(self::RELACIONES)))->response()->setStatusCode(201);
    }

    public function update(SolicitudHorario $solicitud, string $horario, GuardarHorario $accion): RecursoHorario
    {
        $modelo = $this->buscar(HorarioOperacion::class, $horario);
        $this->autorizar($solicitud, 'organizacion.horario.editar', AmbitosOrganizacion::de($modelo));

        return new RecursoHorario($this->ejecutar(fn () => $accion->ejecutar($modelo, $solicitud->validated()))->load(self::RELACIONES));
    }

    public function destroy(Request $request, string $horario, EliminarHorario $accion): JsonResponse
    {
        $modelo = $this->buscar(HorarioOperacion::class, $horario);
        $this->autorizar($request, 'organizacion.horario.eliminar', AmbitosOrganizacion::de($modelo));
        $accion->ejecutar($modelo);

        return new JsonResponse(null, 204);
    }
}
