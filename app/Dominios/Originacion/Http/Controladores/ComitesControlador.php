<?php

namespace App\Dominios\Originacion\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Acciones\GestionarComites;
use App\Dominios\Originacion\Catalogos;
use App\Dominios\Originacion\Http\Recursos\ComiteRecurso;
use App\Dominios\Originacion\Http\Recursos\Presentador;
use App\Dominios\Originacion\Modelos\Comite;
use App\Dominios\Originacion\Modelos\EvaluacionCrediticia;
use App\Dominios\Originacion\Modelos\MiembroComite;
use App\Dominios\Originacion\Modelos\SesionComite;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Modelos\SolicitudSesionComite;
use App\Dominios\Originacion\Permisos;
use App\Models\User;
use App\Nucleo\Api\Paginacion\PaginaCursor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

final class ComitesControlador extends ControladorOriginacion
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $usuario = $this->autorizarConsulta($request, Permisos::COMITE_VER);
        $q = Comite::query()->orderBy('id');
        $this->filtrarPorAlcance($q, $usuario, Permisos::COMITE_VER, 'comites.sucursal_id');

        return ComiteRecurso::collection($q->cursorPaginate($this->porPagina($request)));
    }

    public function store(Request $request, GestionarComites $accion): JsonResponse
    {
        $v = $request->validate([
            'nombre' => ['required', 'string', 'max:150'],
            'quorum' => ['required', 'integer:strict', 'min:1'],
            'sucursal' => ['sometimes', 'nullable', 'uuid'],
            'miembros' => ['required', 'array', 'min:1', 'max:30'],
            'miembros.*.usuario' => ['required', 'uuid', 'distinct'],
            'miembros.*.rol' => ['required', Rule::in(Catalogos::ROLES_COMITE)],
        ]);
        $sucursalId = $this->id(Sucursal::class, $v['sucursal'] ?? null, 'sucursal');
        $usuario = $this->autorizarEnSucursal($request, Permisos::COMITE_GESTIONAR, $sucursalId);
        $comite = $accion->crear([
            'nombre' => $v['nombre'],
            'quorum' => $v['quorum'],
            'sucursal_id' => $sucursalId,
            'miembros' => array_values(array_map(fn (array $m) => ['usuario_id' => (int) $this->idUsuario($m['usuario'], 'miembros'), 'rol' => (string) $m['rol']], $v['miembros'])),
        ], $usuario);

        return (new ComiteRecurso($comite))->response()->setStatusCode(201);
    }

    public function agregarMiembro(Request $request, Comite $comite, GestionarComites $accion): ComiteRecurso
    {
        $this->autorizarComite($request, Permisos::COMITE_GESTIONAR, $comite);
        $v = $request->validate(['usuario' => ['required', 'uuid'], 'rol' => ['required', Rule::in(Catalogos::ROLES_COMITE)]]);
        $accion->agregarMiembro($comite, (int) $this->idUsuario($v['usuario'], 'usuario'), $v['rol']);

        return new ComiteRecurso($comite);
    }

    public function retirarMiembro(Request $request, MiembroComite $miembro, GestionarComites $accion): JsonResponse
    {
        $this->autorizarComite($request, Permisos::COMITE_GESTIONAR, Comite::query()->findOrFail($miembro->comite_id));
        $accion->retirarMiembro($miembro);

        return response()->json(['data' => ['uuid' => $miembro->uuid, 'activo' => false]]);
    }

    public function abrirSesion(Request $request, Comite $comite, GestionarComites $accion): JsonResponse
    {
        $usuario = $this->autorizarComite($request, Permisos::SESION_COMITE_GESTIONAR, $comite);
        $v = $request->validate(['fecha_sesion' => ['sometimes', 'date']]);
        $sesion = $accion->abrirSesion($comite, $usuario, isset($v['fecha_sesion']) ? Carbon::parse($v['fecha_sesion']) : null);

        return response()->json(['data' => $this->sesion($sesion)], 201);
    }

    /**
     * Sesiones de comité (por omisión las abiertas) de los comités dentro del alcance del usuario,
     * para la bandeja del comité. `?estado=abierta|cerrada`. Paginación por cursor estándar.
     */
    public function sesiones(Request $request): JsonResponse
    {
        $usuario = $this->autorizarConsulta($request, Permisos::COMITE_VER);
        $f = $request->validate(['estado' => ['sometimes', Rule::in(['abierta', 'cerrada'])]]);
        $comites = Comite::query()->select('comites.id');
        $this->filtrarPorAlcance($comites, $usuario, Permisos::COMITE_VER, 'comites.sucursal_id');
        $pagina = SesionComite::query()->where('estado', $f['estado'] ?? 'abierta')->whereIn('comite_id', $comites)
            ->orderByDesc('fecha_sesion')->orderByDesc('id')->cursorPaginate($this->porPagina($request));

        return response()->json(PaginaCursor::respuesta($pagina, array_map(fn (SesionComite $s) => $this->sesion($s), $pagina->items())));
    }

    public function showSesion(Request $request, SesionComite $sesion): JsonResponse
    {
        $this->autorizarComite($request, Permisos::COMITE_VER, Comite::query()->findOrFail($sesion->comite_id));

        return response()->json(['data' => $this->sesion($sesion)]);
    }

    public function cerrarSesion(Request $request, SesionComite $sesion, GestionarComites $accion): JsonResponse
    {
        $this->autorizarComite($request, Permisos::SESION_COMITE_GESTIONAR, Comite::query()->findOrFail($sesion->comite_id));

        return response()->json(['data' => $this->sesion($accion->cerrarSesion($sesion))]);
    }

    private function autorizarComite(Request $request, string $permiso, Comite $comite): User
    {
        return $this->autorizarEnSucursal($request, $permiso, $comite->sucursal_id === null ? null : (int) $comite->sucursal_id);
    }

    /**
     * @return array<string, mixed>
     */
    private function sesion(SesionComite $s): array
    {
        $puntos = SolicitudSesionComite::query()->where('sesion_comite_id', $s->id)->orderBy('orden')->get();
        $folios = SolicitudCredito::query()->whereIn('id', $puntos->pluck('solicitud_credito_id'))->get(['id', 'uuid', 'folio'])->keyBy('id');
        // Evaluación vigente (la de número mayor) de cada solicitud de la agenda, con el resultado de Riesgos.
        $evaluaciones = EvaluacionCrediticia::query()->whereIn('solicitud_credito_id', $puntos->pluck('solicitud_credito_id'))
            ->orderBy('numero')->get()->keyBy('solicitud_credito_id');

        return [
            'uuid' => $s->uuid,
            'comite' => Comite::query()->whereKey($s->comite_id)->value('uuid'),
            'fecha_sesion' => $s->fecha_sesion->toIso8601String(),
            'estado' => $s->estado,
            'quorum' => $s->quorum,
            'miembros_convocados' => $s->miembros_convocados,
            'cerrada_en' => $s->cerrada_en?->toIso8601String(),
            'agenda' => $puntos->map(fn (SolicitudSesionComite $p) => [
                'uuid' => $p->uuid,
                'orden' => $p->orden,
                'solicitud' => $folios->get($p->solicitud_credito_id)?->uuid,
                'folio' => $folios->get($p->solicitud_credito_id)?->folio,
                'evaluacion' => ($ev = $evaluaciones->get($p->solicitud_credito_id)) === null ? null : Presentador::resumenEvaluacion($ev),
                'votos_favor' => $p->votos_favor,
                'votos_contra' => $p->votos_contra,
                'abstenciones' => $p->abstenciones,
                'resultado' => $p->resultado,
                'resuelta_en' => $p->resuelta_en?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
