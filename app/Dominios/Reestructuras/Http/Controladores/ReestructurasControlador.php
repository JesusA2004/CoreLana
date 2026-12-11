<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Http\Controladores;

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\TipoMovimientoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\MovimientoCredito;
use App\Dominios\Reestructuras\Acciones\AplicarReestructura;
use App\Dominios\Reestructuras\Acciones\AutorizarReestructura;
use App\Dominios\Reestructuras\Acciones\CancelarReestructura;
use App\Dominios\Reestructuras\Acciones\ConfigurarPoliticaReestructura;
use App\Dominios\Reestructuras\Acciones\CrearSolicitudReestructura;
use App\Dominios\Reestructuras\Acciones\EnviarAAutorizacion;
use App\Dominios\Reestructuras\Acciones\SimularReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Http\Recursos\SolicitudReestructuraRecurso;
use App\Dominios\Reestructuras\Modelos\PoliticaReestructura;
use App\Dominios\Reestructuras\Modelos\RegistroReestructura;
use App\Dominios\Reestructuras\Modelos\SimulacionReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Dominios\Reestructuras\Permisos;
use App\Dominios\Reestructuras\Servicios\ApoyoSolicitudes;
use App\Dominios\Reestructuras\Servicios\ConsultaRelacionesCreditos;
use App\Dominios\Reestructuras\Servicios\DocumentosReestructura;
use App\Dominios\Reestructuras\Servicios\ServicioLiquidacionesRenovacion;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Documentos\DocumentoGenerado;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * API v1 de Reestructuras. Cada acción verifica su permiso (Permisos.php) en el ámbito de la sucursal
 * del crédito principal; las operaciones que mueven saldos o crean registros usan Idempotency-Key.
 */
final class ReestructurasControlador
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ContextoEmpresa $contexto,
        private readonly Idempotencia $idempotencia,
        private readonly ApoyoSolicitudes $apoyo,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $usuario = $this->autorizarEmpresa($request, Permisos::SOLICITUD_VER);
        $q = SolicitudReestructura::query()->with('creditos', 'persona', 'simulacionVigente', 'creditoNuevo')->orderByDesc('id');
        foreach (['estado', 'tipo'] as $f) {
            if ($request->filled($f)) {
                $q->where($f, (string) $request->query($f));
            }
        }
        if ($request->filled('folio')) {
            $q->where('folio', (string) $request->query('folio'));
        }
        if ($request->filled('numero_contrato')) {
            $q->whereHas('creditos', fn ($c) => $c->where('numero_contrato', (string) $request->query('numero_contrato')));
        }
        $this->filtrarPorAlcance($q, $usuario, Permisos::SOLICITUD_VER);
        $p = $q->paginate(min(100, max(1, (int) $request->query('por_pagina', '25'))));

        return response()->json([
            'data' => collect($p->items())->map(fn (SolicitudReestructura $s) => SolicitudReestructuraRecurso::resumen($s))->all(),
            'meta' => ['total' => $p->total(), 'pagina' => $p->currentPage(), 'por_pagina' => $p->perPage()],
        ]);
    }

    public function store(Request $request, CrearSolicitudReestructura $accion): JsonResponse
    {
        $usuario = $this->usuario($request);
        $d = $request->all();

        return $this->idempotente($request, 'reestructuras.solicitud.crear', $d, function () use ($accion, $d, $usuario) {
            $s = $accion->ejecutar($d, $usuario);

            return [SolicitudReestructuraRecurso::detalle($s), $s];
        });
    }

    public function show(Request $request, string $solicitud): JsonResponse
    {
        $s = $this->apoyo->buscar($solicitud);
        $this->permitir($request, Permisos::SOLICITUD_VER, $s);

        return response()->json(['data' => SolicitudReestructuraRecurso::detalle($s)]);
    }

    public function simular(Request $request, string $solicitud, SimularReestructura $accion): JsonResponse
    {
        $s = $this->apoyo->buscar($solicitud);
        $sim = $accion->ejecutar($s, $request->all(), $this->usuario($request));

        return response()->json(['data' => SolicitudReestructuraRecurso::simulacion($sim, true) + ['solicitud' => SolicitudReestructuraRecurso::resumen($s->refresh())]], 201);
    }

    public function simulaciones(Request $request, string $solicitud): JsonResponse
    {
        $s = $this->apoyo->buscar($solicitud);
        $this->permitir($request, Permisos::SOLICITUD_VER, $s);
        $sims = SimulacionReestructura::query()->where('solicitud_reestructura_id', $s->id)->orderBy('numero')->get();

        return response()->json(['data' => $sims->map(fn ($x) => SolicitudReestructuraRecurso::simulacion($x, true))->all()]);
    }

    public function enviar(Request $request, string $solicitud, EnviarAAutorizacion $accion): JsonResponse
    {
        $s = $accion->ejecutar($this->apoyo->buscar($solicitud), $this->usuario($request));

        return response()->json(['data' => SolicitudReestructuraRecurso::detalle($s)]);
    }

    public function autorizar(Request $request, string $solicitud, AutorizarReestructura $accion): JsonResponse
    {
        $d = $request->validate(['comentario' => ['nullable', 'string', 'max:1000']]);
        $s = $accion->autorizar($this->apoyo->buscar($solicitud), $this->usuario($request), $d['comentario'] ?? null);

        return response()->json(['data' => SolicitudReestructuraRecurso::detalle($s)]);
    }

    public function rechazar(Request $request, string $solicitud, AutorizarReestructura $accion): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:1000']]);
        $s = $accion->rechazar($this->apoyo->buscar($solicitud), $this->usuario($request), $d['motivo']);

        return response()->json(['data' => SolicitudReestructuraRecurso::detalle($s)]);
    }

    public function cancelar(Request $request, string $solicitud, CancelarReestructura $accion): JsonResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:1000']]);
        $s = $accion->ejecutar($this->apoyo->buscar($solicitud), $this->usuario($request), $d['motivo']);

        return response()->json(['data' => SolicitudReestructuraRecurso::detalle($s)]);
    }

    public function aplicar(Request $request, string $solicitud, AplicarReestructura $accion): JsonResponse
    {
        $d = $request->validate([
            'credito_nuevo' => ['nullable', 'uuid'],
            'solicitud_credito' => ['nullable', 'uuid'],
        ]);
        $s = $this->apoyo->buscar($solicitud);
        $usuario = $this->usuario($request);

        return $this->idempotente($request, 'reestructuras.solicitud.aplicar', $d + ['solicitud' => $s->uuid], function () use ($accion, $s, $usuario, $d) {
            $r = $accion->ejecutar($s, $usuario, $d);

            return [['resultado' => $r, 'solicitud' => SolicitudReestructuraRecurso::resumen($s->refresh())], $s];
        });
    }

    public function liquidacion(Request $request, string $solicitud, ServicioLiquidacionesRenovacion $servicio): JsonResponse
    {
        $s = $this->apoyo->buscar($solicitud);
        $this->permitir($request, Permisos::LIQUIDACION_COTIZAR, $s);
        $d = $request->validate(['fecha' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json(['data' => $servicio->cotizacionesParaRenovacion($s->uuid, $d['fecha'] ?? null)->aArreglo()]);
    }

    public function convenio(Request $request, string $solicitud, DocumentosReestructura $documentos): JsonResponse
    {
        $s = $this->apoyo->buscar($solicitud);
        $usuario = $this->permitir($request, Permisos::CONVENIO_PDF, $s);

        return response()->json(['data' => $this->documento($documentos->convenio($s, $usuario->id))], 201);
    }

    public function simulacionPdf(Request $request, string $solicitud, string $simulacion, DocumentosReestructura $documentos): JsonResponse
    {
        $s = $this->apoyo->buscar($solicitud);
        $usuario = $this->permitir($request, Permisos::SIMULACION_PDF, $s);
        /** @var SimulacionReestructura|null $sim */
        $sim = SimulacionReestructura::query()->where('solicitud_reestructura_id', $s->id)->where('uuid', $simulacion)->first();
        if ($sim === null) {
            throw ErrorReestructura::noEncontrada('Simulación');
        }

        return response()->json(['data' => $this->documento($documentos->simulacion($s, $sim, $usuario->id))], 201);
    }

    public function arbol(Request $request, string $credito, ConsultaRelacionesCreditos $consulta): JsonResponse
    {
        $c = $this->credito($credito);
        $this->autorizador->verificar($this->usuario($request), Permisos::RELACION_VER, $c->ambito());

        return response()->json(['data' => $consulta->arbol($c)]);
    }

    public function registros(Request $request, string $credito): JsonResponse
    {
        $c = $this->credito($credito);
        $this->autorizador->verificar($this->usuario($request), Permisos::REGISTRO_VER, $c->ambito());
        $regs = RegistroReestructura::query()->where('credito_id', $c->id)->orderBy('numero')->get();

        return response()->json(['data' => $regs->map(fn (RegistroReestructura $r) => [
            'uuid' => $r->uuid, 'tipo' => $r->tipo, 'numero' => $r->numero, 'fecha' => $r->fecha->toDateString(),
            'estado_credito_previo' => $r->estado_credito_previo, 'dias_atraso_previo' => $r->dias_atraso_previo,
            'saldo_previo' => (string) $r->saldo_previo, 'cartera_vencida_al_reestructurar' => $r->cartera_vencida_al_reestructurar,
            'pagos_sostenidos_requeridos' => $r->pagos_sostenidos_requeridos, 'version_condiciones_uuid' => $r->version_condiciones_uuid,
        ])->all()]);
    }

    /** Recuperación de cartera castigada: pagos recibidos después del castigo (clasificados por Créditos). */
    public function recuperacion(Request $request): JsonResponse
    {
        $usuario = $this->autorizarEmpresa($request, Permisos::RECUPERACION_VER);
        $q = Credito::query()->where('estado', EstadoCredito::Castigado->value)->orderBy('castigado_en');
        $this->filtrarPorAlcance($q, $usuario, Permisos::RECUPERACION_VER);
        $creditos = $q->limit(500)->get();
        $pagos = MovimientoCredito::query()->whereIn('credito_id', $creditos->pluck('id')->all())->where('tipo', TipoMovimientoCredito::Pago->value)
            ->whereNull('movimiento_reversado_id')->get(['credito_id', 'monto_aplicado', 'registrado_en', 'fecha_valor']);

        return response()->json(['data' => $creditos->map(function (Credito $c) use ($pagos) {
            $total = '0.00';
            foreach ($pagos->where('credito_id', $c->id) as $m) {
                if ($c->castigado_en !== null && $m->registrado_en->greaterThanOrEqualTo($c->castigado_en)) {
                    $total = (string) Decimal::monto($total)->plus($m->monto_aplicado);
                }
            }

            return ['credito_uuid' => $c->uuid, 'numero_contrato' => $c->numero_contrato, 'castigado_en' => $c->castigado_en?->toIso8601String(), 'recuperado' => $total];
        })->all()]);
    }

    public function politica(Request $request): JsonResponse
    {
        $this->autorizarEmpresa($request, Permisos::POLITICA_VER);

        return response()->json(['data' => $this->politicaArreglo(PoliticaReestructura::vigente())]);
    }

    public function configurarPolitica(Request $request, ConfigurarPoliticaReestructura $accion): JsonResponse
    {
        return response()->json(['data' => $this->politicaArreglo($accion->ejecutar($request->all(), $this->usuario($request)))]);
    }

    /** @return array<string, mixed> */
    private function politicaArreglo(PoliticaReestructura $p): array
    {
        return [
            'permite_capitalizar_intereses' => $p->permite_capitalizar_intereses,
            'permite_capitalizar_moratorios' => $p->permite_capitalizar_moratorios,
            'limite_dual_condonacion' => (string) $p->limite_dual_condonacion,
            'limite_dual_castigo' => (string) $p->limite_dual_castigo,
            'dias_minimos_castigo' => $p->dias_minimos_castigo,
            'requiere_evaluacion_riesgo' => $p->requiere_evaluacion_riesgo,
            'ratio_capacidad_pago' => (string) $p->ratio_capacidad_pago,
            'pagos_sostenidos_requeridos' => $p->pagos_sostenidos_requeridos,
            'clausulas_convenio' => $p->clausulas_convenio ?? PoliticaReestructura::CLAUSULAS_POR_OMISION,
            'marcadores' => DocumentosReestructura::MARCADORES,
        ];
    }

    /** @return array<string, mixed> */
    private function documento(DocumentoGenerado $d): array
    {
        return ['uuid' => $d->uuid, 'tipo' => $d->tipo, 'hash_sha256' => $d->hash_sha256, 'tamano_bytes' => $d->tamano_bytes, 'generado_en' => $d->generado_en->toIso8601String()];
    }

    private function usuario(Request $request): User
    {
        $u = $request->user();

        return $u instanceof User ? $u : throw new HttpException(401, 'No autenticado.');
    }

    private function permitir(Request $request, string $permiso, SolicitudReestructura $s): User
    {
        $u = $this->usuario($request);
        $this->autorizador->verificar($u, $permiso, $s->ambito());

        return $u;
    }

    private function autorizarEmpresa(Request $request, string $permiso): User
    {
        $u = $this->usuario($request);
        $this->autorizador->verificar($u, $permiso, AmbitoOperacion::empresa($this->contexto->idRequerido()));

        return $u;
    }

    private function credito(string $uuid): Credito
    {
        /** @var Credito|null $c */
        $c = Credito::query()->where('uuid', $uuid)->first();

        return $c ?? throw ErrorReestructura::noEncontrada('Crédito');
    }

    /** @param  Builder<covariant Model>  $q */
    private function filtrarPorAlcance(Builder $q, User $usuario, string $permiso): void
    {
        if (! $this->autorizador instanceof AutorizadorCoreLana) {
            return;
        }
        $a = $this->autorizador->alcance($usuario, $permiso);
        if ($a->total) {
            return;
        }
        $q->whereIn('sucursal_id', $a->sucursales !== [] ? $a->sucursales : [0]);
    }

    /**
     * @param  array<string, mixed>  $contenido
     * @param  Closure(): array{0: array<string, mixed>, 1: Model}  $operacion
     */
    private function idempotente(Request $request, string $alcance, array $contenido, Closure $operacion): JsonResponse
    {
        $clave = trim((string) $request->header('Idempotency-Key', ''));
        if ($clave === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }
        $r = $this->idempotencia->ejecutar($alcance, $clave, $contenido, function () use ($operacion) {
            [$respuesta, $modelo] = $operacion();

            return new ResultadoOperacion(['data' => $respuesta], $modelo->getMorphClass(), (int) $modelo->getKey());
        }, $this->usuario($request)->id);

        return response()->json($r->respuesta, $r->repetida ? 200 : 201);
    }
}
