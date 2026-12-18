<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Http\Controladores;

use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use App\Dominios\Rutas\Enums\EstadoPlanRotacion;
use App\Dominios\Rutas\Modelos\MovimientoPlanRotacion;
use App\Dominios\Rutas\Modelos\PlanRotacionRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Permisos;
use App\Dominios\Rutas\Servicios\ServicioRotaciones;
use App\Models\User;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Observabilidad\Correlacion;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Planes de rotación de titulares entre rutas. Cada operación se autoriza contra el ámbito de TODAS
 * las rutas del plan (un plan que cruza sucursales exige alcance sobre ambas).
 */
final class RotacionesControlador extends ControladorDominioRutas
{
    /** Qué falta corregir, en palabras de quien planea la rotación. */
    private const MENSAJES_VALIDACION = [
        'ruta_inactiva' => 'Una de las rutas ya no está activa.',
        'titular_cambio' => 'El titular de una ruta cambió desde que se armó el plan; vuelve a revisarlo.',
        'ruta_sin_asignar' => 'Una ruta quedaría sin gestor.',
        'ruta_sin_asignar_no_permitida' => 'Una ruta quedaría sin gestor y la política no lo permite.',
        'gestor_con_varias_rutas' => 'Un gestor quedaría con más de una ruta.',
        'gestor_en_varias_rutas' => 'Un gestor aparece como entrante en varias rutas.',
        'gestor_sin_ruta' => 'Un gestor se quedaría sin ruta.',
        'entrante_es_suplente' => 'El gestor entrante es suplente de la ruta.',
        'caja_abierta' => 'Un gestor tiene su caja abierta: debe cerrarla y entregar el efectivo antes del cambio.',
        'jornada_abierta' => 'Un gestor tiene su jornada de campo abierta: debe cerrarla antes del cambio.',
    ];

    /** Planes con al menos una ruta del alcance del usuario (el detalle exige alcance sobre todas). */
    public function index(Request $request): JsonResponse
    {
        $alcance = $this->alcance($request, Permisos::ROTACION_VER);
        $consulta = PlanRotacionRuta::query()->orderByDesc('id')->whereExists(function ($q) use ($alcance): void {
            $q->selectRaw('1')->from('movimientos_plan_rotacion')->join('rutas', 'rutas.id', '=', 'movimientos_plan_rotacion.ruta_id')
                ->whereColumn('movimientos_plan_rotacion.plan_id', 'planes_rotacion_ruta.id');

            if (! $alcance->total) {
                $q->whereIn('rutas.sucursal_id', FiltroAlcance::sucursales($alcance));
            }
        });

        if ($request->filled('estado')) {
            $consulta->where('estado', (string) $request->input('estado'));
        }

        $pagina = $consulta->cursorPaginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (PlanRotacionRuta $p) => $this->presentar($p, false))->all(),
            'meta' => ['siguiente_cursor' => $pagina->nextCursor()?->encode()],
        ]);
    }

    public function store(Request $request, ServicioRotaciones $servicio): JsonResponse
    {
        $datos = $request->validate([
            'fecha_efectiva' => ['required', 'date'],
            'motivo' => ['required', 'string', 'max:500'],
            'permite_sin_asignar' => ['sometimes', 'boolean'],
            'movimientos' => ['required', 'array', 'min:1', 'max:2000'],
            'movimientos.*.ruta_uuid' => ['required', 'uuid', 'distinct'],
            'movimientos.*.gestor_entrante_uuid' => ['present', 'nullable', 'uuid'],
        ]);
        $actor = $this->usuario($request);
        $movimientos = [];

        foreach ($datos['movimientos'] as $m) {
            $ruta = $this->buscar(Ruta::class, $m['ruta_uuid']);
            $this->autorizador->verificar($actor, Permisos::ROTACION_CREAR, $ruta->ambito());
            $movimientos[] = [
                'ruta_id' => $ruta->id,
                'gestor_entrante_id' => $m['gestor_entrante_uuid'] === null ? null : User::query()->where('uuid', $m['gestor_entrante_uuid'])->firstOrFail()->id,
            ];
        }

        $plan = $servicio->crear($movimientos, CarbonImmutable::parse($datos['fecha_efectiva']), $datos['motivo'], (bool) ($datos['permite_sin_asignar'] ?? false), $actor);

        return response()->json(['data' => $this->presentar($plan, true)], 201);
    }

    public function show(Request $request, string $plan): JsonResponse
    {
        $modelo = $this->planAutorizado($request, $plan, Permisos::ROTACION_VER);

        return response()->json(['data' => $this->presentar($modelo, true)]);
    }

    public function validar(Request $request, string $plan, ServicioRotaciones $servicio): JsonResponse
    {
        $modelo = $this->planAutorizado($request, $plan, Permisos::ROTACION_VALIDAR);
        $resultado = $servicio->validar($modelo, $this->usuario($request));

        $cuerpo = ['data' => $this->presentar($modelo->refresh(), true), 'validacion' => $resultado];
        if (! $resultado['valido']) {
            // Sobre de error estándar (docs/api.md, "Errores") sin perder data/validacion.
            $mensajes = array_values(array_unique(array_map(fn (array $e) => self::MENSAJES_VALIDACION[$e['codigo'] ?? ''] ?? 'Hay un problema con una de las rutas del plan.', $resultado['errores'])));
            $cuerpo['error'] = [
                'codigo' => 'rotacion_invalida',
                'mensaje' => 'El plan de rotación no se puede autorizar todavía: '.implode(' ', $mensajes),
                'detalles' => ['errores' => $resultado['errores'], 'advertencias' => $resultado['advertencias']],
                'errores' => ['movimientos' => $mensajes],
                'id_correlacion' => Correlacion::id(),
            ];
        }

        return response()->json($cuerpo, $resultado['valido'] ? 200 : 422);
    }

    public function autorizarPlan(Request $request, string $plan, ServicioRotaciones $servicio): JsonResponse
    {
        $modelo = $this->buscar(PlanRotacionRuta::class, $plan);
        $actor = $this->usuario($request);

        foreach ($this->rutasDelPlan($modelo) as $ruta) {
            $this->autorizador->verificarAprobacion($actor, $modelo->creado_por, Permisos::ROTACION_AUTORIZAR, $ruta->ambito());
        }

        return response()->json(['data' => $this->presentar($servicio->autorizar($modelo, $actor), true)]);
    }

    public function cancelar(Request $request, string $plan, ServicioRotaciones $servicio): JsonResponse
    {
        $modelo = $this->planAutorizado($request, $plan, Permisos::ROTACION_CREAR);
        $datos = $request->validate(['motivo' => ['nullable', 'string', 'max:300']]);

        return response()->json(['data' => $this->presentar($servicio->cancelar($modelo, $this->usuario($request), $datos['motivo'] ?? null), true)]);
    }

    /**
     * Ejecuta (Idempotency-Key obligatoria). 200 si terminó en línea; 202 si quedó en la cola
     * 'operaciones' (consultar /progreso). Repetir la solicitud devuelve el estado actual del plan.
     */
    public function ejecutar(Request $request, string $plan, ServicioRotaciones $servicio, Idempotencia $idempotencia): JsonResponse
    {
        $modelo = $this->planAutorizado($request, $plan, Permisos::ROTACION_EJECUTAR);
        $actor = $this->usuario($request);
        $clave = trim((string) $request->header('Idempotency-Key', ''));

        if ($clave === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }

        $enLinea = false;
        $resultado = $idempotencia->ejecutar('rutas.rotacion.'.$modelo->uuid, $clave, ['plan' => $modelo->uuid], function () use ($servicio, $modelo, $actor, &$enLinea) {
            $enLinea = $servicio->solicitarEjecucion($modelo, $actor);

            return new ResultadoOperacion(['plan' => $modelo->uuid], 'plan_rotacion_ruta', $modelo->id);
        }, $actor->id);

        if ($enLinea && ! $resultado->repetida) {
            $servicio->ejecutar($modelo->id);
        }

        $modelo->refresh();

        return response()->json(['data' => $this->presentar($modelo, true)], $modelo->estado === EstadoPlanRotacion::Ejecutando ? 202 : 200);
    }

    public function progreso(Request $request, string $plan, ServicioRotaciones $servicio): JsonResponse
    {
        $modelo = $this->planAutorizado($request, $plan, Permisos::ROTACION_VER);

        return response()->json(['data' => $servicio->progreso($modelo)])->header('Cache-Control', 'no-store');
    }

    /**
     * Historial de rutas de un colaborador (por usuario_uuid o persona_uuid del colaborador).
     */
    public function historialColaborador(Request $request, ServicioRotaciones $servicio): JsonResponse
    {
        $datos = $request->validate([
            'usuario_uuid' => ['required_without:persona_uuid', 'nullable', 'uuid'],
            'persona_uuid' => ['required_without:usuario_uuid', 'nullable', 'uuid'],
        ]);

        if (! empty($datos['usuario_uuid'])) {
            $usuarioId = (int) User::query()->where('uuid', $datos['usuario_uuid'])->firstOrFail()->id;
        } else {
            $usuarioId = (int) DB::table('colaboradores as c')->join('personas as p', 'p.id', '=', 'c.persona_id')
                ->where('c.empresa_id', $this->contexto->idRequerido())->where('p.uuid', $datos['persona_uuid'])
                ->whereNotNull('c.usuario_id')->value('c.usuario_id');

            if ($usuarioId === 0) {
                abort(404);
            }
        }

        $actor = $this->usuario($request);

        if ($actor->id !== $usuarioId || ! $this->autorizador->puede($actor, Permisos::RUTA_VER_PROPIA)) {
            $this->autorizar($request, Permisos::RUTA_VER);
        }

        return response()->json(['data' => $servicio->historialRutasDeColaborador($usuarioId)]);
    }

    private function planAutorizado(Request $request, string $uuid, string $permiso): PlanRotacionRuta
    {
        $modelo = $this->buscar(PlanRotacionRuta::class, $uuid);
        $actor = $this->usuario($request);

        foreach ($this->rutasDelPlan($modelo) as $ruta) {
            $this->autorizador->verificar($actor, $permiso, $ruta->ambito());
        }

        return $modelo;
    }

    /**
     * @return list<Ruta>
     */
    private function rutasDelPlan(PlanRotacionRuta $plan): array
    {
        return array_values(Ruta::query()->whereIn('id', $plan->movimientos()->pluck('ruta_id'))->get()->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function presentar(PlanRotacionRuta $p, bool $detalle): array
    {
        $uuid = fn (?int $id) => $id === null ? null : (string) DB::table('users')->where('id', $id)->value('uuid');
        $datos = [
            'uuid' => $p->uuid,
            'folio' => $p->folio,
            'estado' => $p->estado->value,
            'fecha_efectiva' => $p->fecha_efectiva->toIso8601String(),
            'motivo' => $p->motivo,
            'permite_sin_asignar' => $p->permite_sin_asignar,
            'total' => $p->total,
            'procesados' => $p->procesados,
            'error' => $p->error,
            'creado_por_uuid' => $uuid($p->creado_por),
            'autorizado_por_uuid' => $uuid($p->autorizado_por),
            'autorizado_en' => $p->autorizado_en?->toIso8601String(),
            'ejecutado_en' => $p->ejecutado_en?->toIso8601String(),
        ];

        if ($detalle) {
            $datos['validacion'] = $p->resultado_validacion;
            $datos['movimientos'] = $p->movimientos()->orderByRaw('orden NULLS LAST, id')->get()->map(fn (MovimientoPlanRotacion $m) => [
                'ruta_uuid' => (string) DB::table('rutas')->where('id', $m->ruta_id)->value('uuid'),
                'gestor_saliente_uuid' => $uuid($m->gestor_saliente_id),
                'gestor_entrante_uuid' => $uuid($m->gestor_entrante_id),
                'orden' => $m->orden,
                'ejecutado_en' => $m->ejecutado_en?->toIso8601String(),
            ])->all();
        }

        return $datos;
    }
}
