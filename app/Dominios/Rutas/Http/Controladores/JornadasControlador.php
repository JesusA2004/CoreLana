<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Http\Controladores;

use App\Dominios\Rutas\Enums\EstadoJornada;
use App\Dominios\Rutas\Excepciones\ErrorRutas;
use App\Dominios\Rutas\Http\Recursos\PresentadorRutas as P;
use App\Dominios\Rutas\Modelos\JornadaCampo;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Permisos;
use App\Dominios\Rutas\Servicios\ConsultasCampo;
use App\Dominios\Rutas\Servicios\ServicioJornadas;
use App\Dominios\Rutas\Servicios\ServicioRastreo;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Jornadas de campo, ingesta de puntos de rastreo, posiciones en vivo y recorridos.
 *
 * Privacidad: el rastreo solo se acepta en la jornada PROPIA y abierta; la posición en vivo solo se
 * expone para jornadas abiertas; ver ubicaciones o recorridos de terceros se audita.
 */
final class JornadasControlador extends ControladorDominioRutas
{
    public function __construct(
        AutorizadorCoreLana $autorizador,
        ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
    ) {
        parent::__construct($autorizador, $contexto);
    }

    public function index(Request $request): JsonResponse
    {
        $usuario = $this->usuario($request);
        $consulta = JornadaCampo::query()->orderByDesc('inicio_en')->orderByDesc('id');

        if ($request->boolean('propias') || ! $this->autorizador->puede($usuario, Permisos::JORNADA_VER)) {
            $this->autorizar($request, Permisos::JORNADA_VER_PROPIA);
            $consulta->where('usuario_id', $usuario->id);
        } else {
            ConsultasCampo::filtrarAlcance($consulta, $this->alcance($request, Permisos::JORNADA_VER), 'jornadas_campo');
        }

        if ($request->filled('estado')) {
            $consulta->where('estado', (string) $request->input('estado'));
        }

        if ($request->filled('ruta_uuid')) {
            $consulta->where('ruta_id', $this->idPorUuid('rutas', $request->input('ruta_uuid')));
        }

        $pagina = $consulta->cursorPaginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (JornadaCampo $j) => P::jornada($j))->all(),
            'meta' => ['siguiente_cursor' => $pagina->nextCursor()?->encode()],
        ]);
    }

    public function iniciar(Request $request, ServicioJornadas $servicio): JsonResponse
    {
        $datos = $request->validate([
            'ruta_uuid' => ['required', 'uuid'],
            'aviso_privacidad_version' => ['required', 'string', 'max:30'],
            'acepta_aviso_privacidad' => ['required', 'accepted'],
            'latitud' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitud'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitud'],
            'precision_metros' => ['nullable', 'numeric', 'min:0', 'max:999999'],
        ]);
        $ruta = $this->buscar(Ruta::class, $datos['ruta_uuid']);
        $usuario = $this->autorizar($request, Permisos::JORNADA_INICIAR, $this->ambitoOperativo($this->usuario($request), $ruta));

        $jornada = $servicio->iniciar($usuario, $ruta, [
            'aviso_privacidad_version' => $datos['aviso_privacidad_version'],
            'latitud' => isset($datos['latitud']) ? (float) $datos['latitud'] : null,
            'longitud' => isset($datos['longitud']) ? (float) $datos['longitud'] : null,
            'precision_metros' => isset($datos['precision_metros']) ? (float) $datos['precision_metros'] : null,
        ], $this->dispositivoDelToken($request));

        return response()->json(['data' => P::jornada($jornada)], 201);
    }

    /** Jornada abierta del usuario autenticado (o null). */
    public function actual(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::JORNADA_VER_PROPIA);
        $jornada = JornadaCampo::query()->where('usuario_id', $usuario->id)->where('estado', EstadoJornada::Abierta->value)->first();

        return response()->json(['data' => $jornada === null ? null : P::jornada($jornada)]);
    }

    public function show(Request $request, string $jornada): JsonResponse
    {
        $modelo = $this->buscar(JornadaCampo::class, $jornada);
        $this->autorizarPropioOEquipo($request, $modelo->usuario_id, Permisos::JORNADA_VER_PROPIA, Permisos::JORNADA_VER, $modelo->ambito());

        return response()->json(['data' => P::jornada($modelo)]);
    }

    public function cerrar(Request $request, string $jornada, ServicioJornadas $servicio): JsonResponse
    {
        $modelo = $this->buscar(JornadaCampo::class, $jornada);
        $datos = $request->validate([
            'latitud' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitud'],
            'longitud' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitud'],
            'precision_metros' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'motivo' => ['nullable', 'string', 'max:300'],
        ]);
        $usuario = $this->usuario($request);

        $actor = $usuario->id === $modelo->usuario_id
            ? $this->autorizar($request, Permisos::JORNADA_CERRAR, $this->ambitoOperativo($this->usuario($request), $modelo))
            : $this->autorizar($request, Permisos::JORNADA_CERRAR_EQUIPO, $modelo->ambito());

        if ($actor->id !== $modelo->usuario_id && trim((string) ($datos['motivo'] ?? '')) === '') {
            throw new ErrorRutas('motivo_requerido', 'Cerrar la jornada de otro gestor requiere motivo.');
        }

        $jornadaCerrada = $servicio->cerrar($modelo, $actor, [
            'latitud' => isset($datos['latitud']) ? (float) $datos['latitud'] : null,
            'longitud' => isset($datos['longitud']) ? (float) $datos['longitud'] : null,
            'precision_metros' => isset($datos['precision_metros']) ? (float) $datos['precision_metros'] : null,
            'motivo' => $datos['motivo'] ?? null,
        ]);

        return response()->json(['data' => P::jornada($jornadaCerrada)]);
    }

    /**
     * Ingesta idempotente de un lote de puntos (Idempotency-Key obligatoria).
     */
    public function puntos(Request $request, string $jornada, ServicioRastreo $rastreo, Idempotencia $idempotencia): JsonResponse
    {
        $modelo = $this->buscar(JornadaCampo::class, $jornada);
        $datos = $request->validate([
            'lote' => ['nullable', 'uuid'],
            'puntos' => ['required', 'array', 'min:1', 'max:5000'],
            'puntos.*.latitud' => ['required', 'numeric', 'between:-90,90'],
            'puntos.*.longitud' => ['required', 'numeric', 'between:-180,180'],
            'puntos.*.precision_metros' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'puntos.*.altitud' => ['nullable', 'numeric', 'between:-999999,999999'],
            'puntos.*.velocidad' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'puntos.*.rumbo' => ['nullable', 'numeric', 'between:0,360'],
            'puntos.*.origen' => ['nullable', 'in:gps,red,manual'],
            'puntos.*.simulada' => ['nullable', 'boolean'],
            'puntos.*.capturado_en' => ['required', 'date'],
            'puntos.*.bateria' => ['nullable', 'integer', 'between:0,100'],
            'puntos.*.offline' => ['nullable', 'boolean'],
        ]);
        $usuario = $this->autorizar($request, Permisos::RASTREO_REGISTRAR, $this->ambitoOperativo($this->usuario($request), $modelo));

        if ($modelo->usuario_id !== $usuario->id) {
            throw new ErrorRutas('jornada_ajena', 'Solo el gestor de la jornada puede enviar su rastreo.', 403);
        }

        $clave = trim((string) $request->header('Idempotency-Key', ''));

        if ($clave === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }

        /** @var list<array<string, mixed>> $puntos */
        $puntos = array_values($datos['puntos']);
        $dispositivo = $this->dispositivoDelToken($request) ?? $modelo->dispositivo_id;

        $resultado = $idempotencia->ejecutar('rutas.rastreo.'.$modelo->uuid, $clave, $datos, function () use ($rastreo, $modelo, $puntos, $datos, $dispositivo) {
            $r = $rastreo->ingestar($modelo, $puntos, $datos['lote'] ?? null, $dispositivo);

            return new ResultadoOperacion(['data' => $r], 'jornada_campo', $modelo->id);
        }, $usuario->id);

        return response()->json($resultado->respuesta, $resultado->repetida ? 200 : 201);
    }

    /** Última posición de las jornadas ABIERTAS del alcance (auditado). */
    public function enVivo(Request $request, ConsultasCampo $consultas): JsonResponse
    {
        $alcance = $this->alcance($request, Permisos::UBICACION_VER_EQUIPO);
        $sucursal = $request->filled('sucursal_uuid') ? $this->idPorUuid('sucursales', $request->input('sucursal_uuid')) : null;
        $posiciones = $consultas->posicionesEnVivo($alcance, $sucursal);

        DB::transaction(fn () => $this->auditoria->registrar('rutas.ubicaciones.consultadas', null, null, null, [
            'jornadas' => count($posiciones), 'sucursal_id' => $sucursal,
        ]));

        return response()->json(['data' => $posiciones])->header('Cache-Control', 'no-store');
    }

    public function recorrido(Request $request, string $jornada, ConsultasCampo $consultas): JsonResponse
    {
        $modelo = $this->buscar(JornadaCampo::class, $jornada);
        $datos = $request->validate(['tolerancia_metros' => ['nullable', 'numeric', 'min:0', 'max:500']]);
        $usuario = $this->autorizarPropioOEquipo($request, $modelo->usuario_id, Permisos::JORNADA_VER_PROPIA, Permisos::RECORRIDO_VER, $modelo->ambito());

        if ($usuario->id !== $modelo->usuario_id) {
            DB::transaction(fn () => $this->auditoria->registrar('rutas.recorrido.consultado', $modelo));
        }

        return response()->json(['data' => $consultas->recorrido($modelo, (float) ($datos['tolerancia_metros'] ?? 5))])
            ->header('Cache-Control', 'no-store');
    }
}
