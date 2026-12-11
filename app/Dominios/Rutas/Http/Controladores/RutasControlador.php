<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Http\Controladores;

use App\Dominios\Rutas\Enums\EstadoRuta;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Http\Recursos\PresentadorRutas as P;
use App\Dominios\Rutas\Modelos\HistorialAsignacionRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Permisos;
use App\Dominios\Rutas\Servicios\ConsultasCampo;
use App\Dominios\Rutas\Servicios\ResolutorCoberturaRuta;
use App\Dominios\Rutas\Servicios\ServicioRutas;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Rutas de campo: CRUD, área permitida (geocerca/corredor), gestores, paradas, historial y cobertura.
 * Ámbito de una ruta: su sucursal (y nodo).
 */
final class RutasControlador extends ControladorDominioRutas
{
    public function index(Request $request): JsonResponse
    {
        $alcance = $this->alcance($request, Permisos::RUTA_VER);
        $consulta = Ruta::query()->orderBy('id');
        ConsultasCampo::filtrarAlcance($consulta, $alcance, 'rutas');

        if ($request->filled('estado')) {
            $consulta->where('estado', (string) $request->input('estado'));
        }

        $pagina = $consulta->cursorPaginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (Ruta $r) => P::ruta($r))->all(),
            'meta' => ['siguiente_cursor' => $pagina->nextCursor()?->encode()],
        ]);
    }

    /**
     * Rutas que el usuario opera hoy (propias no suspendidas + cubiertas como volante) con paradas:
     * paquete para operar offline.
     */
    public function mias(Request $request, ResolutorCoberturaRuta $resolutor): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::RUTA_VER_PROPIA);

        return response()->json(['data' => array_map(fn (array $r) => [
            ...P::ruta($r['ruta'], true),
            'rol' => $r['rol']->value,
            'cobertura_uuid' => $r['cobertura']?->uuid,
        ], $resolutor->rutasQueOperaHoy($usuario))]);
    }

    public function store(Request $request, ServicioRutas $servicio): JsonResponse
    {
        $datos = $this->validar($request, true);
        $ambito = new AmbitoOperacion($this->contexto->idRequerido(), sucursalId: $datos['sucursal_id'], nodoId: $datos['nodo_id'] ?? null);
        $actor = $this->autorizar($request, Permisos::RUTA_CREAR, $ambito);

        $ruta = DB::transaction(function () use ($servicio, $datos, $actor, $request, $ambito): Ruta {
            $ruta = $servicio->guardar(null, $datos, $actor);

            foreach (['titular' => 'gestor_titular_uuid', 'suplente' => 'gestor_suplente_uuid'] as $rol => $campo) {
                if ($request->filled($campo)) {
                    $this->autorizar($request, Permisos::RUTA_ASIGNAR, $ambito);
                    $gestor = User::query()->where('uuid', (string) $request->input($campo))->firstOrFail();
                    $ruta = $servicio->asignarGestor($ruta, RolAsignacionRuta::from($rol), $gestor, $actor, 'alta de ruta');
                }
            }

            return $ruta;
        });

        return response()->json(['data' => P::ruta($ruta, true)], 201);
    }

    public function show(Request $request, string $ruta): JsonResponse
    {
        $modelo = $this->buscar(Ruta::class, $ruta);
        $usuario = $this->usuario($request);

        if (! ($modelo->esGestor($usuario->id) && $this->autorizador->puede($usuario, Permisos::RUTA_VER_PROPIA))) {
            $this->autorizar($request, Permisos::RUTA_VER, $modelo->ambito());
        }

        return response()->json(['data' => P::ruta($modelo, true)]);
    }

    public function update(Request $request, string $ruta, ServicioRutas $servicio): JsonResponse
    {
        $modelo = $this->buscar(Ruta::class, $ruta);
        $datos = $this->validar($request, false);
        $cambiaEstado = isset($datos['estado']) && $datos['estado'] !== $modelo->estado->value;
        $actor = $this->autorizar($request, $cambiaEstado ? Permisos::RUTA_DESACTIVAR : Permisos::RUTA_EDITAR, $modelo->ambito());

        if (isset($datos['sucursal_id']) || array_key_exists('nodo_id', $datos)) {
            $this->autorizar($request, Permisos::RUTA_EDITAR, new AmbitoOperacion($modelo->empresa_id,
                sucursalId: $datos['sucursal_id'] ?? $modelo->sucursal_id, nodoId: array_key_exists('nodo_id', $datos) ? $datos['nodo_id'] : $modelo->nodo_id));
        }

        return response()->json(['data' => P::ruta($servicio->guardar($modelo, $datos, $actor), true)]);
    }

    public function gestores(Request $request, string $ruta, ServicioRutas $servicio): JsonResponse
    {
        $modelo = $this->buscar(Ruta::class, $ruta);
        $datos = $request->validate([
            'rol' => ['required', Rule::in([RolAsignacionRuta::Titular->value, RolAsignacionRuta::Suplente->value])],
            'usuario_uuid' => ['present', 'nullable', 'uuid'],
            'motivo' => ['nullable', 'string', 'max:300'],
            'vigente_desde' => ['nullable', 'date'],
        ]);
        $actor = $this->autorizar($request, Permisos::RUTA_ASIGNAR, $modelo->ambito());
        $gestor = $datos['usuario_uuid'] === null ? null : User::query()->where('uuid', $datos['usuario_uuid'])->firstOrFail();

        $modelo = $servicio->asignarGestor($modelo, RolAsignacionRuta::from($datos['rol']), $gestor, $actor, $datos['motivo'] ?? null,
            isset($datos['vigente_desde']) ? CarbonImmutable::parse($datos['vigente_desde']) : null);

        return response()->json(['data' => P::ruta($modelo)]);
    }

    public function puntos(Request $request, string $ruta, ServicioRutas $servicio): JsonResponse
    {
        $modelo = $this->buscar(Ruta::class, $ruta);
        $datos = $request->validate([
            'puntos' => ['present', 'array', 'max:500'],
            'puntos.*.nombre' => ['nullable', 'string', 'max:150'],
            'puntos.*.cliente_uuid' => ['nullable', 'uuid'],
            'puntos.*.domicilio_uuid' => ['nullable', 'uuid'],
            'puntos.*.ventana_inicio' => ['nullable', 'date_format:H:i'],
            'puntos.*.ventana_fin' => ['nullable', 'date_format:H:i'],
            'puntos.*.dias_semana' => ['nullable', 'array'],
            'puntos.*.dias_semana.*' => ['integer', 'between:1,7'],
            'puntos.*.notas' => ['nullable', 'string', 'max:500'],
        ]);
        $this->autorizar($request, Permisos::RUTA_EDITAR, $modelo->ambito());

        $puntos = array_map(fn (array $p) => [
            'nombre' => $p['nombre'] ?? null,
            'cliente_id' => $this->idPorUuid('clientes', $p['cliente_uuid'] ?? null),
            'domicilio_id' => $this->idPorUuid('domicilios', $p['domicilio_uuid'] ?? null),
            'ventana_inicio' => $p['ventana_inicio'] ?? null,
            'ventana_fin' => $p['ventana_fin'] ?? null,
            'dias_semana' => isset($p['dias_semana']) ? array_values(array_map('intval', $p['dias_semana'])) : null,
            'notas' => $p['notas'] ?? null,
        ], array_values($datos['puntos']));

        return response()->json(['data' => P::ruta($servicio->reemplazarPuntos($modelo, $puntos), true)]);
    }

    public function historial(Request $request, string $ruta): JsonResponse
    {
        $modelo = $this->buscar(Ruta::class, $ruta);
        $this->autorizar($request, Permisos::RUTA_VER, $modelo->ambito());

        $filas = HistorialAsignacionRuta::query()->where('ruta_id', $modelo->id)->orderBy('vigente_desde')->get();

        return response()->json(['data' => $filas->map(fn (HistorialAsignacionRuta $h) => [
            'rol' => $h->rol->value,
            'usuario_uuid' => (string) DB::table('users')->where('id', $h->usuario_id)->value('uuid'),
            'vigente_desde' => $h->vigente_desde->toIso8601String(),
            'vigente_hasta' => $h->vigente_hasta?->toIso8601String(),
            'motivo' => $h->motivo,
            'cobertura_uuid' => $h->cobertura_id === null ? null : (string) DB::table('coberturas_ruta')->where('id', $h->cobertura_id)->value('uuid'),
        ])->all()]);
    }

    /**
     * "Gestor vigente" (asignación del rol pedido, por omisión titular) y "gestor operativo" (quien opera
     * la ruta en esa fecha: el volante si hay cobertura vigente; si no, el titular).
     */
    public function gestorVigente(Request $request, string $ruta, ServicioRutas $servicio, ResolutorCoberturaRuta $resolutor): JsonResponse
    {
        $modelo = $this->buscar(Ruta::class, $ruta);
        $datos = $request->validate(['fecha' => ['required', 'date'], 'rol' => ['nullable', Rule::enum(RolAsignacionRuta::class)]]);
        $this->autorizar($request, Permisos::RUTA_VER, $modelo->ambito());

        $fecha = CarbonImmutable::parse($datos['fecha']);
        $id = $servicio->gestorVigente($modelo, $fecha, RolAsignacionRuta::from($datos['rol'] ?? 'titular'));
        $operativo = $resolutor->gestorOperativo($modelo, $fecha);
        $cobertura = $resolutor->coberturaVigente($modelo, $fecha);
        $uuid = fn (?int $u) => $u === null ? null : (string) DB::table('users')->where('id', $u)->value('uuid');

        return response()->json(['data' => [
            'usuario_uuid' => $uuid($id),
            'gestor_operativo_uuid' => $uuid($operativo),
            'cobertura_uuid' => $cobertura?->uuid,
        ]]);
    }

    public function cobertura(Request $request, string $ruta, ConsultasCampo $consultas): JsonResponse
    {
        $modelo = $this->buscar(Ruta::class, $ruta);
        $datos = $request->validate(['desde' => ['required', 'date'], 'hasta' => ['required', 'date', 'after:desde']]);
        $this->autorizar($request, Permisos::RUTA_VER_COBERTURA, $modelo->ambito());

        return response()->json(['data' => $consultas->cobertura($modelo, CarbonImmutable::parse($datos['desde']), CarbonImmutable::parse($datos['hasta']))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validar(Request $request, bool $alta): array
    {
        $req = $alta ? 'required' : 'sometimes';
        $v = $request->validate([
            'clave' => [$req, 'string', 'max:40'],
            'nombre' => [$req, 'string', 'max:150'],
            'descripcion' => ['nullable', 'string', 'max:500'],
            'sucursal_uuid' => [$req, 'uuid'],
            'nodo_uuid' => ['sometimes', 'nullable', 'uuid'],
            'gestor_titular_uuid' => ['sometimes', 'nullable', 'uuid'],
            'gestor_suplente_uuid' => ['sometimes', 'nullable', 'uuid'],
            'dias_operacion' => ['sometimes', 'array', 'min:1', 'max:7'],
            'dias_operacion.*' => ['integer', 'between:1,7', 'distinct'],
            'geocerca_uuid' => ['sometimes', 'nullable', 'uuid'],
            'caja_uuid' => ['sometimes', 'nullable', 'uuid'],
            'trayecto' => ['sometimes', 'nullable', 'array', 'min:2', 'max:2000'],
            'trayecto.*' => ['array', 'size:2'],
            'trayecto.*.0' => ['numeric', 'between:-180,180'],
            'trayecto.*.1' => ['numeric', 'between:-90,90'],
            'radio_corredor_metros' => ['required_with:trayecto', 'nullable', 'numeric', 'gt:0', 'max:50000'],
            'tolerancia_metros' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'radio_visita_metros' => ['sometimes', 'numeric', 'gt:0', 'max:10000'],
            'estado' => ['sometimes', Rule::enum(EstadoRuta::class)],
        ]);

        $datos = array_intersect_key($v, array_flip(['clave', 'nombre', 'descripcion', 'dias_operacion', 'trayecto', 'radio_corredor_metros', 'tolerancia_metros', 'radio_visita_metros', 'estado']));

        if (isset($datos['dias_operacion'])) {
            $datos['dias_operacion'] = array_values(array_map('intval', $datos['dias_operacion']));
        }

        if (array_key_exists('sucursal_uuid', $v)) {
            $datos['sucursal_id'] = $this->idPorUuid('sucursales', $v['sucursal_uuid']);
        }

        if (array_key_exists('nodo_uuid', $v)) {
            $datos['nodo_id'] = $this->idPorUuid('nodos_operativos', $v['nodo_uuid']);
        }

        if (array_key_exists('caja_uuid', $v)) {
            $datos['caja_id'] = $this->idPorUuid('cajas', $v['caja_uuid']);
        }

        if (array_key_exists('geocerca_uuid', $v)) {
            $datos['geocerca_id'] = $this->idPorUuid('geocercas', $v['geocerca_uuid']);
        }

        return $datos;
    }
}
