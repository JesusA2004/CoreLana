<?php

namespace App\Dominios\Originacion\Http\Controladores;

use App\Dominios\Fondeo\Datos\ResultadoElegibilidad;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Permisos as PermisosFondeo;
use App\Dominios\Fondeo\Servicios\AsignadorFuenteFondeo;
use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Acciones\AprobarSolicitud;
use App\Dominios\Originacion\Acciones\AutorizarExcepcionPolitica;
use App\Dominios\Originacion\Acciones\CancelarSolicitud;
use App\Dominios\Originacion\Acciones\CapturarSolicitud;
use App\Dominios\Originacion\Acciones\ConcluirInvestigacion;
use App\Dominios\Originacion\Acciones\Contraproponer;
use App\Dominios\Originacion\Acciones\DevolverAPromotor;
use App\Dominios\Originacion\Acciones\DictaminarSolicitud;
use App\Dominios\Originacion\Acciones\EditarSolicitud;
use App\Dominios\Originacion\Acciones\EnviarAComite;
use App\Dominios\Originacion\Acciones\EnviarARevision;
use App\Dominios\Originacion\Acciones\EvaluarSolicitud;
use App\Dominios\Originacion\Acciones\GenerarContrato;
use App\Dominios\Originacion\Acciones\GestionarEtiquetas;
use App\Dominios\Originacion\Acciones\MarcarListaParaDesembolso;
use App\Dominios\Originacion\Acciones\RechazarSolicitud;
use App\Dominios\Originacion\Acciones\RegistrarFirma;
use App\Dominios\Originacion\Acciones\ResponderContrapropuesta;
use App\Dominios\Originacion\Acciones\ValidarMesaControl;
use App\Dominios\Originacion\Acciones\VotarEnComite;
use App\Dominios\Originacion\Catalogos;
use App\Dominios\Originacion\Consultas\ConsultaHistorialRechazos;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\RolFirmante;
use App\Dominios\Originacion\Enums\SentidoVoto;
use App\Dominios\Originacion\Enums\TipoExcepcion;
use App\Dominios\Originacion\Http\Recursos\Presentador;
use App\Dominios\Originacion\Http\Recursos\SolicitudRecurso;
use App\Dominios\Originacion\Modelos\Contrato;
use App\Dominios\Originacion\Modelos\DevolucionSolicitud;
use App\Dominios\Originacion\Modelos\EtiquetaSolicitud;
use App\Dominios\Originacion\Modelos\HistorialEstadoSolicitud;
use App\Dominios\Originacion\Modelos\MotivoRechazo;
use App\Dominios\Originacion\Modelos\Prospecto;
use App\Dominios\Originacion\Modelos\SesionComite;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Modelos\VerificacionSolicitud;
use App\Dominios\Originacion\Permisos;
use App\Dominios\Originacion\Servicios\AmbitoSolicitud;
use App\Dominios\Originacion\Servicios\ContextoElegibilidadSolicitud;
use App\Dominios\Originacion\Servicios\ControlAprobacion;
use App\Dominios\Originacion\Servicios\SimuladorOriginacion;
use App\Dominios\Originacion\Servicios\VerificadorSolicitud;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Consentimiento;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Productos\Datos\SolicitudSimulacion;
use App\Dominios\Productos\Http\Solicitudes\DecimalCadena;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Servicios\ConsultaConfiguracionProducto;
use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use App\Dominios\Riesgos\Permisos as PermisosRiesgos;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Rendimiento\PrecargaUuids;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * API v1 de solicitudes de crédito: alta, consulta, listado con filtros y acciones de la
 * máquina de estados. Altas y decisiones (aprobar, votar, contraproponer, generar contrato,
 * registrar firma) exigen Idempotency-Key.
 */
final class SolicitudesControlador extends ControladorOriginacion
{
    private const CODIGO = 'regex:/^[a-z0-9][a-z0-9_-]{0,39}$/';

    private const ETIQUETA = 'regex:/^[a-z0-9][a-z0-9_-]{0,59}$/';

    private const RELACIONES = ['etiquetas', 'cliente', 'persona', 'producto', 'versionProducto', 'sucursal', 'nodo'];

    private const DETALLE = ['avales.persona', 'garantias', 'estudio', 'visitas', 'evaluaciones.resultadosReglas', 'dictamen', 'contrapropuestas', 'condicionesAprobadas.conceptos', 'contratos'];

    public function index(Request $request): JsonResponse
    {
        $usuario = $this->autorizarConsulta($request, Permisos::SOLICITUD_VER);
        $f = $request->validate([
            'estado' => ['sometimes', Rule::in(EstadoSolicitud::valores())],
            'subestatus' => ['sometimes', 'string', 'max:40'],
            'etiqueta' => ['sometimes', 'string', 'max:60'],
            'sucursal' => ['sometimes', 'uuid'],
            'ejecutivo' => ['sometimes', 'uuid'],
            'promotor' => ['sometimes', 'uuid'],
            'cliente' => ['sometimes', 'uuid'],
            'origen_credito' => ['sometimes', Rule::in(Catalogos::ORIGENES_CREDITO)],
            'desde' => ['sometimes', 'date_format:Y-m-d'],
            'hasta' => ['sometimes', 'date_format:Y-m-d'],
            'folio' => ['sometimes', 'string', 'max:30'],
            'numero_contrato' => ['sometimes', 'string', 'max:20'],
        ]);

        $q = SolicitudCredito::query()->with(self::RELACIONES)
            ->when(isset($f['estado']), fn ($q) => $q->where('estado', $f['estado']))
            ->when(isset($f['subestatus']), fn ($q) => $q->where('subestatus', $f['subestatus']))
            ->when(isset($f['origen_credito']), fn ($q) => $q->where('origen_credito', $f['origen_credito']))
            ->when(isset($f['folio']), fn ($q) => $q->where('folio', $f['folio']))
            ->when(isset($f['numero_contrato']), fn ($q) => $q->whereIn('id', Contrato::query()->select('solicitud_credito_id')->where('numero_contrato', 'like', mb_strtoupper((string) $f['numero_contrato']).'%')))
            ->when(isset($f['desde']), fn ($q) => $q->where('fecha_solicitud', '>=', $f['desde']))
            ->when(isset($f['hasta']), fn ($q) => $q->where('fecha_solicitud', '<=', $f['hasta']))
            ->when(isset($f['etiqueta']), fn ($q) => $q->whereIn('id', EtiquetaSolicitud::query()->select('solicitud_credito_id')->where('etiqueta', $f['etiqueta'])))
            ->when(isset($f['sucursal']), fn ($q) => $q->where('sucursal_id', $this->id(Sucursal::class, $f['sucursal'], 'sucursal')))
            ->when(isset($f['cliente']), fn ($q) => $q->where('cliente_id', $this->id(Cliente::class, $f['cliente'], 'cliente')))
            ->when(isset($f['ejecutivo']), fn ($q) => $q->where('ejecutivo_usuario_id', $this->idUsuario($f['ejecutivo'], 'ejecutivo')))
            ->when(isset($f['promotor']), fn ($q) => $q->where('promotor_usuario_id', $this->idUsuario($f['promotor'], 'promotor')))
            ->orderByDesc('id');
        $this->filtrarPorAlcance($q, $usuario, Permisos::SOLICITUD_VER, 'solicitudes_credito.sucursal_id', 'solicitudes_credito.nodo_id');

        $pagina = $q->cursorPaginate($this->porPagina($request));

        // uuid de usuarios precargados en lote (sin N+1); serializa dentro de la precarga.
        return PrecargaUuids::durante($pagina->items(), ['ejecutivo_usuario_id' => 'users', 'gestor_usuario_id' => 'users', 'analista_usuario_id' => 'users', 'capturado_por' => 'users', 'promotor_usuario_id' => 'users', 'coordinador_usuario_id' => 'users', 'fuente_fondeo_id' => 'fuentes_fondeo', 'grupo_id' => 'grupos_solidarios', 'ruta_id' => 'rutas'], fn () => SolicitudRecurso::collection($pagina)->response($request));
    }

    public function store(Request $request, CapturarSolicitud $accion): JsonResponse
    {
        $v = $request->validate([
            'cliente' => ['required', 'uuid'],
            'producto' => ['required', 'uuid'],
            'sucursal' => ['required', 'uuid'],
            'nodo' => ['sometimes', 'nullable', 'uuid'],
            'prospecto' => ['sometimes', 'nullable', 'uuid'],
            'ejecutivo' => ['sometimes', 'nullable', 'uuid'],
            'gestor' => ['sometimes', 'nullable', 'uuid'],
            'promotor' => ['sometimes', 'nullable', 'uuid'],
            'coordinador' => ['sometimes', 'nullable', 'uuid'],
            'origen_credito' => ['sometimes', Rule::in(Catalogos::ORIGENES_CREDITO)],
            'fuente_fondeo_uuid' => ['sometimes', 'nullable', 'uuid'],
            'grupo_uuid' => ['sometimes', 'nullable', 'uuid'],
            'ruta_uuid' => ['sometimes', 'nullable', 'uuid'],
            'medio_divulgacion' => ['sometimes', 'nullable', 'string', self::CODIGO],
            'subestatus' => ['sometimes', 'nullable', 'string', self::CODIGO],
            'etiquetas' => ['sometimes', 'array', 'max:20'],
            'etiquetas.*' => ['string', self::ETIQUETA],
            'monto' => ['required', DecimalCadena::monto()],
            'plazo' => ['required', 'integer:strict', 'min:1', 'max:10000'],
            'frecuencia' => ['required', Rule::enum(Frecuencia::class)],
            'periodos_gracia' => ['sometimes', 'integer:strict', 'min:0', 'max:120'],
            'destino' => ['required', Rule::in(Catalogos::DESTINOS)],
            'destino_detalle' => ['sometimes', 'nullable', 'string', 'max:500'],
            'canal' => ['required', Rule::in(Catalogos::CANALES)],
            'fecha_desembolso_estimada' => ['required', 'date_format:Y-m-d'],
            'fecha_primer_pago_estimada' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after:fecha_desembolso_estimada'],
        ]);

        $sucursalId = (int) $this->id(Sucursal::class, $v['sucursal'], 'sucursal');
        $nodoId = $this->id(NodoOperativo::class, $v['nodo'] ?? null, 'nodo');
        $usuario = $this->autorizar($request, Permisos::SOLICITUD_CREAR, AmbitoSolicitud::paraSucursal($sucursalId, $nodoId), Decimal::de($v['monto']));

        /** @var ProductoCrediticio|null $producto */
        $producto = ProductoCrediticio::query()->where('uuid', $v['producto'])->first();
        if ($producto === null) {
            $this->id(ProductoCrediticio::class, $v['producto'], 'producto');
        }

        $datos = [
            'cliente_id' => $this->id(Cliente::class, $v['cliente'], 'cliente'),
            'producto' => $producto,
            'sucursal_id' => $sucursalId,
            'nodo_id' => $nodoId,
            'prospecto_id' => $this->id(Prospecto::class, $v['prospecto'] ?? null, 'prospecto'),
            'ejecutivo_usuario_id' => $this->idUsuario($v['ejecutivo'] ?? null, 'ejecutivo'),
            'gestor_usuario_id' => $this->idUsuario($v['gestor'] ?? null, 'gestor'),
            'promotor_usuario_id' => $this->idUsuario($v['promotor'] ?? null, 'promotor'),
            'coordinador_usuario_id' => $this->idUsuario($v['coordinador'] ?? null, 'coordinador'),
        ] + $this->referencias($v) + array_intersect_key($v, array_flip([
            'origen_credito', 'medio_divulgacion', 'subestatus', 'etiquetas',
            'monto', 'plazo', 'frecuencia', 'periodos_gracia', 'destino', 'destino_detalle', 'canal', 'fecha_desembolso_estimada', 'fecha_primer_pago_estimada',
        ]));
        $datos = array_filter($datos, fn ($x) => $x !== null);

        // Verificación previa FUERA de la transacción: un rechazo queda registrado.
        $accion->prevalidar($datos, $usuario);

        return $this->idempotente($request, 'originacion.solicitud.crear', $v, function () use ($accion, $datos, $usuario) {
            $s = $accion->ejecutar($datos, $usuario);

            return [['data' => $this->presentar($s)], $s];
        });
    }

    public function show(Request $request, SolicitudCredito $solicitud): JsonResponse
    {
        $this->autorizarSolicitud($request, Permisos::SOLICITUD_VER, $solicitud);

        return response()->json(['data' => $this->presentar($solicitud, true)]);
    }

    public function update(Request $request, SolicitudCredito $solicitud, EditarSolicitud $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_EDITAR, $solicitud);
        $v = $request->validate([
            'monto' => ['sometimes', DecimalCadena::monto()],
            'plazo' => ['sometimes', 'integer:strict', 'min:1', 'max:10000'],
            'frecuencia' => ['sometimes', Rule::enum(Frecuencia::class)],
            'periodos_gracia' => ['sometimes', 'integer:strict', 'min:0', 'max:120'],
            'destino' => ['sometimes', Rule::in(Catalogos::DESTINOS)],
            'destino_detalle' => ['sometimes', 'nullable', 'string', 'max:500'],
            'fecha_desembolso_estimada' => ['sometimes', 'date_format:Y-m-d'],
            'fecha_primer_pago_estimada' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'fuente_fondeo_uuid' => ['sometimes', 'nullable', 'uuid'],
            'grupo_uuid' => ['sometimes', 'nullable', 'uuid'],
            'ruta_uuid' => ['sometimes', 'nullable', 'uuid'],
        ]);

        return $this->respuesta($accion->ejecutar($solicitud, $this->referencias($v) + $v, $usuario));
    }

    public function historial(Request $request, SolicitudCredito $solicitud): JsonResponse
    {
        $this->autorizarSolicitud($request, Permisos::SOLICITUD_VER, $solicitud);
        $filas = HistorialEstadoSolicitud::query()->where('solicitud_credito_id', $solicitud->id)->orderBy('ocurrido_en')->orderBy('id')->get();

        return response()->json(['data' => $filas->map(fn (HistorialEstadoSolicitud $h) => Presentador::historial($h))->values()->all()]);
    }

    public function verificaciones(Request $request, SolicitudCredito $solicitud): JsonResponse
    {
        $this->autorizarSolicitud($request, Permisos::SOLICITUD_VER, $solicitud);
        $filas = VerificacionSolicitud::query()->where('solicitud_credito_id', $solicitud->id)->orderBy('id')->get();

        return response()->json(['data' => $filas->map(fn (VerificacionSolicitud $v) => Presentador::verificacion($v))->values()->all()]);
    }

    /**
     * Simulación previa a la captura con la versión VIGENTE del producto (sin persistir).
     */
    public function simular(Request $request, ConsultaConfiguracionProducto $productos, VerificadorSolicitud $verificador, SimuladorOriginacion $simulador): JsonResponse
    {
        $this->autorizarConsulta($request, Permisos::SIMULACION_SIMULAR);
        $v = $request->validate([
            'producto' => ['required', 'uuid'],
            'cliente' => ['sometimes', 'nullable', 'uuid'],
            'sucursal' => ['sometimes', 'nullable', 'uuid'],
            'monto' => ['required', DecimalCadena::monto()],
            'plazo' => ['required', 'integer:strict', 'min:1', 'max:10000'],
            'frecuencia' => ['required', Rule::enum(Frecuencia::class)],
            'periodos_gracia' => ['sometimes', 'integer:strict', 'min:0', 'max:120'],
            'fecha_desembolso' => ['sometimes', 'date_format:Y-m-d'],
            'fecha_primer_pago' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        /** @var ProductoCrediticio|null $producto */
        $producto = ProductoCrediticio::query()->where('uuid', $v['producto'])->first();
        if ($producto === null) {
            $this->id(ProductoCrediticio::class, $v['producto'], 'producto');
        }
        /** @var ProductoCrediticio $producto */
        $version = $productos->versionCompleta($productos->versionVigente($producto)->id);

        $transitoria = new SolicitudCredito([
            'producto_crediticio_id' => $producto->id,
            'version_producto_id' => $version->id,
            'sucursal_id' => $this->id(Sucursal::class, $v['sucursal'] ?? null, 'sucursal'),
            'monto_solicitado' => Decimal::de($v['monto']),
            'plazo' => $v['plazo'],
            'frecuencia' => Frecuencia::from($v['frecuencia']),
            'periodos_gracia' => $v['periodos_gracia'] ?? 0,
            'fecha_desembolso_estimada' => $v['fecha_desembolso'] ?? now()->format('Y-m-d'),
            'fecha_primer_pago_estimada' => $v['fecha_primer_pago'] ?? null,
        ]);
        if (! empty($v['cliente'])) {
            /** @var Cliente $cliente */
            $cliente = Cliente::query()->findOrFail($this->id(Cliente::class, $v['cliente'], 'cliente'));
            $transitoria->forceFill(['cliente_id' => $cliente->id, 'persona_id' => $cliente->persona_id]);
            $datos = $verificador->datosSimulacion($transitoria);
        } else {
            $datos = new SolicitudSimulacion(
                monto: $transitoria->monto_solicitado,
                plazo: $transitoria->plazo,
                frecuencia: $transitoria->frecuencia,
                fechaDesembolso: DateTimeImmutable::createFromInterface($transitoria->fecha_desembolso_estimada),
                fechaPrimerPago: $transitoria->fecha_primer_pago_estimada === null ? null : DateTimeImmutable::createFromInterface($transitoria->fecha_primer_pago_estimada),
                periodosGracia: $transitoria->periodos_gracia,
                sucursalUuid: $v['sucursal'] ?? null,
            );
        }
        $resultado = $simulador->simular($version, $datos);

        return response()->json(['data' => $resultado->resumen() + [
            'advertencias_elegibilidad' => array_filter($simulador->errores($version, $datos), fn ($k) => str_starts_with((string) $k, 'cliente.'), ARRAY_FILTER_USE_KEY),
        ]]);
    }

    public function enviarARevision(Request $request, SolicitudCredito $solicitud, EnviarARevision $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_ENVIAR_A_REVISION, $solicitud);

        return $this->respuesta($accion->ejecutar($solicitud, $usuario, $this->motivo($request)));
    }

    public function validarMesa(Request $request, SolicitudCredito $solicitud, ValidarMesaControl $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_VALIDAR_MESA, $solicitud);

        return $this->respuesta($accion->ejecutar($solicitud, $usuario, $this->motivo($request)));
    }

    public function registrarInvestigacion(Request $request, SolicitudCredito $solicitud, ConcluirInvestigacion $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_REGISTRAR_INVESTIGACION, $solicitud);

        return $this->respuesta($accion->ejecutar($solicitud, $usuario, $this->motivo($request)));
    }

    public function evaluar(Request $request, SolicitudCredito $solicitud, EvaluarSolicitud $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_EVALUAR, $solicitud);
        $v = $request->validate([
            'consultar_buro' => ['sometimes', 'boolean:strict'],
            'consentimiento' => ['sometimes', 'nullable', 'uuid'],
            'tipo_consulta' => ['sometimes', Rule::enum(TipoConsultaBuro::class)],
        ]);
        $consultar = (bool) ($v['consultar_buro'] ?? false);
        if ($consultar) {
            // Consultar buró es una acción propia de Riesgos con su permiso (sensible).
            $this->autorizarSolicitud($request, PermisosRiesgos::CONSULTA_SOLICITAR, $solicitud);
        }
        $evaluacion = $accion->ejecutar(
            $solicitud,
            $usuario,
            $consultar,
            $this->id(Consentimiento::class, $v['consentimiento'] ?? null, 'consentimiento'),
            TipoConsultaBuro::from((string) ($v['tipo_consulta'] ?? TipoConsultaBuro::InformeCompleto->value)),
        );
        $evaluacion->load('resultadosReglas');

        return response()->json(['data' => Presentador::evaluacion($evaluacion)], 201);
    }

    public function dictaminar(Request $request, SolicitudCredito $solicitud, DictaminarSolicitud $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_DICTAMINAR, $solicitud);
        $v = $request->validate([
            'recomendacion' => ['required', Rule::in(Catalogos::RECOMENDACIONES)],
            'justificacion' => ['required', 'string', 'min:10', 'max:4000'],
            'monto_propuesto' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'plazo_propuesto' => ['sometimes', 'nullable', 'integer:strict', 'min:1'],
            'frecuencia_propuesta' => ['sometimes', 'nullable', Rule::enum(Frecuencia::class)],
            'condiciones_propuestas' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        $accion->ejecutar($solicitud, $v, $usuario);

        return $this->respuesta($solicitud);
    }

    public function enviarAComite(Request $request, SolicitudCredito $solicitud, EnviarAComite $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_ENVIAR_A_COMITE, $solicitud);
        $v = $request->validate(['sesion' => ['required', 'uuid'], 'motivo' => ['sometimes', 'nullable', 'string', 'max:1000']]);
        /** @var SesionComite $sesion */
        $sesion = SesionComite::query()->findOrFail($this->id(SesionComite::class, $v['sesion'], 'sesion'));

        return $this->respuesta($accion->ejecutar($solicitud, $sesion, $usuario, $v['motivo'] ?? null));
    }

    public function votar(Request $request, SolicitudCredito $solicitud, VotarEnComite $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::COMITE_VOTAR, $solicitud);
        $v = $request->validate(['voto' => ['required', Rule::enum(SentidoVoto::class)], 'comentario' => ['sometimes', 'nullable', 'string', 'max:2000']]);

        return $this->idempotente($request, 'originacion.solicitud.votar', $v + ['solicitud' => $solicitud->uuid], function () use ($accion, $solicitud, $usuario, $v) {
            $r = $accion->ejecutar($solicitud, $usuario, SentidoVoto::from($v['voto']), $v['comentario'] ?? null);

            return [['voto' => $r, 'data' => $this->presentar($solicitud)], $solicitud];
        });
    }

    public function aprobar(Request $request, SolicitudCredito $solicitud, AprobarSolicitud $accion, ControlAprobacion $control): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_APROBAR, $solicitud);
        $v = $request->validate(['comentario' => ['sometimes', 'nullable', 'string', 'max:2000']]);

        if (in_array($solicitud->estado, [EstadoSolicitud::Dictaminada, EstadoSolicitud::AceptadaPorCliente], true)) {
            $control->prevalidar($solicitud, $usuario);
        }

        return $this->idempotente($request, 'originacion.solicitud.aprobar', $v + ['solicitud' => $solicitud->uuid], function () use ($accion, $solicitud, $usuario, $v) {
            $r = $accion->ejecutar($solicitud, $usuario, $v['comentario'] ?? null);

            return [['aprobacion' => $r, 'data' => $this->presentar($solicitud)], $solicitud];
        });
    }

    public function excepcion(Request $request, SolicitudCredito $solicitud, AutorizarExcepcionPolitica $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::EXCEPCION_AUTORIZAR, $solicitud);
        $v = $request->validate([
            'tipo' => ['required', Rule::enum(TipoExcepcion::class)],
            'justificacion' => ['required', 'string', 'min:30', 'max:4000'],
        ]);
        $e = $accion->ejecutar($solicitud, TipoExcepcion::from($v['tipo']), $v['justificacion'], $usuario);

        return response()->json(['data' => [
            'uuid' => $e->uuid, 'tipo' => $e->tipo->value, 'incumplimiento' => $e->incumplimiento,
            'justificacion' => $e->justificacion, 'ronda_aprobacion' => $e->ronda_aprobacion, 'autorizada_en' => $e->autorizada_en->toIso8601String(),
        ]], 201);
    }

    public function rechazar(Request $request, SolicitudCredito $solicitud, RechazarSolicitud $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_RECHAZAR, $solicitud);
        $v = $request->validate([
            'motivo_rechazo' => ['required', 'uuid'],
            'comentario' => ['required', 'string', 'min:5', 'max:2000'],
        ]);
        /** @var MotivoRechazo $motivo */
        $motivo = MotivoRechazo::query()->findOrFail($this->id(MotivoRechazo::class, $v['motivo_rechazo'], 'motivo_rechazo'));

        return $this->respuesta($accion->ejecutar($solicitud, $usuario, $motivo, $v['comentario']));
    }

    public function devolver(Request $request, SolicitudCredito $solicitud, DevolverAPromotor $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_DEVOLVER, $solicitud);
        $v = $request->validate(['observaciones' => ['required', 'string', 'min:5', 'max:4000']]);
        $accion->ejecutar($solicitud, $usuario, $v['observaciones']);

        return $this->respuesta($solicitud);
    }

    /**
     * Historial de rechazos de la persona (p. ej. al volver a solicitar).
     */
    public function rechazosPersona(Request $request, Persona $persona, ConsultaHistorialRechazos $consulta): JsonResponse
    {
        $this->autorizarConsulta($request, Permisos::HISTORIAL_RECHAZOS_VER);

        return response()->json(['data' => $consulta->dePersona($persona->id)]);
    }

    public function contraproponer(Request $request, SolicitudCredito $solicitud, Contraproponer $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_CONTRAPROPONER, $solicitud);
        $v = $request->validate([
            'monto' => ['required', DecimalCadena::monto()],
            'plazo' => ['required', 'integer:strict', 'min:1', 'max:10000'],
            'frecuencia' => ['required', Rule::enum(Frecuencia::class)],
            'periodos_gracia' => ['sometimes', 'integer:strict', 'min:0', 'max:120'],
            'fecha_desembolso_estimada' => ['sometimes', 'date_format:Y-m-d'],
            'fecha_primer_pago_estimada' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'motivo' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        return $this->idempotente($request, 'originacion.solicitud.contraproponer', $v + ['solicitud' => $solicitud->uuid], function () use ($accion, $solicitud, $usuario, $v) {
            $c = $accion->ejecutar($solicitud, $v, $usuario);

            return [['contrapropuesta' => Presentador::contrapropuesta($c), 'data' => $this->presentar($solicitud)], $c];
        });
    }

    public function aceptarContrapropuesta(Request $request, SolicitudCredito $solicitud, ResponderContrapropuesta $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_RESPONDER_CONTRAPROPUESTA, $solicitud);

        return $this->respuesta($accion->ejecutar($solicitud, true, $usuario, $this->motivo($request)));
    }

    public function rechazarContrapropuesta(Request $request, SolicitudCredito $solicitud, ResponderContrapropuesta $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_RESPONDER_CONTRAPROPUESTA, $solicitud);

        return $this->respuesta($accion->ejecutar($solicitud, false, $usuario, $this->motivo($request)));
    }

    public function cancelar(Request $request, SolicitudCredito $solicitud, CancelarSolicitud $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_CANCELAR, $solicitud);
        $v = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:1000']]);

        return $this->respuesta($accion->ejecutar($solicitud, $usuario, $v['motivo']));
    }

    public function generarContrato(Request $request, SolicitudCredito $solicitud, GenerarContrato $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::CONTRATO_GENERAR, $solicitud);
        $v = $request->validate(['numero_reca' => ['sometimes', 'nullable', 'string', 'max:60']]);

        return $this->idempotente($request, 'originacion.contrato.generar', $v + ['solicitud' => $solicitud->uuid], function () use ($accion, $solicitud, $usuario, $v) {
            $c = $accion->ejecutar($solicitud, $usuario, $v['numero_reca'] ?? null);

            return [['data' => $this->presentar($solicitud, true)], $c];
        });
    }

    public function registrarFirma(Request $request, SolicitudCredito $solicitud, RegistrarFirma $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::CONTRATO_REGISTRAR_FIRMA, $solicitud);
        $v = $request->validate([
            'rol' => ['required', Rule::enum(RolFirmante::class)],
            'persona' => ['required_unless:rol,empresa', 'nullable', 'uuid'],
            'metodo' => ['required', Rule::in(Catalogos::METODOS_FIRMA)],
            'firmado_en' => ['sometimes', 'date'],
            'evidencia' => ['sometimes', 'nullable', 'array'],
        ]);

        return $this->idempotente($request, 'originacion.contrato.registrar_firma', $v + ['solicitud' => $solicitud->uuid], function () use ($accion, $solicitud, $usuario, $v) {
            $r = $accion->ejecutar($solicitud, [
                'rol' => $v['rol'],
                'persona_id' => $this->id(Persona::class, $v['persona'] ?? null, 'persona'),
                'metodo' => $v['metodo'],
                'firmado_en' => $v['firmado_en'] ?? null,
                'evidencia' => $v['evidencia'] ?? null,
            ], $usuario);

            return [['firma' => $r, 'data' => $this->presentar($solicitud, true)], $solicitud];
        });
    }

    public function marcarLista(Request $request, SolicitudCredito $solicitud, MarcarListaParaDesembolso $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_MARCAR_LISTA, $solicitud);

        return $this->respuesta($accion->ejecutar($solicitud, $usuario, $this->motivo($request)));
    }

    public function etiquetas(Request $request, SolicitudCredito $solicitud, GestionarEtiquetas $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_ETIQUETAR, $solicitud);
        $v = $request->validate([
            'agregar' => ['sometimes', 'array', 'max:20'],
            'agregar.*' => ['string', self::ETIQUETA],
            'quitar' => ['sometimes', 'array', 'max:20'],
            'quitar.*' => ['string', 'max:60'],
        ]);
        /** @var list<string> $agregar */
        $agregar = array_values($v['agregar'] ?? []);
        /** @var list<string> $quitar */
        $quitar = array_values($v['quitar'] ?? []);

        return response()->json(['data' => ['etiquetas' => $accion->etiquetar($solicitud, $agregar, $quitar, $usuario)]]);
    }

    public function subestatus(Request $request, SolicitudCredito $solicitud, GestionarEtiquetas $accion): JsonResponse
    {
        $usuario = $this->autorizarSolicitud($request, Permisos::SOLICITUD_ETIQUETAR, $solicitud);
        $v = $request->validate(['subestatus' => ['present', 'nullable', 'string', self::CODIGO]]);

        return $this->respuesta($accion->cambiarSubestatus($solicitud, $v['subestatus'], $usuario));
    }

    private function motivo(Request $request): ?string
    {
        $v = $request->validate(['motivo' => ['sometimes', 'nullable', 'string', 'max:1000']]);

        return $v['motivo'] ?? null;
    }

    private function respuesta(SolicitudCredito $s): JsonResponse
    {
        return response()->json(['data' => $this->presentar($s)]);
    }

    /**
     * Fuentes de fondeo y su elegibilidad para la solicitud (AsignadorFuenteFondeo de Fondeo), por
     * prioridad y con motivos de rechazo. Solo consulta: la asignación la hace Desembolsos al activar.
     */
    public function fuentesFondeo(Request $request, SolicitudCredito $solicitud, AsignadorFuenteFondeo $asignador): JsonResponse
    {
        $this->autorizarSolicitud($request, Permisos::SOLICITUD_VER, $solicitud);
        $this->autorizarSolicitud($request, PermisosFondeo::FUENTE_ELEGIBILIDAD, $solicitud);

        $resultados = $asignador->evaluar(ContextoElegibilidadSolicitud::de($solicitud));

        return response()->json(['data' => array_map(fn (ResultadoElegibilidad $r) => $r->aArreglo() + [
            'seleccionada' => $r->fuente->id === $solicitud->fuente_fondeo_id,
        ], $resultados)]);
    }

    /**
     * uuid de fuente de fondeo, grupo y ruta → ids internos dentro de la empresa (422 si no existen).
     * Solo incluye las llaves enviadas (null = quitar la referencia).
     *
     * @param  array<string, mixed>  $v
     * @return array<string, int|null>
     */
    private function referencias(array $v): array
    {
        $r = [];
        foreach (['fuente_fondeo_uuid' => [FuenteFondeo::class, 'fuente_fondeo_id'], 'grupo_uuid' => [GrupoSolidario::class, 'grupo_id'], 'ruta_uuid' => [Ruta::class, 'ruta_id']] as $campo => [$modelo, $columna]) {
            if (array_key_exists($campo, $v)) {
                $r[$columna] = $this->id($modelo, $v[$campo], $campo);
            }
        }

        return $r;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentar(SolicitudCredito $s, bool $detalle = false): array
    {
        $fresca = SolicitudCredito::query()->with($detalle ? [...self::RELACIONES, ...self::DETALLE] : self::RELACIONES)->findOrFail($s->id);

        $datos = (new SolicitudRecurso($fresca))->resolve();
        if ($detalle) {
            // Mesa de control: rechazos previos de la misma persona y devoluciones de esta solicitud.
            $datos['rechazo'] = collect(app(ConsultaHistorialRechazos::class)->dePersona($fresca->persona_id))->firstWhere('solicitud_uuid', $fresca->uuid);
            $datos['rechazos_previos'] = app(ConsultaHistorialRechazos::class)->dePersona($fresca->persona_id, $fresca->id);
            $datos['devoluciones'] = DevolucionSolicitud::query()->where('solicitud_credito_id', $fresca->id)->orderBy('id')->get()
                ->map(fn (DevolucionSolicitud $d) => [
                    'uuid' => $d->uuid, 'estado_origen' => $d->estado_origen, 'observaciones' => $d->observaciones,
                    'devuelto_por' => Presentador::uuidUsuario($d->devuelto_por), 'devuelto_en' => $d->devuelto_en->toIso8601String(),
                ])->values()->all();
        }

        return $datos;
    }
}
