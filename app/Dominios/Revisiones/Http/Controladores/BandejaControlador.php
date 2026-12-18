<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Http\Controladores;

use App\Dominios\Revisiones\Datos\AccionCaso;
use App\Dominios\Revisiones\Enums\EstadoCasoRevision;
use App\Dominios\Revisiones\Excepciones\ErrorRevision;
use App\Dominios\Revisiones\Http\Recursos\PresentadorCaso;
use App\Dominios\Revisiones\Modelos\CasoRevision;
use App\Dominios\Revisiones\Modelos\HistorialCasoRevision;
use App\Dominios\Revisiones\Permisos;
use App\Dominios\Revisiones\Servicios\IndiceCasosRevision;
use App\Dominios\Revisiones\Servicios\MetricasRevision;
use App\Dominios\Revisiones\Servicios\PoliticasSla;
use App\Dominios\Revisiones\Servicios\RegistroFuentesRevision;
use App\Dominios\Revisiones\Servicios\ServicioCasosRevision;
use App\Dominios\Revisiones\Servicios\VisibilidadBandeja;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Api\Paginacion\PaginaCursor;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * API de la bandeja de revisiones (mesa de control). Toda acción verifica su permiso; resolver y descartar
 * exigen Idempotency-Key. Identificadores públicos uuid; montos como cadena decimal.
 */
final class BandejaControlador
{
    public function __construct(
        private readonly AutorizadorCoreLana $autorizador,
        private readonly ContextoEmpresa $contexto,
        private readonly VisibilidadBandeja $visibilidad,
        private readonly Idempotencia $idempotencia,
    ) {}

    /** GET /revisiones/casos */
    public function index(Request $request): JsonResponse
    {
        $usuario = $this->usuario($request);
        $consulta = $this->filtrada($request, $this->visibilidad->consulta($usuario), $usuario)
            ->orderBy('prioridad')->orderBy('vence_en')->orderBy('id');
        $pagina = $consulta->cursorPaginate(max(1, min(100, $request->integer('por_pagina', 25))));
        $ahora = CarbonImmutable::now();

        return response()->json(PaginaCursor::conAliasCursor($pagina, collect($pagina->items())->map(fn (CasoRevision $c) => PresentadorCaso::caso($c, $ahora))->all()));
    }

    /** GET /revisiones/casos/{uuid} — caso + detalle del dueño + acciones vigentes + historial. */
    public function show(Request $request, string $caso, RegistroFuentesRevision $fuentes, ServicioCasosRevision $servicio): JsonResponse
    {
        $usuario = $this->usuario($request);
        $modelo = $this->visible($usuario, $caso);
        $fuente = $fuentes->buscar($modelo->tipo);

        return response()->json(['data' => [
            ...PresentadorCaso::caso($modelo),
            'detalle' => (object) ($fuente?->detalle($modelo->fuente_uuid) ?? []),
            'acciones' => array_map(fn (AccionCaso $a) => $a->aArreglo(), $servicio->acciones($modelo)),
            'historial' => HistorialCasoRevision::query()->where('caso_id', $modelo->id)->orderBy('id')->get()
                ->map(fn (HistorialCasoRevision $h) => PresentadorCaso::historial($h))->all(),
        ]])->header('Cache-Control', 'no-store');
    }

    /** POST /revisiones/casos/{uuid}/asignar {usuario_uuid} */
    public function asignar(Request $request, string $caso, ServicioCasosRevision $servicio): JsonResponse
    {
        $actor = $this->usuario($request);
        $d = $request->validate(['usuario_uuid' => ['required', 'uuid']]);
        $modelo = $this->visible($actor, $caso);
        /** @var User|null $asignado */
        $asignado = User::query()->where('uuid', $d['usuario_uuid'])->first();
        if ($asignado === null) {
            throw new ErrorRevision('usuario_no_encontrado', 'Usuario no encontrado.', null, 404);
        }

        return response()->json(['data' => PresentadorCaso::caso($servicio->asignar($modelo, $asignado, $actor))]);
    }

    /** POST /revisiones/casos/{uuid}/tomar */
    public function tomar(Request $request, string $caso, ServicioCasosRevision $servicio): JsonResponse
    {
        $actor = $this->usuario($request);
        $modelo = $this->buscar($caso);
        if (! $this->visibilidad->puedeVer($actor, $modelo) && ! $this->autorizador->puede($actor, Permisos::CASO_TOMAR, $modelo->ambito())) {
            throw ErrorRevision::noEncontrado();
        }

        return response()->json(['data' => PresentadorCaso::caso($servicio->tomar($modelo, $actor))]);
    }

    /** POST /revisiones/casos/{uuid}/resolver {accion, datos} — Idempotency-Key. */
    public function resolver(Request $request, string $caso, ServicioCasosRevision $servicio): JsonResponse
    {
        $actor = $this->usuario($request);
        $d = $request->validate(['accion' => ['required', 'string', 'max:60'], 'datos' => ['sometimes', 'array']]);
        $modelo = $this->buscarParaResolver($actor, $caso);
        $datos = (array) ($d['datos'] ?? []);

        return $this->idempotente($request, $actor, 'revisiones.resolver', ['caso' => $caso, 'accion' => $d['accion'], 'datos' => $datos], function () use ($servicio, $modelo, $d, $datos, $actor) {
            $r = $servicio->resolver($modelo, (string) $d['accion'], $datos, $actor);

            return [[...PresentadorCaso::caso($r['caso']), 'resuelto' => $r['resuelto'], 'resultado' => $r['resultado']->aArreglo()], $r['caso']];
        });
    }

    /** POST /revisiones/casos/{uuid}/descartar {motivo} — Idempotency-Key. */
    public function descartar(Request $request, string $caso, ServicioCasosRevision $servicio): JsonResponse
    {
        $actor = $this->usuario($request);
        $d = $request->validate(['motivo' => ['required', 'string', 'min:10', 'max:1000']]);
        $modelo = $this->buscarParaResolver($actor, $caso);

        return $this->idempotente($request, $actor, 'revisiones.descartar', ['caso' => $caso, 'motivo' => $d['motivo']], function () use ($servicio, $modelo, $d, $actor) {
            $c = $servicio->descartar($modelo, (string) $d['motivo'], $actor);

            return [PresentadorCaso::caso($c), $c];
        });
    }

    /** GET /revisiones/metricas?desde=&hasta= (fechas Y-m-d en la zona de la empresa; por omisión últimos 7 días). */
    public function metricas(Request $request, MetricasRevision $metricas): JsonResponse
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, Permisos::METRICAS_VER);
        $d = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'tipo' => ['nullable', 'string', 'max:60'],
            'sucursal_uuid' => ['nullable', 'uuid'],
        ]);
        $zona = (string) (DB::table('empresas')->where('id', $this->contexto->idRequerido())->value('zona_horaria') ?: config('app.timezone'));
        $hoy = CarbonImmutable::now($zona)->startOfDay();
        $desde = isset($d['desde']) ? CarbonImmutable::parse($d['desde'], $zona) : $hoy->subDays(6);
        $hasta = (isset($d['hasta']) ? CarbonImmutable::parse($d['hasta'], $zona) : $hoy)->addDay();

        $visibles = $this->visibilidad->consulta($usuario, Permisos::METRICAS_VER);
        if (isset($d['tipo'])) {
            $visibles->where('tipo', $d['tipo']);
        }
        if (isset($d['sucursal_uuid'])) {
            $visibles->where('sucursal_id', $this->sucursalId($d['sucursal_uuid']));
        }

        return response()->json(['data' => $metricas->calcular($visibles, $desde, $hasta)]);
    }

    /** GET /revisiones/exportar — CSV de los casos visibles con los mismos filtros del listado. */
    public function exportar(Request $request): StreamedResponse
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, Permisos::BANDEJA_EXPORTAR);
        $consulta = $this->filtrada($request, $this->visibilidad->consulta($usuario), $usuario);
        $empresaUuid = (string) DB::table('empresas')->where('id', $this->contexto->idRequerido())->value('uuid');

        return response()->streamDownload(function () use ($consulta) {
            $salida = fopen('php://output', 'wb');
            if ($salida === false) {
                return;
            }
            $ahora = CarbonImmutable::now();
            $columnas = ['uuid', 'tipo', 'estado', 'prioridad', 'motivo', 'resumen', 'monto', 'sucursal', 'generado_por_uuid', 'asignado_a_uuid',
                'ocurrido_en', 'antiguedad_minutos', 'vence_en', 'vencido', 'nivel_escalamiento', 'resuelto_por_uuid', 'resuelto_en', 'accion_resolucion', 'fuente_uuid'];
            fputcsv($salida, $columnas, ',', '"', '');
            foreach ($consulta->lazyById(500, 'id') as $c) {
                $f = PresentadorCaso::caso($c, $ahora);
                fputcsv($salida, array_map(fn (string $k) => is_bool($f[$k]) ? ($f[$k] ? 'si' : 'no') : (is_scalar($f[$k]) ? (string) $f[$k] : ''), $columnas), ',', '"', '');
            }
            fclose($salida);
        }, 'revisiones-'.$empresaUuid.'-'.CarbonImmutable::now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** GET /revisiones/tipos — fuentes registradas y su SLA vigente. */
    public function tipos(Request $request, PoliticasSla $sla): JsonResponse
    {
        $this->autorizador->verificar($this->usuario($request), Permisos::SLA_VER);

        return response()->json(['data' => $sla->todas()]);
    }

    /** PUT /revisiones/tipos/{tipo}/sla {horas_atencion, horas_escalamiento?, prioridad?, activa?} */
    public function configurarSla(Request $request, string $tipo, PoliticasSla $sla): JsonResponse
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, Permisos::SLA_EDITAR, AmbitoOperacion::empresa($this->contexto->idRequerido()));
        /** @var array{horas_atencion: int, horas_escalamiento?: int|null, prioridad?: int|null, activa?: bool|null} $d */
        $d = $request->validate([
            'horas_atencion' => ['required', 'integer', 'min:1', 'max:2160'],
            'horas_escalamiento' => ['nullable', 'integer', 'min:0', 'max:2160'],
            'prioridad' => ['nullable', 'integer', Rule::in([1, 2, 3])],
            'activa' => ['nullable', 'boolean'],
        ]);

        return response()->json(['data' => $sla->establecer($tipo, $d, $usuario)]);
    }

    /** POST /revisiones/conciliar — reconstruye el índice de la empresa (idempotente). */
    public function conciliar(Request $request, IndiceCasosRevision $indice): JsonResponse
    {
        $this->autorizador->verificar($this->usuario($request), Permisos::INDICE_CONCILIAR, AmbitoOperacion::empresa($this->contexto->idRequerido()));

        return response()->json(['data' => $indice->conciliar()]);
    }

    // ------------------------------------------------------------------ internos

    /**
     * @param  Builder<CasoRevision>  $consulta
     * @return Builder<CasoRevision>
     */
    private function filtrada(Request $request, Builder $consulta, User $usuario): Builder
    {
        $d = $request->validate([
            'estado' => ['nullable', Rule::in([...array_map(fn (EstadoCasoRevision $e) => $e->value, EstadoCasoRevision::cases()), 'vigentes', 'todos'])],
            'tipo' => ['nullable', 'string', 'max:60'],
            'sucursal_uuid' => ['nullable', 'uuid'],
            'ruta_uuid' => ['nullable', 'uuid'],
            'asignado' => ['nullable', 'string', 'max:40'],
            'vencidos' => ['nullable', 'boolean'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
            'monto_minimo' => ['nullable', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'],
            'monto_maximo' => ['nullable', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'],
            'fuente_uuid' => ['nullable', 'uuid'],
        ]);
        $estado = $d['estado'] ?? 'vigentes';
        if ($estado === 'vigentes') {
            $consulta->whereIn('estado', EstadoCasoRevision::vigentes());
        } elseif ($estado !== 'todos') {
            $consulta->where('estado', $estado);
        }
        if (isset($d['tipo'])) {
            $consulta->where('tipo', $d['tipo']);
        }
        if (isset($d['fuente_uuid'])) {
            $consulta->where('fuente_uuid', $d['fuente_uuid']);
        }
        if (isset($d['sucursal_uuid'])) {
            $consulta->where('sucursal_id', $this->sucursalId($d['sucursal_uuid']));
        }
        if (isset($d['ruta_uuid'])) {
            $consulta->where('ruta_id', (int) (DB::table('rutas')->where('empresa_id', $this->contexto->idRequerido())->where('uuid', $d['ruta_uuid'])->value('id') ?? 0));
        }
        if (isset($d['asignado'])) {
            match ($d['asignado']) {
                'yo' => $consulta->where('asignado_a', $usuario->id),
                'sin_asignar' => $consulta->whereNull('asignado_a'),
                default => $consulta->where('asignado_a', (int) (User::query()->where('uuid', $d['asignado'])->value('id') ?? 0)),
            };
        }
        if (($d['vencidos'] ?? null) !== null) {
            $consulta->where('vence_en', filter_var($d['vencidos'], FILTER_VALIDATE_BOOL) ? '<=' : '>', CarbonImmutable::now());
        }
        if (isset($d['desde'])) {
            $consulta->where('ocurrido_en', '>=', CarbonImmutable::parse($d['desde']));
        }
        if (isset($d['hasta'])) {
            $consulta->where('ocurrido_en', '<', CarbonImmutable::parse($d['hasta']));
        }
        if (isset($d['monto_minimo'])) {
            $consulta->where('monto', '>=', $d['monto_minimo']);
        }
        if (isset($d['monto_maximo'])) {
            $consulta->where('monto', '<=', $d['monto_maximo']);
        }

        return $consulta;
    }

    private function sucursalId(string $uuid): int
    {
        return (int) (DB::table('sucursales')->where('empresa_id', $this->contexto->idRequerido())->where('uuid', $uuid)->value('id') ?? 0);
    }

    private function buscar(string $uuid): CasoRevision
    {
        /** @var CasoRevision|null $caso */
        $caso = CasoRevision::query()->where('uuid', $uuid)->first();

        return $caso ?? throw ErrorRevision::noEncontrado();
    }

    /** Un caso que el usuario no ve responde 404 (no revela su existencia). */
    private function visible(User $usuario, string $uuid): CasoRevision
    {
        $caso = $this->buscar($uuid);
        if (! $this->visibilidad->puedeVer($usuario, $caso)) {
            throw ErrorRevision::noEncontrado();
        }

        return $caso;
    }

    private function buscarParaResolver(User $usuario, string $uuid): CasoRevision
    {
        $caso = $this->buscar($uuid);
        if (! $this->visibilidad->puedeVer($usuario, $caso) && ! $this->autorizador->puede($usuario, Permisos::CASO_RESOLVER, $caso->ambito())) {
            throw ErrorRevision::noEncontrado();
        }

        return $caso;
    }

    /**
     * @param  array<string, mixed>  $contenido
     * @param  Closure(): array{0: array<string, mixed>, 1: CasoRevision}  $operacion
     */
    private function idempotente(Request $request, User $usuario, string $alcance, array $contenido, Closure $operacion): JsonResponse
    {
        $clave = (string) $request->header('Idempotency-Key', '');
        if (trim($clave) === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }
        $resultado = $this->idempotencia->ejecutar($alcance, $clave, $contenido, function () use ($operacion) {
            [$respuesta, $modelo] = $operacion();

            return new ResultadoOperacion(['data' => $respuesta], $modelo->getMorphClass(), (int) $modelo->getKey());
        }, $usuario->id);

        return response()->json($resultado->respuesta, 200);
    }

    private function usuario(Request $request): User
    {
        $usuario = $request->user();
        if (! $usuario instanceof User) {
            throw new HttpException(401, 'No autenticado.');
        }

        return $usuario;
    }
}
