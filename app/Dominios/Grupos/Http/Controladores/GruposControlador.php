<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Http\Controladores;

use App\Dominios\Grupos\Enums\CargoIntegrante;
use App\Dominios\Grupos\Enums\EstadoGrupo;
use App\Dominios\Grupos\Excepciones\ErrorGrupos;
use App\Dominios\Grupos\Http\Recursos\CicloRecurso;
use App\Dominios\Grupos\Http\Recursos\GrupoRecurso;
use App\Dominios\Grupos\Http\Recursos\IntegranteRecurso;
use App\Dominios\Grupos\Http\Recursos\PresentadorGrupos;
use App\Dominios\Grupos\Modelos\CicloGrupo;
use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\Grupos\Modelos\IntegranteGrupo;
use App\Dominios\Grupos\Modelos\PoliticaIntegrantesGrupo;
use App\Dominios\Grupos\Permisos;
use App\Dominios\Grupos\Servicios\ResolutorLimitesIntegrantes;
use App\Dominios\Grupos\Servicios\ServicioGrupos;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Modelos\Domicilio;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Productos\Enums\TipoProducto;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * API de grupos solidarios: grupos, integrantes, ciclos, elegibilidad y políticas de integrantes.
 * Autorización por acción en el ámbito del grupo (empresa → sucursal → nodo). Altas con Idempotency-Key.
 */
final class GruposControlador
{
    private const REGLA_COORDENADA = ['string', 'regex:/^-?\d{1,3}(\.\d{1,8})?$/'];

    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ContextoEmpresa $contexto,
        private readonly Idempotencia $idempotencia,
        private readonly ServicioGrupos $servicio,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'sucursal_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::enum(EstadoGrupo::class)],
            'buscar' => ['nullable', 'string', 'max:100'],
            'dia_reunion' => ['nullable', 'integer', 'between:1,7'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $sucursalId = isset($filtros['sucursal_uuid']) ? $this->idDe(Sucursal::class, $filtros['sucursal_uuid'], 'sucursal') : null;
        $this->autorizar($request, Permisos::GRUPO_VER, new AmbitoOperacion($this->contexto->idRequerido(), sucursalId: $sucursalId));

        $grupos = GrupoSolidario::query()
            ->when($sucursalId !== null, fn ($q) => $q->where('sucursal_id', $sucursalId))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($filtros['dia_reunion'] ?? null, fn ($q, $v) => $q->where('dia_reunion', $v))
            ->when($filtros['buscar'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereRaw('lower(nombre) like ?', ['%'.mb_strtolower($v).'%'])->orWhere('clave', $v)))
            ->orderBy('id')
            ->cursorPaginate(max(1, min(100, (int) ($filtros['por_pagina'] ?? 25))));

        // Serializa dentro de la precarga (uuid, conteos y ubicaciones en lote: sin N+1).
        return PresentadorGrupos::conPrecarga($grupos->items(), fn () => GrupoRecurso::collection($grupos)->response($request));
    }

    public function show(Request $request, string $grupo): JsonResponse
    {
        $modelo = $this->buscarGrupo($grupo);
        $this->autorizar($request, Permisos::GRUPO_VER, $modelo->ambito());

        return response()->json(['data' => PresentadorGrupos::grupo($modelo, true)]);
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate($this->reglasGrupo(true));
        $atributos = $this->traducirGrupo($datos);
        $usuario = $this->autorizar($request, Permisos::GRUPO_FORMAR, new AmbitoOperacion($this->contexto->idRequerido(), sucursalId: $atributos['sucursal_id'], nodoId: $atributos['nodo_id'] ?? null));

        return $this->idempotente($request, 'grupos.grupo.formar', $datos, function () use ($atributos, $usuario) {
            $grupo = $this->servicio->formar($atributos, $usuario->id);

            return [PresentadorGrupos::grupo($grupo, true), $grupo];
        });
    }

    public function update(Request $request, string $grupo): JsonResponse
    {
        $modelo = $this->buscarGrupo($grupo);
        $this->autorizar($request, Permisos::GRUPO_EDITAR, $modelo->ambito());
        $datos = $request->validate($this->reglasGrupo(false));
        $atributos = $this->traducirGrupo($datos);

        return response()->json(['data' => PresentadorGrupos::grupo($this->servicio->actualizar($modelo, $atributos), true)]);
    }

    public function estado(Request $request, string $grupo): JsonResponse
    {
        $modelo = $this->buscarGrupo($grupo);
        $usuario = $this->autorizar($request, Permisos::GRUPO_CAMBIAR_ESTADO, $modelo->ambito());
        $datos = $request->validate([
            'estado' => ['required', Rule::enum(EstadoGrupo::class)],
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
            'fecha' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        $actualizado = $this->servicio->cambiarEstado($modelo, EstadoGrupo::from($datos['estado']), $datos['motivo'], $usuario->id, $datos['fecha'] ?? null);

        return response()->json(['data' => PresentadorGrupos::grupo($actualizado, true)]);
    }

    public function elegibilidad(Request $request, string $grupo): JsonResponse
    {
        $modelo = $this->buscarGrupo($grupo);
        $this->autorizar($request, Permisos::GRUPO_VALIDAR, $modelo->ambito());
        $operacion = $request->validate(['operacion' => ['nullable', 'in:originacion,renovacion,desembolso,reestructura']])['operacion'] ?? 'originacion';

        return response()->json(['data' => $this->servicio->validarElegibilidad($modelo, $operacion)->aArreglo()]);
    }

    public function integrantes(Request $request, string $grupo): AnonymousResourceCollection
    {
        $modelo = $this->buscarGrupo($grupo);
        $this->autorizar($request, Permisos::INTEGRANTE_VER, $modelo->ambito());
        $filtros = $request->validate(['incluir_bajas' => ['nullable', 'boolean'], 'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100']]);

        $integrantes = IntegranteGrupo::query()->with(['persona', 'cliente'])
            ->where('grupo_solidario_id', $modelo->id)
            ->when(! ($filtros['incluir_bajas'] ?? false), fn ($q) => $q->whereNull('fecha_baja'))
            ->orderBy('id')
            ->cursorPaginate(max(1, min(100, (int) ($filtros['por_pagina'] ?? 50))));

        return IntegranteRecurso::collection($integrantes);
    }

    public function agregarIntegrante(Request $request, string $grupo): JsonResponse
    {
        $modelo = $this->buscarGrupo($grupo);
        $usuario = $this->autorizar($request, Permisos::INTEGRANTE_AGREGAR, $modelo->ambito());
        $datos = $request->validate([
            'persona_uuid' => ['required', 'uuid'],
            'cargo' => ['sometimes', Rule::enum(CargoIntegrante::class)],
            'fecha_alta' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'garante_solidario' => ['sometimes', 'boolean'],
        ]);
        $persona = Persona::query()->where('uuid', $datos['persona_uuid'])->first()
            ?? throw new ErrorGrupos('persona_no_encontrada', 'Persona no encontrada.', null, 404);

        return $this->idempotente($request, 'grupos.integrante.agregar', $datos + ['grupo' => $grupo], function () use ($modelo, $persona, $datos, $usuario) {
            $integrante = $this->servicio->agregarIntegrante(
                $modelo, $persona, CargoIntegrante::from($datos['cargo'] ?? 'integrante'), $datos['fecha_alta'] ?? null, (bool) ($datos['garante_solidario'] ?? true), $usuario->id,
            );

            return [PresentadorGrupos::integrante($integrante->load(['persona', 'cliente'])), $integrante];
        });
    }

    public function quitarIntegrante(Request $request, string $grupo, string $integrante): JsonResponse
    {
        [$modelo, $fila] = $this->buscarIntegrante($grupo, $integrante);
        $usuario = $this->autorizar($request, Permisos::INTEGRANTE_QUITAR, $modelo->ambito());
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:300'],
            'fecha_baja' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        $resultado = $this->servicio->quitarIntegrante($fila, $datos['motivo'], $datos['fecha_baja'] ?? null, $usuario->id);

        return response()->json(['data' => PresentadorGrupos::integrante($resultado->load(['persona', 'cliente']))]);
    }

    public function cambiarCargo(Request $request, string $grupo, string $integrante): JsonResponse
    {
        [$modelo, $fila] = $this->buscarIntegrante($grupo, $integrante);
        $usuario = $this->autorizar($request, Permisos::INTEGRANTE_CAMBIAR_CARGO, $modelo->ambito());
        $datos = $request->validate(['cargo' => ['required', Rule::enum(CargoIntegrante::class)]]);

        $resultado = $this->servicio->cambiarCargo($fila, CargoIntegrante::from($datos['cargo']), $usuario->id);

        return response()->json(['data' => PresentadorGrupos::integrante($resultado->load(['persona', 'cliente']))]);
    }

    public function ciclos(Request $request, string $grupo): AnonymousResourceCollection
    {
        $modelo = $this->buscarGrupo($grupo);
        $this->autorizar($request, Permisos::CICLO_VER, $modelo->ambito());

        $ciclos = CicloGrupo::query()->where('grupo_solidario_id', $modelo->id)->orderBy('numero')
            ->cursorPaginate(max(1, min(100, $request->integer('por_pagina', 25))));

        return CicloRecurso::collection($ciclos);
    }

    public function iniciarCiclo(Request $request, string $grupo): JsonResponse
    {
        $modelo = $this->buscarGrupo($grupo);
        $usuario = $this->autorizar($request, Permisos::CICLO_INICIAR, $modelo->ambito());
        $datos = $request->validate([
            'fecha_inicio' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'producto_uuid' => ['sometimes', 'nullable', 'uuid'],
            'montos' => ['sometimes', 'array', 'max:100'],
            'montos.*.integrante_uuid' => ['required', 'uuid'],
            'montos.*.monto' => ['required', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/', 'not_regex:/^0+(\.0+)?$/'],
        ]);
        $productoId = isset($datos['producto_uuid']) ? $this->idDe(ProductoCrediticio::class, $datos['producto_uuid'], 'producto') : null;
        $montos = [];
        foreach ($datos['montos'] ?? [] as $m) {
            $id = IntegranteGrupo::query()->where('grupo_solidario_id', $modelo->id)->where('uuid', $m['integrante_uuid'])->value('id')
                ?? throw new ErrorGrupos('integrante_no_encontrada', 'Integrante no encontrada en el grupo.', null, 404);
            $montos[(int) $id] = $m['monto'];
        }

        return $this->idempotente($request, 'grupos.ciclo.iniciar', $datos + ['grupo' => $grupo], function () use ($modelo, $datos, $productoId, $montos, $usuario) {
            $ciclo = $this->servicio->iniciarCiclo($modelo, $datos['fecha_inicio'] ?? null, $productoId, $montos, $usuario->id);

            return [PresentadorGrupos::ciclo($ciclo), $ciclo];
        });
    }

    public function cerrarCiclo(Request $request, string $grupo, string $ciclo): JsonResponse
    {
        $modelo = $this->buscarGrupo($grupo);
        $usuario = $this->autorizar($request, Permisos::CICLO_CERRAR, $modelo->ambito());
        self::uuidValido($ciclo);
        $fila = CicloGrupo::query()->where('grupo_solidario_id', $modelo->id)->where('uuid', $ciclo)->first()
            ?? throw new ErrorGrupos('ciclo_no_encontrado', 'Ciclo no encontrado.', null, 404);
        $datos = $request->validate([
            'fecha_fin' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'motivo' => ['sometimes', 'nullable', 'string', 'max:300'],
            'cancelar' => ['sometimes', 'boolean'],
        ]);

        $resultado = $this->servicio->cerrarCiclo($fila, $datos['fecha_fin'] ?? null, $datos['motivo'] ?? null, (bool) ($datos['cancelar'] ?? false), $usuario->id);

        return response()->json(['data' => PresentadorGrupos::ciclo($resultado)]);
    }

    public function politicas(Request $request, ResolutorLimitesIntegrantes $resolutor): JsonResponse
    {
        $this->autorizar($request, Permisos::POLITICA_VER);

        return response()->json([
            'data' => PoliticaIntegrantesGrupo::query()->orderBy('tipo_producto')->orderBy('id')->get()->map(fn ($p) => PresentadorGrupos::politica($p))->all(),
            'meta' => ['por_omision' => $resolutor->resolver(null)->aArreglo()],
        ]);
    }

    /** Crea o reemplaza la política de un tipo de producto (y opcionalmente un producto). */
    public function guardarPolitica(Request $request, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, Permisos::POLITICA_GESTIONAR);
        $datos = $request->validate([
            'tipo_producto' => ['required', Rule::enum(TipoProducto::class)],
            'producto_uuid' => ['sometimes', 'nullable', 'uuid'],
            'minimo_integrantes' => ['required', 'integer', 'min:1', 'max:500'],
            'maximo_integrantes' => ['required', 'integer', 'gte:minimo_integrantes', 'max:500'],
            'permite_multiples_grupos' => ['sometimes', 'boolean'],
        ]);
        $productoId = isset($datos['producto_uuid']) ? $this->idDe(ProductoCrediticio::class, $datos['producto_uuid'], 'producto') : null;

        $politica = DB::transaction(function () use ($datos, $productoId, $auditoria) {
            $existente = PoliticaIntegrantesGrupo::query()->where('tipo_producto', $datos['tipo_producto'])
                ->where(fn ($q) => $productoId === null ? $q->whereNull('producto_crediticio_id') : $q->where('producto_crediticio_id', $productoId))
                ->lockForUpdate()->first();
            $antes = $existente !== null ? PresentadorGrupos::politica($existente) : null;
            $politica = $existente ?? new PoliticaIntegrantesGrupo(['tipo_producto' => $datos['tipo_producto'], 'producto_crediticio_id' => $productoId]);
            $politica->fill([
                'minimo_integrantes' => $datos['minimo_integrantes'],
                'maximo_integrantes' => $datos['maximo_integrantes'],
                'permite_multiples_grupos' => (bool) ($datos['permite_multiples_grupos'] ?? false),
            ])->save();
            $auditoria->registrar('grupos.politica.gestionar', $politica, $antes, PresentadorGrupos::politica($politica));

            return $politica;
        });

        return response()->json(['data' => PresentadorGrupos::politica($politica)]);
    }

    private function usuario(Request $request): User
    {
        $usuario = $request->user();
        if (! $usuario instanceof User) {
            throw new HttpException(401, 'No autenticado.');
        }

        return $usuario;
    }

    private function autorizar(Request $request, string $permiso, ?AmbitoOperacion $ambito = null): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso, $ambito ?? AmbitoOperacion::empresa($this->contexto->idRequerido()));

        return $usuario;
    }

    /**
     * @param  array<string, mixed>  $contenido
     * @param  Closure(): array{0: array<string, mixed>, 1: Model}  $operacion
     */
    private function idempotente(Request $request, string $alcance, array $contenido, Closure $operacion): JsonResponse
    {
        $clave = (string) $request->header('Idempotency-Key', '');
        if (trim($clave) === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }
        $resultado = $this->idempotencia->ejecutar($alcance, $clave, $contenido, function () use ($operacion) {
            [$respuesta, $modelo] = $operacion();

            return new ResultadoOperacion(['data' => $respuesta], $modelo->getMorphClass(), (int) $modelo->getKey());
        }, $this->usuario($request)->id);

        return response()->json($resultado->respuesta, $resultado->repetida ? 200 : 201);
    }

    private function buscarGrupo(string $uuid): GrupoSolidario
    {
        self::uuidValido($uuid);

        return GrupoSolidario::query()->where('uuid', $uuid)->first()
            ?? throw new ErrorGrupos('grupo_no_encontrado', 'Grupo no encontrado.', null, 404);
    }

    /**
     * @return array{0: GrupoSolidario, 1: IntegranteGrupo}
     */
    private function buscarIntegrante(string $grupo, string $integrante): array
    {
        $modelo = $this->buscarGrupo($grupo);
        self::uuidValido($integrante);
        $fila = IntegranteGrupo::query()->with('grupo')->where('grupo_solidario_id', $modelo->id)->where('uuid', $integrante)->first()
            ?? throw new ErrorGrupos('integrante_no_encontrada', 'Integrante no encontrada en el grupo.', null, 404);

        return [$modelo, $fila];
    }

    private static function uuidValido(string $uuid): void
    {
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid)) {
            throw new HttpException(404, 'Recurso no encontrado.');
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function reglasGrupo(bool $alta): array
    {
        $req = $alta ? 'required' : 'sometimes';

        return [
            'nombre' => [$req, 'string', 'max:150'],
            'sucursal_uuid' => [$alta ? 'required' : 'prohibited', 'uuid'],
            'nodo_uuid' => ['sometimes', 'nullable', 'uuid'],
            'producto_uuid' => ['sometimes', 'nullable', 'uuid'],
            'promotor_uuid' => ['sometimes', 'nullable', 'uuid'],
            'coordinador_uuid' => ['sometimes', 'nullable', 'uuid'],
            'dia_reunion' => ['sometimes', 'nullable', 'integer', 'between:1,7'],
            'hora_reunion' => ['sometimes', 'nullable', 'date_format:H:i'],
            'lugar_reunion' => ['sometimes', 'nullable', 'string', 'max:500'],
            'domicilio_reunion_uuid' => ['sometimes', 'nullable', 'uuid'],
            'latitud' => ['sometimes', 'nullable', 'required_with:longitud', ...self::REGLA_COORDENADA],
            'longitud' => ['sometimes', 'nullable', 'required_with:latitud', ...self::REGLA_COORDENADA],
            'fecha_formacion' => [$alta ? 'sometimes' : 'prohibited', 'date_format:Y-m-d'],
            'garantia_solidaria' => ['sometimes', 'boolean'],
            'garantia_cruzada' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function traducirGrupo(array $datos): array
    {
        $mapa = [
            'sucursal_uuid' => ['sucursal_id', Sucursal::class, 'sucursal'],
            'nodo_uuid' => ['nodo_id', NodoOperativo::class, 'nodo'],
            'producto_uuid' => ['producto_crediticio_id', ProductoCrediticio::class, 'producto'],
            'promotor_uuid' => ['promotor_usuario_id', User::class, 'promotor'],
            'coordinador_uuid' => ['coordinador_usuario_id', User::class, 'coordinador'],
            'domicilio_reunion_uuid' => ['domicilio_reunion_id', Domicilio::class, 'domicilio'],
        ];
        $atributos = array_diff_key($datos, $mapa);
        foreach ($mapa as $campo => [$destino, $modelo, $nombre]) {
            if (array_key_exists($campo, $datos)) {
                $atributos[$destino] = $datos[$campo] === null ? null : $this->idDe($modelo, $datos[$campo], $nombre);
            }
        }
        if (isset($atributos['latitud']) && (abs((float) $atributos['latitud']) > 90 || abs((float) $atributos['longitud']) > 180)) {
            throw new ErrorGrupos('coordenadas_invalidas', 'Latitud o longitud fuera de rango.');
        }

        return $atributos;
    }

    /**
     * @param  class-string<Model>  $modelo
     */
    private function idDe(string $modelo, string $uuid, string $nombre): int
    {
        $consulta = $modelo::query()->where('uuid', $uuid);
        if ($modelo === User::class) {
            // Usuarios: deben tener asignación vigente en la empresa en contexto.
            $consulta->whereExists(fn ($q) => $q->from('asignaciones_organizacionales as a')->whereColumn('a.usuario_id', 'users.id')
                ->where('a.empresa_id', $this->contexto->idRequerido())->where('a.activa', true));
        }
        $id = $consulta->value('id');
        if ($id === null) {
            throw new ErrorGrupos($nombre.'_no_encontrado', ucfirst($nombre).' no encontrado.', null, 404);
        }

        return (int) $id;
    }
}
