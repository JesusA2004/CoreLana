<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Http\Controladores;

use App\Dominios\Sincronizacion\Enums\EstadoOperacionOffline;
use App\Dominios\Sincronizacion\Modelos\IntentoOperacionOffline;
use App\Dominios\Sincronizacion\Modelos\OperacionOffline;
use App\Dominios\Sincronizacion\Permisos;
use App\Dominios\Sincronizacion\Servicios\ConfiguracionSincronizacion;
use App\Dominios\Sincronizacion\Servicios\ServicioRevisiones;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * API del supervisor: operaciones offline (por omisión en revisión) de su ámbito, detalle, resolución,
 * estadísticas por gestor y día, y configuración del protocolo.
 */
final class RevisionesControlador extends ControladorSincronizacion
{
    public function index(Request $request): JsonResponse
    {
        $alcance = $this->alcance($request, Permisos::REVISION_VER);
        $request->validate([
            'estado' => ['nullable', Rule::enum(EstadoOperacionOffline::class)],
            'tipo' => ['nullable', 'string', 'max:40'],
            'gestor_uuid' => ['nullable', 'uuid'],
            'sucursal_uuid' => ['nullable', 'uuid'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
        ]);

        $consulta = OperacionOffline::query()->with('usuario')
            ->where('estado', (string) $request->input('estado', EstadoOperacionOffline::EnRevision->value))
            ->orderByDesc('id');
        ServicioRevisiones::filtrarAlcance($consulta, $alcance);

        if ($request->filled('tipo')) {
            $consulta->where('tipo', (string) $request->input('tipo'));
        }
        if ($request->filled('gestor_uuid')) {
            $consulta->whereIn('usuario_id', DB::table('users')->where('uuid', (string) $request->input('gestor_uuid'))->select('id'));
        }
        if ($request->filled('sucursal_uuid')) {
            $consulta->whereIn('sucursal_id', DB::table('sucursales')->where('empresa_id', $this->contexto->idRequerido())->where('uuid', (string) $request->input('sucursal_uuid'))->select('id'));
        }
        if ($request->filled('desde')) {
            $consulta->where('capturado_en', '>=', CarbonImmutable::parse((string) $request->input('desde')));
        }
        if ($request->filled('hasta')) {
            $consulta->where('capturado_en', '<', CarbonImmutable::parse((string) $request->input('hasta')));
        }

        $pagina = $consulta->cursorPaginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (OperacionOffline $o) => $this->presentar($o, false))->all(),
            'meta' => ['siguiente_cursor' => $pagina->nextCursor()?->encode()],
        ]);
    }

    public function show(Request $request, string $operacion): JsonResponse
    {
        $op = OperacionOffline::query()->where('uuid', $operacion)->firstOrFail();
        $this->autorizar($request, Permisos::REVISION_VER, $this->ambito($op));

        return response()->json(['data' => [
            ...$this->presentar($op, true),
            'intentos_registrados' => $op->intentosRegistrados()->orderBy('id')->get()->map(fn (IntentoOperacionOffline $i) => [
                'numero' => $i->numero,
                'resultado' => $i->resultado,
                'estado_anterior' => $i->estado_anterior,
                'estado_nuevo' => $i->estado_nuevo,
                'detalle' => $i->detalle,
                'actor_uuid' => $i->actor_id === null ? null : (string) DB::table('users')->where('id', $i->actor_id)->value('uuid'),
                'ocurrido_en' => $i->ocurrido_en->toIso8601String(),
            ])->all(),
        ]])->header('Cache-Control', 'no-store');
    }

    public function resolver(Request $request, string $operacion, ServicioRevisiones $servicio): JsonResponse
    {
        $op = OperacionOffline::query()->where('uuid', $operacion)->firstOrFail();
        $actor = $this->usuario($request);
        // Segregación: nadie resuelve sus propias operaciones.
        $this->autorizador->verificarAprobacion($actor, $op->usuario_id, Permisos::REVISION_RESOLVER, $this->ambito($op));
        $datos = $request->validate([
            'accion' => ['required', Rule::in(['resolver', 'reprocesar'])],
            'motivo' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $op = $servicio->resolver($op, $actor, $datos['accion'], $datos['motivo']);

        return response()->json(['data' => $this->presentar($op, false)]);
    }

    public function estadisticas(Request $request, ServicioRevisiones $servicio): JsonResponse
    {
        $alcance = $this->alcance($request, Permisos::ESTADISTICA_VER);
        $datos = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'gestor_uuid' => ['nullable', 'uuid'],
        ]);
        $zona = (string) (DB::table('empresas')->where('id', $this->contexto->idRequerido())->value('zona_horaria') ?: 'UTC');
        $hoy = CarbonImmutable::now($zona)->startOfDay();
        $desde = isset($datos['desde']) ? CarbonImmutable::parse($datos['desde'], $zona) : $hoy->subDays(6);
        $hasta = (isset($datos['hasta']) ? CarbonImmutable::parse($datos['hasta'], $zona) : $hoy)->addDay();
        $usuarioId = isset($datos['gestor_uuid']) ? DB::table('users')->where('uuid', $datos['gestor_uuid'])->value('id') : null;

        return response()->json(['data' => $servicio->estadisticas($alcance, $desde, $hasta, $usuarioId === null ? null : (int) $usuarioId, $zona)]);
    }

    public function configuracion(Request $request, ConfiguracionSincronizacion $config): JsonResponse
    {
        $this->autorizar($request, Permisos::CONFIGURACION_VER);

        return response()->json(['data' => $config->todas($this->contexto->idRequerido())]);
    }

    public function configurar(Request $request, ConfiguracionSincronizacion $config): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::CONFIGURACION_EDITAR);
        $reglas = [];
        foreach (ConfiguracionSincronizacion::CLAVES as $clave => $d) {
            $campo = str_replace('.', '__', $clave);
            $reglas[$campo] = match ($d[0]->value) {
                'entero' => ['sometimes', 'integer', 'min:'.($d[3] ?? 0), 'max:'.($d[4] ?? PHP_INT_MAX)],
                'lista' => ['sometimes', 'array', 'list', 'min:1'],
                default => ['sometimes', 'string', 'max:40', 'regex:/^\d+(\.\d+){0,3}$/'],
            };
            if ($d[0]->value === 'lista') {
                $reglas[$campo.'.*'] = ['string', 'regex:/^[a-z][a-z0-9_]{0,39}$/'];
            }
        }

        $entrada = [];
        foreach ((array) $request->input('configuracion', []) as $clave => $valor) {
            $entrada[str_replace('.', '__', (string) $clave)] = $valor;
        }
        $validados = validator($entrada, $reglas)->validate();
        $empresaId = $this->contexto->idRequerido();

        DB::transaction(function () use ($validados, $config, $empresaId, $usuario): void {
            foreach ($validados as $campo => $valor) {
                if (str_contains((string) $campo, '.')) {
                    continue;
                }
                $clave = str_replace('__', '.', (string) $campo);
                $config->establecer($empresaId, $clave, is_array($valor) ? array_values($valor) : (is_numeric($valor) && ConfiguracionSincronizacion::CLAVES[$clave][0]->value === 'entero' ? (int) $valor : $valor), $usuario->id);
            }
        });

        return response()->json(['data' => $config->todas($empresaId)]);
    }

    private function ambito(OperacionOffline $op): AmbitoOperacion
    {
        return new AmbitoOperacion($op->empresa_id, sucursalId: $op->sucursal_id);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentar(OperacionOffline $o, bool $conCarga): array
    {
        return [
            'uuid' => $o->uuid,
            'uuid_cliente' => $o->uuid_cliente,
            'tipo' => $o->tipo,
            'estado' => $o->estado->value,
            'gestor_uuid' => $o->usuario->uuid,
            'sucursal_uuid' => $o->sucursal_id === null ? null : (string) DB::table('sucursales')->where('id', $o->sucursal_id)->value('uuid'),
            'dispositivo_uuid' => (string) DB::table('dispositivos')->where('id', $o->dispositivo_id)->value('uuid'),
            'agrupador' => $o->agrupador,
            'secuencia' => $o->secuencia,
            'capturado_en' => $o->capturado_en->toIso8601String(),
            'recibido_en' => $o->recibido_en->toIso8601String(),
            'desfase_reloj_segundos' => $o->desfase_reloj_segundos,
            'observaciones' => $o->observaciones,
            'referencias' => (object) $o->referencias,
            'intentos' => $o->intentos,
            'ultimo_error' => $o->ultimo_error,
            'aplicado_en' => $o->aplicado_en?->toIso8601String(),
            'resuelto_por_uuid' => $o->resuelto_por === null ? null : (string) DB::table('users')->where('id', $o->resuelto_por)->value('uuid'),
            'resuelto_en' => $o->resuelto_en?->toIso8601String(),
            'motivo_resolucion' => $o->motivo_resolucion,
            ...($conCarga ? ['carga' => (object) $o->carga] : []),
        ];
    }
}
