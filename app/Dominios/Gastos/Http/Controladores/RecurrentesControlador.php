<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Controladores;

use App\Dominios\Contabilidad\Modelos\CentroCosto;
use App\Dominios\Gastos\Datos\DatosGasto;
use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Enums\PeriodicidadGasto;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Http\Recursos\GastoRecurso;
use App\Dominios\Gastos\Http\Recursos\PlantillaRecurrenteRecurso;
use App\Dominios\Gastos\Modelos\CategoriaGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Gastos\Modelos\PlantillaGastoRecurrente;
use App\Dominios\Gastos\Modelos\ProveedorGasto;
use App\Dominios\Gastos\Permisos;
use App\Dominios\Gastos\Servicios\ServicioGastosRecurrentes;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Plantillas de gasto recurrente (CRUD) y generación manual de borradores (idempotente).
 */
final class RecurrentesControlador extends ControladorGastos
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->exigirPermiso($request, Permisos::RECURRENTE_VER);

        return PlantillaRecurrenteRecurso::collection(PlantillaGastoRecurrente::query()->orderBy('nombre')->cursorPaginate(50));
    }

    public function store(Request $request, ServicioGastosRecurrentes $servicio): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::RECURRENTE_CREAR, true);
        [$datos, $programa] = $this->entrada($request->validate($this->reglas('required')));

        return (new PlantillaRecurrenteRecurso($servicio->crear($datos, $programa, $usuario)))->response()->setStatusCode(201);
    }

    public function update(Request $request, string $plantilla, ServicioGastosRecurrentes $servicio): PlantillaRecurrenteRecurso
    {
        $this->exigirPermiso($request, Permisos::RECURRENTE_EDITAR, true);
        $modelo = PlantillaGastoRecurrente::query()->where('uuid', $plantilla)->firstOrFail();
        [$datos, $programa] = $this->entrada($request->validate($this->reglas('required')));

        return new PlantillaRecurrenteRecurso($servicio->actualizar($modelo, $datos, $programa));
    }

    public function desactivar(Request $request, string $plantilla, ServicioGastosRecurrentes $servicio): PlantillaRecurrenteRecurso
    {
        $this->exigirPermiso($request, Permisos::RECURRENTE_DESACTIVAR, true);
        $modelo = PlantillaGastoRecurrente::query()->where('uuid', $plantilla)->firstOrFail();

        return new PlantillaRecurrenteRecurso($servicio->desactivar($modelo));
    }

    public function generar(Request $request, ServicioGastosRecurrentes $servicio): AnonymousResourceCollection
    {
        $this->exigirPermiso($request, Permisos::RECURRENTE_GENERAR, true);
        $creados = $servicio->generar();

        return GastoRecurso::collection(Gasto::query()->with(Gasto::RELACIONES_RECURSO)->whereIn('id', array_map(fn (Gasto $g) => $g->id, $creados))->get());
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function reglas(string $req): array
    {
        return [
            'nombre' => [$req, 'string', 'max:150'],
            'sucursal' => [$req, 'uuid'],
            'categoria' => [$req, 'uuid'],
            'concepto' => [$req, 'string', 'max:300'],
            'subtotal' => [$req, ...self::REGLA_MONTO],
            'iva' => ['nullable', ...self::REGLA_MONTO],
            'medio_pago' => [$req, Rule::enum(MedioPagoGasto::class)],
            'responsable' => [$req, 'uuid'],
            'periodicidad' => [$req, Rule::enum(PeriodicidadGasto::class)],
            'dia' => [$req, 'integer', 'between:1,31'],
            'vigente_desde' => [$req, 'date_format:Y-m-d'],
            'vigente_hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:vigente_desde'],
            'nodo' => ['nullable', 'uuid'],
            'centro_costo' => ['nullable', 'uuid'],
            'proveedor' => ['nullable', 'uuid'],
            'cuenta_bancaria' => ['nullable', 'uuid'],
            'alcance_atribucion' => ['nullable', Rule::enum(AlcanceAtribucionGasto::class)],
            'atribuido_usuario' => ['nullable', 'uuid'],
            'atribuido_ruta' => ['nullable', 'uuid'],
        ];
    }

    /**
     * @param  array<string, mixed>  $e
     * @return array{0: DatosGasto, 1: array{nombre: string, responsable_id: int, periodicidad: string, dia: int, vigente_desde: string, vigente_hasta: string|null}}
     */
    private function entrada(array $e): array
    {
        $id = static function (string $modelo, mixed $uuid, string $campo): ?int {
            if ($uuid === null || $uuid === '') {
                return null;
            }
            /** @var class-string<Model> $modelo */
            $valor = $modelo::query()->where('uuid', $uuid)->value('id') ?? throw new ErrorGasto('referencia_invalida', "No existe {$campo} {$uuid}.", ['campo' => $campo]);

            return (int) $valor;
        };
        $responsable = User::query()->where('uuid', $e['responsable'])->value('id') ?? throw new ErrorGasto('referencia_invalida', 'No existe el responsable.');

        try {
            $datos = new DatosGasto(
                sucursalId: (int) $id(Sucursal::class, $e['sucursal'], 'sucursal'),
                categoriaId: (int) $id(CategoriaGasto::class, $e['categoria'], 'categoria'),
                concepto: (string) $e['concepto'],
                subtotal: (string) $e['subtotal'],
                iva: isset($e['iva']) ? (string) $e['iva'] : null,
                fechaGasto: (string) $e['vigente_desde'],
                medioPago: MedioPagoGasto::from((string) $e['medio_pago']),
                nodoOperativoId: $id(NodoOperativo::class, $e['nodo'] ?? null, 'nodo'),
                centroCostoId: $id(CentroCosto::class, $e['centro_costo'] ?? null, 'centro_costo'),
                proveedorId: $id(ProveedorGasto::class, $e['proveedor'] ?? null, 'proveedor'),
                cuentaBancariaId: $id(CuentaBancaria::class, $e['cuenta_bancaria'] ?? null, 'cuenta_bancaria'),
                alcance: isset($e['alcance_atribucion']) ? AlcanceAtribucionGasto::from((string) $e['alcance_atribucion']) : null,
                atribuidoUsuarioId: $id(User::class, $e['atribuido_usuario'] ?? null, 'atribuido_usuario'),
                atribuidoRutaId: $id(Ruta::class, $e['atribuido_ruta'] ?? null, 'atribuido_ruta'),
            );
        } catch (InvalidArgumentException $ex) {
            throw new ErrorGasto('datos_invalidos', $ex->getMessage());
        }

        return [$datos, [
            'nombre' => (string) $e['nombre'],
            'responsable_id' => (int) $responsable,
            'periodicidad' => (string) $e['periodicidad'],
            'dia' => (int) $e['dia'],
            'vigente_desde' => (string) $e['vigente_desde'],
            'vigente_hasta' => $e['vigente_hasta'] ?? null,
        ]];
    }
}
