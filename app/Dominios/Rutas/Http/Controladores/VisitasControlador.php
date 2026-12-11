<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Http\Controladores;

use App\Dominios\Rutas\Enums\EstadoVisita;
use App\Dominios\Rutas\Enums\ResultadoVisita;
use App\Dominios\Rutas\Enums\TipoEvidencia;
use App\Dominios\Rutas\Enums\TipoVisita;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Http\Recursos\PresentadorRutas as P;
use App\Dominios\Rutas\Modelos\Evidencia;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Modelos\VisitaCampo;
use App\Dominios\Rutas\Permisos;
use App\Dominios\Rutas\Servicios\ConfiguracionRutas;
use App\Dominios\Rutas\Servicios\ConsultasCampo;
use App\Dominios\Rutas\Servicios\ServicioEvidencias;
use App\Dominios\Rutas\Servicios\ServicioVisitas;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Visitas de campo (registro idempotente por uuid del dispositivo, planeación, consulta) y evidencias.
 */
final class VisitasControlador extends ControladorDominioRutas
{
    public function index(Request $request): JsonResponse
    {
        $usuario = $this->usuario($request);
        $consulta = VisitaCampo::query()->orderByDesc('id');

        if ($request->boolean('propias') || ! $this->autorizador->puede($usuario, Permisos::VISITA_VER)) {
            $this->autorizar($request, Permisos::VISITA_REGISTRAR);
            $consulta->where('usuario_id', $usuario->id);
        } else {
            ConsultasCampo::filtrarAlcance($consulta, $this->alcance($request, Permisos::VISITA_VER), 'visitas_campo');
        }

        if ($request->filled('estado')) {
            $consulta->where('estado', (string) $request->input('estado'));
        }

        if ($request->filled('jornada_uuid')) {
            $consulta->where('jornada_id', $this->idPorUuid('jornadas_campo', $request->input('jornada_uuid')));
        }

        if ($request->filled('ruta_uuid')) {
            $consulta->where('ruta_id', $this->idPorUuid('rutas', $request->input('ruta_uuid')));
        }

        $pagina = $consulta->cursorPaginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (VisitaCampo $v) => P::visita($v))->all(),
            'meta' => ['siguiente_cursor' => $pagina->nextCursor()?->encode()],
        ]);
    }

    /**
     * Registro (online u offline). Idempotente por `uuid` generado en el dispositivo.
     */
    public function store(Request $request, ServicioVisitas $servicio): JsonResponse
    {
        $datos = $request->validate([
            'uuid' => ['required', 'uuid'],
            'estado' => ['nullable', Rule::in([EstadoVisita::Realizada->value, EstadoVisita::NoRealizada->value])],
            'tipo' => ['nullable', Rule::enum(TipoVisita::class)],
            'resultado' => ['required', Rule::enum(ResultadoVisita::class)],
            'notas' => ['nullable', 'string', 'max:2000'],
            'jornada_uuid' => ['nullable', 'uuid'],
            'ruta_uuid' => ['nullable', 'uuid'],
            'punto_ruta_uuid' => ['nullable', 'uuid'],
            'cliente_uuid' => ['nullable', 'uuid'],
            'domicilio_uuid' => ['nullable', 'uuid'],
            'referencia_tipo' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/', 'required_with:referencia_id'],
            'referencia_id' => ['nullable', 'integer', 'min:1', 'required_with:referencia_tipo'],
            'latitud' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitud'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitud'],
            'precision_metros' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'simulada' => ['nullable', 'boolean'],
            'offline' => ['nullable', 'boolean'],
            'lote_sincronizacion' => ['nullable', 'uuid'],
            'capturado_en' => ['required', 'date', 'before_or_equal:'.now()->addMinutes(5)->toIso8601String()],
        ]);
        $usuario = $this->usuario($request);
        $ruta = isset($datos['ruta_uuid']) ? $this->buscar(Ruta::class, $datos['ruta_uuid']) : null;
        $jornada = isset($datos['jornada_uuid']) ? $this->buscar(JornadaCampo::class, $datos['jornada_uuid']) : null;
        $this->autorizar($request, Permisos::VISITA_REGISTRAR, match (true) {
            $jornada !== null => $this->ambitoOperativo($this->usuario($request), $jornada),
            $ruta !== null => $this->ambitoOperativo($this->usuario($request), $ruta),
            default => null,
        });

        [$visita, $repetida] = $servicio->registrar($usuario, [
            ...$datos,
            'jornada_id' => $jornada?->id,
            'ruta_id' => $ruta?->id,
            'punto_ruta_id' => $this->idPorUuid('puntos_ruta', $datos['punto_ruta_uuid'] ?? null),
            'cliente_id' => $this->idPorUuid('clientes', $datos['cliente_uuid'] ?? null),
            'domicilio_id' => $this->idPorUuid('domicilios', $datos['domicilio_uuid'] ?? null),
        ]);

        return response()->json(['data' => P::visita($visita)], $repetida ? 200 : 201);
    }

    public function planear(Request $request, ServicioVisitas $servicio): JsonResponse
    {
        $datos = $request->validate([
            'gestor_uuid' => ['required', 'uuid'],
            'sucursal_uuid' => ['required_without:ruta_uuid', 'nullable', 'uuid'],
            'ruta_uuid' => ['nullable', 'uuid'],
            'punto_ruta_uuid' => ['nullable', 'uuid'],
            'cliente_uuid' => ['nullable', 'uuid'],
            'domicilio_uuid' => ['nullable', 'uuid'],
            'tipo' => ['nullable', Rule::enum(TipoVisita::class)],
            'programada_para' => ['required', 'date_format:Y-m-d'],
            'ventana_inicio' => ['nullable', 'date_format:H:i'],
            'ventana_fin' => ['nullable', 'date_format:H:i', 'after:ventana_inicio'],
            'referencia_tipo' => ['nullable', 'string', 'max:40', 'regex:/^[a-z_]+$/', 'required_with:referencia_id'],
            'referencia_id' => ['nullable', 'integer', 'min:1', 'required_with:referencia_tipo'],
            'notas' => ['nullable', 'string', 'max:2000'],
        ]);
        $ruta = isset($datos['ruta_uuid']) ? $this->buscar(Ruta::class, $datos['ruta_uuid']) : null;
        $sucursalId = $ruta !== null ? $ruta->sucursal_id : $this->idPorUuid('sucursales', $datos['sucursal_uuid'] ?? null);
        $actor = $this->autorizar($request, Permisos::VISITA_PLANEAR, $ruta?->ambito() ?? new AmbitoOperacion($this->contexto->idRequerido(), sucursalId: $sucursalId));
        $gestor = User::query()->where('uuid', $datos['gestor_uuid'])->firstOrFail();

        $visita = $servicio->planear($gestor, [
            ...$datos,
            'sucursal_id' => $sucursalId,
            'ruta_id' => $ruta?->id,
            'punto_ruta_id' => $this->idPorUuid('puntos_ruta', $datos['punto_ruta_uuid'] ?? null),
            'cliente_id' => $this->idPorUuid('clientes', $datos['cliente_uuid'] ?? null),
            'domicilio_id' => $this->idPorUuid('domicilios', $datos['domicilio_uuid'] ?? null),
        ], $actor);

        return response()->json(['data' => P::visita($visita)], 201);
    }

    public function show(Request $request, string $visita): JsonResponse
    {
        $modelo = $this->buscar(VisitaCampo::class, $visita);
        $this->autorizarPropioOEquipo($request, $modelo->usuario_id, Permisos::VISITA_REGISTRAR, Permisos::VISITA_VER, $modelo->ambito());

        return response()->json(['data' => [
            ...P::visita($modelo),
            'evidencias' => $modelo->evidencias()->orderBy('id')->get()->map(fn (Evidencia $e) => P::evidencia($e))->all(),
        ]]);
    }

    public function evidencia(Request $request, string $visita, ServicioEvidencias $servicio, ConfiguracionRutas $config): JsonResponse
    {
        $modelo = $this->buscar(VisitaCampo::class, $visita);
        $maxKb = $config->entero($this->contexto->idRequerido(), 'rutas.evidencias.max_kb');
        $datos = $request->validate([
            'archivo' => ['required', 'file', 'mimes:'.implode(',', ServicioEvidencias::MIMES), 'max:'.$maxKb],
            'tipo' => ['nullable', Rule::enum(TipoEvidencia::class)],
            'capturado_en' => ['nullable', 'date'],
            'latitud' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitud'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitud'],
            'precision_metros' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'offline' => ['nullable', 'boolean'],
        ]);
        // Evidencia de una visita propia (incluye la de un volante en ruta cubierta): basta el permiso.
        $usuario = $this->autorizar($request, Permisos::EVIDENCIA_SUBIR, $modelo->usuario_id === $this->usuario($request)->id ? null : $modelo->ambito());

        if ($modelo->usuario_id !== $usuario->id) {
            throw new ErrorRutas('visita_ajena', 'Solo el gestor de la visita puede subir sus evidencias.', 403);
        }

        /** @var UploadedFile $archivo */
        $archivo = $datos['archivo'];
        [$evidencia, $repetida] = $servicio->guardar($modelo, $archivo, [
            'tipo' => $datos['tipo'] ?? null,
            'capturado_en' => $datos['capturado_en'] ?? null,
            'latitud' => isset($datos['latitud']) ? (float) $datos['latitud'] : null,
            'longitud' => isset($datos['longitud']) ? (float) $datos['longitud'] : null,
            'precision_metros' => isset($datos['precision_metros']) ? (float) $datos['precision_metros'] : null,
            'offline' => (bool) ($datos['offline'] ?? false),
        ], $usuario);

        return response()->json(['data' => P::evidencia($evidencia)], $repetida ? 200 : 201);
    }

    public function urlEvidencia(Request $request, string $evidencia, ServicioEvidencias $servicio, ConfiguracionRutas $config): JsonResponse
    {
        $modelo = $this->buscar(Evidencia::class, $evidencia);
        $visita = $modelo->visita;

        if ($visita === null) {
            throw new ErrorRutas('evidencia_sin_visita', 'La evidencia no pertenece a una visita de campo.', 404);
        }

        $this->autorizarPropioOEquipo($request, $visita->usuario_id, Permisos::EVIDENCIA_SUBIR, Permisos::EVIDENCIA_VER, $visita->ambito());
        $minutos = $config->entero($this->contexto->idRequerido(), 'rutas.evidencias.minutos_url_temporal');

        return response()->json(['data' => $servicio->urlTemporal($modelo, $minutos)])->header('Cache-Control', 'no-store');
    }
}
