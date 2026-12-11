<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Http\Controladores;

use App\Dominios\Cobranza\Datos\ElementoCola;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Http\Recursos\PresentadorCobranza;
use App\Dominios\Cobranza\Modelos\AsignacionTareaCobranza;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Cobranza\Servicios\ColaCobranza;
use App\Dominios\Cobranza\Servicios\ServicioTareasVolante;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Rutas\Modelos\CoberturaRuta;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Cola de cobranza (propia y de un gestor del equipo) y tareas temporales de gestores volantes.
 */
final class ColaControlador extends ControladorCobranza
{
    public function propia(Request $request, ColaCobranza $cola): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::COLA_VER_PROPIA);

        return $this->respuesta($cola->para($usuario));
    }

    public function equipo(Request $request, string $gestor, ColaCobranza $cola): JsonResponse
    {
        $gestorId = $this->usuarioId($gestor, 'gestor');
        $this->autorizar($request, Permisos::COLA_VER_EQUIPO, $this->ambitoDeUsuario($gestorId));
        /** @var User $g */
        $g = User::query()->findOrFail($gestorId);

        return $this->respuesta($cola->para($g));
    }

    public function tareas(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::TAREA_VER);
        $datos = $request->validate([
            'volante_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', 'in:vigente,revocada,vencida'],
        ]);
        $q = AsignacionTareaCobranza::query()->orderByDesc('id');
        if (isset($datos['volante_uuid'])) {
            $q->where('volante_id', $this->usuarioId($datos['volante_uuid'], 'volante_uuid'));
        }
        if (isset($datos['estado'])) {
            $q->where('estado', $datos['estado']);
        }
        $q->whereIn('credito_id', function ($s) use ($usuario): void {
            $s->select('id')->from('creditos')->where('empresa_id', $this->contexto->idRequerido());
            $this->filtrarPorAlcance($s, $usuario, Permisos::TAREA_VER, 'sucursal_id');
        });
        $pagina = $q->paginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (AsignacionTareaCobranza $t) => PresentadorCobranza::tarea($t))->all(),
            'meta' => ['total' => $pagina->total(), 'pagina' => $pagina->currentPage(), 'por_pagina' => $pagina->perPage()],
        ]);
    }

    public function asignarTareas(Request $request, ServicioTareasVolante $servicio): JsonResponse
    {
        $datos = $request->validate([
            'volante_uuid' => ['required', 'uuid'],
            'creditos' => ['required', 'array', 'min:1', 'max:500'],
            'creditos.*' => ['required', 'uuid', 'distinct'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['required', 'date'],
            'cobertura_uuid' => ['nullable', 'uuid'],
            'motivo' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $gerente = $this->usuario($request);
        /** @var User $volante */
        $volante = User::query()->findOrFail($this->usuarioId($datos['volante_uuid'], 'volante_uuid'));
        $ids = array_values(Credito::query()->whereIn('uuid', $datos['creditos'])->pluck('id')->map(fn ($v) => (int) $v)->all());
        if (count($ids) !== count($datos['creditos'])) {
            throw new ErrorCobranza('referencia_invalida', 'Uno o más créditos no existen.', ['creditos' => ['Crédito inexistente.']]);
        }
        $cobertura = null;
        if (isset($datos['cobertura_uuid'])) {
            /** @var CoberturaRuta|null $cobertura */
            $cobertura = CoberturaRuta::query()->where('uuid', $datos['cobertura_uuid'])->first();
            if ($cobertura === null) {
                throw ErrorCobranza::noEncontrado('La cobertura');
            }
        }
        $tareas = $servicio->asignar($gerente, $volante, $ids,
            isset($datos['desde']) ? CarbonImmutable::parse($datos['desde']) : CarbonImmutable::now(),
            CarbonImmutable::parse($datos['hasta']), $cobertura, $datos['motivo']);

        return response()->json(['data' => array_map(fn (AsignacionTareaCobranza $t) => PresentadorCobranza::tarea($t), $tareas)], 201);
    }

    public function revocarTarea(Request $request, string $tarea, ServicioTareasVolante $servicio): JsonResponse
    {
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:500']]);
        /** @var AsignacionTareaCobranza|null $t */
        $t = AsignacionTareaCobranza::query()->where('uuid', $tarea)->first();
        if ($t === null) {
            throw ErrorCobranza::noEncontrado('La tarea');
        }
        $usuario = $this->autorizar($request, Permisos::TAREA_ASIGNAR, Credito::query()->findOrFail($t->credito_id)->ambito());

        return response()->json(['data' => PresentadorCobranza::tarea($servicio->revocar($t, $usuario, $datos['motivo']))]);
    }

    /** @param  list<ElementoCola>  $elementos */
    private function respuesta(array $elementos): JsonResponse
    {
        return response()->json([
            'data' => array_map(fn (ElementoCola $e) => $e->aArreglo(), $elementos),
            'meta' => ['total' => count($elementos)],
        ]);
    }

    /** Ámbito de un gestor: su sucursal (primera asignación organizacional activa con sucursal). */
    private function ambitoDeUsuario(int $usuarioId): AmbitoOperacion
    {
        $sucursalId = DB::table('asignaciones_organizacionales')->where('empresa_id', $this->contexto->idRequerido())
            ->where('usuario_id', $usuarioId)->where('activa', true)->whereNotNull('sucursal_id')->orderBy('id')->value('sucursal_id');
        if ($sucursalId === null) {
            return AmbitoOperacion::empresa($this->contexto->idRequerido());
        }
        $s = DB::table('sucursales as s')->leftJoin('zonas as z', 'z.id', '=', 's.zona_id')->where('s.id', $sucursalId)->first(['s.id', 's.zona_id', 'z.region_id']);

        return new AmbitoOperacion($this->contexto->idRequerido(), $s?->region_id !== null ? (int) $s->region_id : null, $s?->zona_id !== null ? (int) $s->zona_id : null, (int) $sucursalId);
    }
}
