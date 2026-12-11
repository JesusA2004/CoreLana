<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Http\Controladores;

use App\Dominios\Impresion\Acciones\ArchivarPlantillaTicket;
use App\Dominios\Impresion\Acciones\CrearPlantillaTicket;
use App\Dominios\Impresion\Acciones\EditarPlantillaTicket;
use App\Dominios\Impresion\Acciones\PublicarPlantillaTicket;
use App\Dominios\Impresion\Acciones\RestaurarVersionPlantilla;
use App\Dominios\Impresion\Enums\EstadoPlantilla;
use App\Dominios\Impresion\Enums\TipoComprobante;
use App\Dominios\Impresion\Http\Recursos\RecursoPlantillaTicket;
use App\Dominios\Impresion\Http\Recursos\RecursoVersionPlantilla;
use App\Dominios\Impresion\Modelos\PlantillaTicket;
use App\Dominios\Impresion\Modelos\VersionPlantillaTicket;
use App\Dominios\Impresion\Servicios\CatalogoVariablesTicket;
use App\Dominios\Impresion\Servicios\ConstructorVistaPrevia;
use App\Dominios\Impresion\Servicios\ResolutorPlantilla;
use App\Dominios\Impresion\Servicios\ValidadorDiseno;
use App\Dominios\Organizacion\Modelos\Sucursal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PlantillasTicketControlador extends ControladorImpresion
{
    /** Catálogo para el estudio: variables (lista blanca), colecciones, escenarios, bloques y límites. */
    public function variables(Request $request): JsonResponse
    {
        $this->autorizar($request, 'impresion.plantilla.ver');
        $catalogo = CatalogoVariablesTicket::catalogo();

        $variables = [];
        foreach ($catalogo['variables'] as $nombre => $def) {
            $variables[] = ['nombre' => $nombre, 'tipo' => $def['tipo'], 'descripcion' => $def['descripcion'], 'ejemplo' => $def['ejemplo']];
        }

        return response()->json(['data' => [
            'version' => $catalogo['version'],
            'variables' => $variables,
            'colecciones' => $catalogo['colecciones'],
            'escenarios' => array_map(fn (array $e) => $e['descripcion'], $catalogo['escenarios']),
            'bloques' => ['texto', 'campo', 'imagen', 'separador', 'tabla', 'qr', 'codigo_barras', 'espacio', 'legal', 'firma'],
            'condiciones' => ['existe', 'verdadero', 'igual', 'distinto', 'mayor_que', 'es_reimpresion', 'no', 'y', 'o'],
            'tipos_comprobante' => array_map(fn (TipoComprobante $t) => $t->value, TipoComprobante::cases()),
            'anchos_px' => ValidadorDiseno::ANCHO_PX,
            'limites' => [
                'bloques' => ValidadorDiseno::MAX_BLOQUES,
                'bytes_diseno' => ValidadorDiseno::MAX_BYTES,
                'bytes_qr' => ValidadorDiseno::MAX_BYTES_QR,
                'profundidad_condicion' => ValidadorDiseno::MAX_PROFUNDIDAD_CONDICION,
            ],
        ]]);
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, 'impresion.plantilla.ver');
        $request->validate([
            'tipo_comprobante' => ['nullable', Rule::enum(TipoComprobante::class)],
            'estado' => ['nullable', Rule::enum(EstadoPlantilla::class)],
            'sucursal' => ['nullable', 'uuid'],
        ]);
        $sucursal = $request->filled('sucursal') ? $this->buscar(Sucursal::class, $request->string('sucursal')->value()) : null;

        $consulta = PlantillaTicket::query()->with(['sucursal', 'ultimaVersion'])
            ->when($request->filled('tipo_comprobante'), fn ($q) => $q->where('tipo_comprobante', $request->string('tipo_comprobante')->value()))
            ->when($request->filled('estado'), fn ($q) => $q->where('estado', $request->string('estado')->value()))
            ->when($sucursal !== null, fn ($q) => $q->where('sucursal_id', $sucursal?->id))
            ->orderByDesc('id');

        return RecursoPlantillaTicket::collection($consulta->cursorPaginate(50));
    }

    public function show(Request $request, string $plantilla): RecursoPlantillaTicket
    {
        $modelo = $this->buscar(PlantillaTicket::class, $plantilla);
        $this->autorizar($request, 'impresion.plantilla.ver', $modelo->sucursal_id);
        $modelo->load(['sucursal', 'ultimaVersion']);

        return (new RecursoPlantillaTicket($modelo))->conDiseno();
    }

    public function store(Request $request, CrearPlantillaTicket $accion): JsonResponse
    {
        $datos = $request->validate([
            'tipo_comprobante' => ['required', Rule::enum(TipoComprobante::class)],
            'sucursal' => ['nullable', 'uuid'],
            'nombre' => ['required', 'string', 'max:120'],
            'ancho_papel' => ['required', 'integer', 'in:58,80'],
            'diseno' => ['required', 'array'],
        ]);
        $sucursal = isset($datos['sucursal']) ? $this->buscar(Sucursal::class, (string) $datos['sucursal']) : null;
        $usuario = $this->autorizar($request, 'impresion.plantilla.crear', $sucursal?->id);

        /** @var array<string, mixed> $diseno */
        $diseno = $request->input('diseno');
        $plantilla = $this->ejecutar(fn () => $accion->ejecutar(
            TipoComprobante::from((string) $datos['tipo_comprobante']),
            $sucursal,
            (string) $datos['nombre'],
            (int) $datos['ancho_papel'],
            $diseno,
            $usuario->id,
        ));
        $plantilla->load(['sucursal', 'ultimaVersion']);

        return (new RecursoPlantillaTicket($plantilla))->conDiseno()->response()->setStatusCode(201);
    }

    public function update(Request $request, string $plantilla, EditarPlantillaTicket $accion): RecursoPlantillaTicket
    {
        $modelo = $this->buscar(PlantillaTicket::class, $plantilla);
        $usuario = $this->autorizar($request, 'impresion.plantilla.editar', $modelo->sucursal_id);
        $datos = $request->validate([
            'nombre' => ['nullable', 'string', 'max:120'],
            'diseno' => ['nullable', 'array'],
        ]);
        /** @var array<string, mixed>|null $diseno */
        $diseno = $request->has('diseno') ? $request->input('diseno') : null;

        $editada = $this->ejecutar(fn () => $accion->ejecutar($modelo, isset($datos['nombre']) ? (string) $datos['nombre'] : null, $diseno, $usuario->id));
        $editada->load(['sucursal', 'ultimaVersion']);

        return (new RecursoPlantillaTicket($editada))->conDiseno();
    }

    public function publicar(Request $request, string $plantilla, PublicarPlantillaTicket $accion): JsonResponse
    {
        $modelo = $this->buscar(PlantillaTicket::class, $plantilla);
        $usuario = $this->autorizar($request, 'impresion.plantilla.publicar', $modelo->sucursal_id);
        $datos = $request->validate(['vigente_desde' => ['nullable', 'date']]);
        $vigente = isset($datos['vigente_desde']) ? CarbonImmutable::parse((string) $datos['vigente_desde']) : null;

        $version = $this->ejecutar(fn () => $accion->ejecutar($modelo, $vigente, $usuario->id));

        return (new RecursoVersionPlantilla($version))->response()->setStatusCode(201);
    }

    public function restaurar(Request $request, string $plantilla, RestaurarVersionPlantilla $accion): JsonResponse
    {
        $modelo = $this->buscar(PlantillaTicket::class, $plantilla);
        $usuario = $this->autorizar($request, 'impresion.plantilla.restaurar', $modelo->sucursal_id);
        $datos = $request->validate(['version' => ['required', 'integer', 'min:1']]);

        $version = $this->ejecutar(fn () => $accion->ejecutar($modelo, (int) $datos['version'], $usuario->id));

        return (new RecursoVersionPlantilla($version))->response()->setStatusCode(201);
    }

    public function archivar(Request $request, string $plantilla, ArchivarPlantillaTicket $accion): RecursoPlantillaTicket
    {
        $modelo = $this->buscar(PlantillaTicket::class, $plantilla);
        $usuario = $this->autorizar($request, 'impresion.plantilla.archivar', $modelo->sucursal_id);

        $archivada = $this->ejecutar(fn () => $accion->ejecutar($modelo, $usuario->id));
        $archivada->load(['sucursal', 'ultimaVersion']);

        return new RecursoPlantillaTicket($archivada);
    }

    public function versiones(Request $request, string $plantilla): AnonymousResourceCollection
    {
        $modelo = $this->buscar(PlantillaTicket::class, $plantilla);
        $this->autorizar($request, 'impresion.plantilla.ver', $modelo->sucursal_id);

        return RecursoVersionPlantilla::collection(
            VersionPlantillaTicket::query()->where('plantilla_id', $modelo->id)->orderByDesc('version')->limit(200)->get()
        );
    }

    /**
     * Vista previa de una plantilla: el borrador (o el diseño enviado, o una versión) validado,
     * con datos de ejemplo y recursos rasterizados. El render lo hace el motor TS.
     */
    public function vistaPrevia(Request $request, string $plantilla, ValidadorDiseno $validador, ConstructorVistaPrevia $constructor): JsonResponse
    {
        $modelo = $this->buscar(PlantillaTicket::class, $plantilla);
        $this->autorizar($request, 'impresion.vista_previa.ver', $modelo->sucursal_id);
        $datos = $this->validarVistaPrevia($request, true);

        $diseno = $request->has('diseno') ? $request->input('diseno') : $modelo->diseno;
        if (isset($datos['version'])) {
            /** @var VersionPlantillaTicket $version */
            $version = VersionPlantillaTicket::query()->where('plantilla_id', $modelo->id)->where('version', (int) $datos['version'])->firstOrFail();
            $diseno = $version->diseno;
        }
        $modelo->loadMissing('sucursal');

        return $this->ejecutar(function () use ($validador, $constructor, $diseno, $modelo, $datos, $request): JsonResponse {
            $valido = $validador->validar($diseno, $modelo->ancho_papel, permitirRecursosEliminados: isset($datos['version']));

            return response()->json(['data' => $constructor->construir($valido, $this->escenario($request), $modelo->sucursal, $request->boolean('reimpresion'))]);
        });
    }

    /** Vista previa de un diseño aún no guardado (el estudio antes de crear la plantilla). */
    public function vistaPreviaLibre(Request $request, ValidadorDiseno $validador, ConstructorVistaPrevia $constructor): JsonResponse
    {
        $this->autorizar($request, 'impresion.vista_previa.ver');
        $this->validarVistaPrevia($request, false);
        $request->validate(['diseno' => ['required', 'array']]);
        $sucursal = $request->filled('sucursal') ? $this->buscar(Sucursal::class, $request->string('sucursal')->value()) : null;

        return $this->ejecutar(fn (): JsonResponse => response()->json(['data' => $constructor->construir(
            $validador->validar($request->input('diseno')),
            $this->escenario($request),
            $sucursal,
            $request->boolean('reimpresion'),
        )]));
    }

    /** Plantilla vigente para un tipo y sucursal (variante de sucursal o la de la empresa). */
    public function resolver(Request $request, ResolutorPlantilla $resolutor): JsonResponse
    {
        $this->autorizar($request, 'impresion.plantilla.ver');
        $datos = $request->validate([
            'tipo_comprobante' => ['required', Rule::enum(TipoComprobante::class)],
            'sucursal' => ['nullable', 'uuid'],
        ]);
        $sucursal = isset($datos['sucursal']) ? $this->buscar(Sucursal::class, (string) $datos['sucursal']) : null;
        $version = $resolutor->vigente(TipoComprobante::from((string) $datos['tipo_comprobante']), $sucursal?->id);

        return response()->json(['data' => $version === null ? null : [
            'plantilla' => $version->plantilla->uuid,
            'nombre' => $version->plantilla->nombre,
            'de_sucursal' => $version->plantilla->sucursal_id !== null,
            'version' => (new RecursoVersionPlantilla($version))->toArray($request),
        ]]);
    }

    /** Bitácora de cambios (auditoría) de la plantilla, sin datos personales. */
    public function bitacora(Request $request, string $plantilla): JsonResponse
    {
        $modelo = $this->buscar(PlantillaTicket::class, $plantilla);
        $this->autorizar($request, 'impresion.bitacora.ver', $modelo->sucursal_id);

        $filas = DB::table('bitacoras_auditoria as b')
            ->leftJoin('users as u', 'u.id', '=', 'b.usuario_id')
            ->where('b.empresa_id', $this->contexto->idRequerido())
            ->where('b.recurso_uuid', $modelo->uuid)
            ->where('b.accion', 'like', 'impresion.%')
            ->orderByDesc('b.creado_en')->orderByDesc('b.id')
            ->limit(200)
            ->get(['b.accion', 'b.valores_antes', 'b.valores_despues', 'b.metadatos', 'b.creado_en', 'u.name as usuario']);

        return response()->json(['data' => $filas->map(fn (object $f) => [
            'accion' => $f->accion,
            'usuario' => $f->usuario,
            'antes' => $f->valores_antes === null ? null : json_decode((string) $f->valores_antes, true),
            'despues' => $f->valores_despues === null ? null : json_decode((string) $f->valores_despues, true),
            'metadatos' => $f->metadatos === null ? null : json_decode((string) $f->metadatos, true),
            'registrado_en' => CarbonImmutable::parse((string) $f->creado_en)->toIso8601String(),
        ])->all()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validarVistaPrevia(Request $request, bool $conVersion): array
    {
        return $request->validate([
            'diseno' => ['nullable', 'array'],
            'escenario' => ['nullable', 'string', 'max:40', function (string $atributo, mixed $valor, \Closure $falla): void {
                if (is_string($valor) && ! CatalogoVariablesTicket::escenarioPermitido($valor)) {
                    $falla('Escenario de ejemplo desconocido.');
                }
            }],
            'reimpresion' => ['nullable', 'boolean'],
            'sucursal' => ['nullable', 'uuid'],
            ...($conVersion ? ['version' => ['nullable', 'integer', 'min:1']] : []),
        ]);
    }

    private function escenario(Request $request): ?string
    {
        return $request->filled('escenario') ? $request->string('escenario')->value() : null;
    }
}
