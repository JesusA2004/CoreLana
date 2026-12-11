<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Controladores;

use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\Periodicidad;
use App\Dominios\Comunicaciones\Http\Recursos\RecursoEjecucion;
use App\Dominios\Comunicaciones\Http\Recursos\RecursoProgramacion;
use App\Dominios\Comunicaciones\Modelos\EjecucionRecordatorio;
use App\Dominios\Comunicaciones\Modelos\ProgramacionRecordatorio;
use App\Dominios\Comunicaciones\Servicios\MotorRecordatorios;
use App\Dominios\Comunicaciones\Servicios\ServicioProgramaciones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

final class ProgramacionesControlador extends ControladorComunicaciones
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, 'comunicaciones.programacion.ver');
        $request->validate(['activa' => ['nullable', 'boolean']]);

        $consulta = ProgramacionRecordatorio::query()
            ->when($request->has('activa'), fn ($q) => $q->where('activa', $request->boolean('activa')))
            ->orderByDesc('id');

        return RecursoProgramacion::collection($consulta->cursorPaginate(50));
    }

    public function show(Request $request, string $programacion): RecursoProgramacion
    {
        $this->autorizar($request, 'comunicaciones.programacion.ver');

        return new RecursoProgramacion($this->buscar(ProgramacionRecordatorio::class, $programacion));
    }

    public function store(Request $request, ServicioProgramaciones $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.programacion.crear');
        $datos = $request->validate($this->reglas(true));
        $p = $this->ejecutar(fn () => $servicio->crear($datos, $usuario->id));

        return (new RecursoProgramacion($p))->response()->setStatusCode(201);
    }

    public function update(Request $request, string $programacion, ServicioProgramaciones $servicio): RecursoProgramacion
    {
        $usuario = $this->autorizar($request, 'comunicaciones.programacion.editar');
        $p = $this->buscar(ProgramacionRecordatorio::class, $programacion);
        $datos = $request->validate($this->reglas(false));

        return new RecursoProgramacion($this->ejecutar(fn () => $servicio->actualizar($p, $datos, $usuario->id)));
    }

    public function pausar(Request $request, string $programacion, ServicioProgramaciones $servicio): RecursoProgramacion
    {
        $usuario = $this->autorizar($request, 'comunicaciones.programacion.pausar');

        return new RecursoProgramacion($servicio->pausar($this->buscar(ProgramacionRecordatorio::class, $programacion), $usuario->id));
    }

    public function reanudar(Request $request, string $programacion, ServicioProgramaciones $servicio): RecursoProgramacion
    {
        $usuario = $this->autorizar($request, 'comunicaciones.programacion.reanudar');

        return new RecursoProgramacion($servicio->reanudar($this->buscar(ProgramacionRecordatorio::class, $programacion), $usuario->id));
    }

    public function probar(Request $request, string $programacion, MotorRecordatorios $motor): JsonResponse
    {
        $usuario = $this->autorizar($request, 'comunicaciones.programacion.probar');
        $p = $this->buscar(ProgramacionRecordatorio::class, $programacion);

        return (new RecursoEjecucion($this->ejecutar(fn () => $motor->probar($p, $usuario))))->response()->setStatusCode(201);
    }

    public function ejecuciones(Request $request, string $programacion): AnonymousResourceCollection
    {
        $this->autorizar($request, 'comunicaciones.ejecucion.ver');
        $p = $this->buscar(ProgramacionRecordatorio::class, $programacion);

        return RecursoEjecucion::collection(
            EjecucionRecordatorio::query()->where('programacion_id', $p->id)->orderByDesc('id')->cursorPaginate(50)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function reglas(bool $alta): array
    {
        $requerido = $alta ? 'required' : 'sometimes';
        $hora = 'regex:/^([01]\d|2[0-3]):[0-5]\d$/';

        return [
            'nombre' => [$requerido, 'string', 'max:150'],
            'plantilla_clave' => [$requerido, 'string', 'max:80'],
            'canales' => [$requerido, 'array', 'min:1', 'max:4'],
            'canales.*' => [Rule::enum(CanalNotificacion::class)],
            'audiencia' => [$requerido, 'array'],
            'audiencia.sucursales' => ['nullable', 'array', 'max:500'],
            'audiencia.sucursales.*' => ['uuid'],
            'audiencia.productos' => ['nullable', 'array', 'max:500'],
            'audiencia.productos.*' => ['uuid'],
            'audiencia.grupos' => ['nullable', 'array', 'max:2000'],
            'audiencia.grupos.*' => ['uuid'],
            'audiencia.segmentos' => ['nullable', 'array', 'max:50'],
            'audiencia.segmentos.*' => ['string', 'max:60'],
            'audiencia.estados_credito' => ['nullable', 'array', 'max:20'],
            'audiencia.estados_credito.*' => ['string', 'max:30'],
            'audiencia.dias_antes_vencimiento' => ['nullable', 'array', 'max:31'],
            'audiencia.dias_antes_vencimiento.*' => ['integer', 'min:0', 'max:60'],
            'audiencia.dias_despues_vencimiento' => ['nullable', 'array', 'max:31'],
            'audiencia.dias_despues_vencimiento.*' => ['integer', 'min:1', 'max:365'],
            'audiencia.atraso_minimo' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'audiencia.atraso_maximo' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'periodicidad' => [$requerido, Rule::enum(Periodicidad::class)],
            'hora' => [$requerido, $hora],
            'dia_semana' => ['nullable', 'integer', 'between:1,7'],
            'dia_mes' => ['nullable', 'integer', 'between:1,31'],
            'ventana_inicio' => ['nullable', $hora],
            'ventana_fin' => ['nullable', $hora],
            'limite_por_cliente_dia' => ['nullable', 'integer', 'between:1,20'],
            'vigente_desde' => ['nullable', 'date_format:Y-m-d'],
            'vigente_hasta' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
