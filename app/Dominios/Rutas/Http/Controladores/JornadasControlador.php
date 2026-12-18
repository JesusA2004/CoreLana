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
use App\Dominios\Rutas\Servicios\ServicioAvisoRastreo;
use App\Dominios\Rutas\Servicios\ServicioHorarioRastreo;
use App\Dominios\Rutas\Servicios\ServicioJornadas;
use App\Dominios\Rutas\Servicios\ServicioRastreo;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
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
            'data' => P::lista($pagina->items(), fn (JornadaCampo $j) => P::jornada($j)),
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
        // Solo la estructura: cada punto se valida por separado en ServicioRastreo (un punto malo se
        // rechaza con código y el resto del lote se guarda).
        $datos = $request->validate([
            'lote' => ['nullable', 'uuid'],
            'puntos' => ['required', 'array', 'list', 'min:1', 'max:1000'],
        ], [
            'puntos.required' => 'El lote de ubicación no trae puntos.',
            'puntos.max' => 'El lote trae demasiados puntos: divídelo.',
        ]);
        $usuario = $this->autorizar($request, Permisos::RASTREO_REGISTRAR, $this->ambitoOperativo($this->usuario($request), $modelo));

        if ($modelo->usuario_id !== $usuario->id) {
            throw new ErrorRutas('jornada_ajena', 'Solo el gestor de la jornada puede enviar su rastreo.', 403);
        }

        $clave = trim((string) $request->header('Idempotency-Key', ''));

        if ($clave === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }

        /** @var list<mixed> $puntos */
        $puntos = array_values($datos['puntos']);
        $dispositivo = $this->dispositivoDelToken($request) ?? $modelo->dispositivo_id;

        $resultado = $idempotencia->ejecutar('rutas.rastreo.'.$modelo->uuid, $clave, $datos, function () use ($rastreo, $modelo, $puntos, $datos, $dispositivo) {
            $r = $rastreo->ingestar($modelo, $puntos, $datos['lote'] ?? null, $dispositivo);

            return new ResultadoOperacion(['data' => $r], 'jornada_campo', $modelo->id);
        }, $usuario->id);

        return response()->json($resultado->respuesta, $resultado->repetida ? 200 : 201);
    }

    /**
     * Estado del rastreo para la app del gestor: jornada abierta, ventana de jornada, cadencia sugerida,
     * aviso de privacidad vigente (y si ya lo aceptó) y su última posición registrada.
     */
    public function estadoRastreo(Request $request, ServicioRastreo $rastreo, ServicioAvisoRastreo $avisos, ServicioHorarioRastreo $horario): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::RASTREO_REGISTRAR);
        $empresaId = $this->contexto->idRequerido();
        /** @var JornadaCampo|null $jornada */
        $jornada = JornadaCampo::query()->with('ruta')->where('usuario_id', $usuario->id)->where('estado', EstadoJornada::Abierta->value)->first();
        $ultima = DB::table('ultimas_posiciones_rastreo')->where('empresa_id', $empresaId)->where('usuario_id', $usuario->id)
            ->first(['capturado_en', 'ultima_comunicacion_en', 'precision_metros', 'estado_app']);
        $capturado = $ultima === null ? null : CarbonImmutable::parse((string) $ultima->capturado_en);

        return response()->json(['data' => [
            'rastreo_activo' => $jornada !== null,
            'jornada' => $jornada === null ? null : P::jornada($jornada),
            'ventana' => $jornada === null ? null : $horario->resumen($jornada->ruta),
            'intervalo_sugerido_s' => $rastreo->intervalos($empresaId),
            'aviso' => $avisos->estado($usuario, $empresaId),
            'ultima_posicion' => $ultima === null ? null : [
                'capturado_en' => $capturado->toIso8601String(),
                'ultima_comunicacion_en' => CarbonImmutable::parse((string) $ultima->ultima_comunicacion_en)->toIso8601String(),
                'precision_metros' => $ultima->precision_metros,
                'estado_app' => $ultima->estado_app,
                'frescura' => $rastreo->frescura($empresaId, $capturado),
            ],
        ]])->header('Cache-Control', 'no-store');
    }

    /** Aviso de privacidad vigente del rastreo y si el usuario ya lo aceptó. */
    public function aviso(Request $request, ServicioAvisoRastreo $avisos): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::RASTREO_REGISTRAR);

        return response()->json(['data' => $avisos->estado($usuario, $this->contexto->idRequerido())]);
    }

    public function aceptarAviso(Request $request, ServicioAvisoRastreo $avisos): JsonResponse
    {
        $datos = $request->validate(['version' => ['required', 'string', 'max:30'], 'acepta' => ['required', 'accepted']], [
            'acepta.accepted' => 'Debes aceptar el aviso de ubicación de trabajo para continuar.',
        ]);
        $usuario = $this->autorizar($request, Permisos::RASTREO_REGISTRAR);
        $avisos->aceptar($usuario, $this->contexto->idRequerido(), $datos['version'], 'app', $this->dispositivoDelToken($request));

        return response()->json(['data' => $avisos->estado($usuario, $this->contexto->idRequerido())]);
    }

    public function publicarAviso(Request $request, ServicioAvisoRastreo $avisos): JsonResponse
    {
        $datos = $request->validate([
            'version' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9._-]+$/'],
            'titulo' => ['required', 'string', 'max:150'],
            'texto' => ['required', 'string', 'min:40', 'max:10000'],
            'vigente_desde' => ['nullable', 'date'],
        ]);
        $usuario = $this->autorizar($request, Permisos::AVISO_RASTREO_PUBLICAR);
        $aviso = $avisos->publicar($usuario, $datos['version'], $datos['titulo'], $datos['texto'],
            isset($datos['vigente_desde']) ? CarbonImmutable::parse((string) $datos['vigente_desde']) : null);

        return response()->json(['data' => [
            'uuid' => $aviso->uuid, 'version' => $aviso->version, 'titulo' => $aviso->titulo,
            'vigente_desde' => $aviso->vigente_desde->toIso8601String(),
        ]], 201);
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
