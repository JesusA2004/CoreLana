<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Http\Controladores;

use App\Dominios\Rutas\Enums\EstadoAlerta;
use App\Dominios\Rutas\Enums\TipoAlerta;
use App\Dominios\Rutas\Http\Recursos\PresentadorRutas as P;
use App\Dominios\Rutas\Modelos\AlertaGeocerca;
use App\Dominios\Rutas\Permisos;
use App\Dominios\Rutas\Servicios\ConsultasCampo;
use App\Dominios\Rutas\Servicios\ServicioAlertas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Alertas de rastreo: listado (propias o del alcance), detalle y atención/descarte por supervisores.
 */
final class AlertasControlador extends ControladorDominioRutas
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'estado' => ['nullable', Rule::enum(EstadoAlerta::class)],
            'tipo' => ['nullable', Rule::enum(TipoAlerta::class)],
            'jornada_uuid' => ['nullable', 'uuid'],
        ]);
        $usuario = $this->usuario($request);
        $consulta = AlertaGeocerca::query()->orderByDesc('abierta_en')->orderByDesc('id');

        if ($request->boolean('propias') || ! $this->autorizador->puede($usuario, Permisos::ALERTA_VER)) {
            $this->autorizar($request, Permisos::JORNADA_VER_PROPIA);
            $consulta->where('usuario_id', $usuario->id);
        } else {
            ConsultasCampo::filtrarAlcance($consulta, $this->alcance($request, Permisos::ALERTA_VER), 'alertas_geocerca');
        }

        foreach (['estado', 'tipo'] as $filtro) {
            if ($request->filled($filtro)) {
                $consulta->where($filtro, (string) $request->input($filtro));
            }
        }

        if ($request->filled('jornada_uuid')) {
            $consulta->where('jornada_id', $this->idPorUuid('jornadas_campo', $request->input('jornada_uuid')));
        }

        $pagina = $consulta->cursorPaginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (AlertaGeocerca $a) => P::alerta($a))->all(),
            'meta' => ['siguiente_cursor' => $pagina->nextCursor()?->encode()],
        ]);
    }

    public function show(Request $request, string $alerta): JsonResponse
    {
        $modelo = $this->buscar(AlertaGeocerca::class, $alerta);
        $this->autorizarPropioOEquipo($request, $modelo->usuario_id, Permisos::JORNADA_VER_PROPIA, Permisos::ALERTA_VER, $modelo->ambito());

        return response()->json(['data' => P::alerta($modelo)]);
    }

    public function atender(Request $request, string $alerta, ServicioAlertas $servicio): JsonResponse
    {
        $modelo = $this->buscar(AlertaGeocerca::class, $alerta);
        $datos = $request->validate([
            'accion' => ['required', 'in:atender,descartar'],
            'nota' => ['nullable', 'string', 'max:500'],
        ]);
        $actor = $this->autorizar($request, Permisos::ALERTA_GESTIONAR, $modelo->ambito());

        return response()->json(['data' => P::alerta($servicio->atender($modelo, $actor, $datos['accion'], $datos['nota'] ?? null))]);
    }
}
