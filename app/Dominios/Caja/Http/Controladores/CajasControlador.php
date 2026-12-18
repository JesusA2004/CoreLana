<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Http\Controladores;

use App\Dominios\Caja\Acciones\InstalarDenominacionesBase;
use App\Dominios\Caja\Acciones\InstalarReglasContablesCaja;
use App\Dominios\Caja\Enums\EstadoCaja;
use App\Dominios\Caja\Enums\ModalidadCaja;
use App\Dominios\Caja\Enums\RolAsignacionCaja;
use App\Dominios\Caja\Enums\TipoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Http\Recursos\PresentadorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\Denominacion;
use App\Dominios\Caja\Modelos\DispositivoCaja;
use App\Dominios\Caja\Permisos;
use App\Dominios\Caja\Servicios\ServicioAsignacionesCaja;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Servicios\ServicioCatalogo;
use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Catálogo de cajas (CRUD sin borrado: se inactivan) y denominaciones.
 */
final class CajasControlador extends ControladorCaja
{
    public function index(Request $request): JsonResponse
    {
        // Sin verificación a nivel empresa: un usuario con ámbito de sucursal/nodo ve solo sus cajas
        // (filtro por caja con el ámbito de cada una).
        $usuario = $this->usuario($request);
        $filtros = $request->validate([
            'sucursal_uuid' => ['nullable', 'uuid'],
            'estado' => ['nullable', Rule::enum(EstadoCaja::class)],
            'tipo' => ['nullable', Rule::enum(TipoCaja::class)],
        ]);
        $sucursalId = isset($filtros['sucursal_uuid']) ? Sucursal::query()->where('uuid', $filtros['sucursal_uuid'])->value('id') : null;

        $cajas = Caja::query()
            ->when(isset($filtros['sucursal_uuid']), fn ($q) => $q->where('sucursal_id', $sucursalId ?? 0))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($filtros['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v))
            ->orderBy('codigo')
            ->limit(500)
            ->get()
            ->filter(fn (Caja $c) => $this->autorizador->puede($usuario, Permisos::CAJA_VER, $c->ambito()))
            ->values();

        return response()->json(['data' => $cajas->map(fn (Caja $c) => PresentadorCaja::caja($c))->all()]);
    }

    public function show(Request $request, string $caja): JsonResponse
    {
        $modelo = $this->buscarCaja($caja);
        $this->autorizar($request, Permisos::CAJA_VER, $modelo);

        return response()->json(['data' => PresentadorCaja::caja($modelo)]);
    }

    public function store(Request $request, Auditoria $auditoria, ServicioCatalogo $catalogo): JsonResponse
    {
        $datos = $request->validate($this->reglas(true));
        $sucursal = Sucursal::query()->where('uuid', $datos['sucursal_uuid'])->first()
            ?? throw new ErrorCaja('sucursal_no_encontrada', 'Sucursal no encontrada.', null, 404);
        $usuario = $this->usuario($request);
        $ambito = new AmbitoOperacion($this->contexto->idRequerido(), sucursalId: $sucursal->id);
        $this->autorizador->verificar($usuario, $datos['tipo'] === TipoCaja::Boveda->value ? Permisos::BOVEDA_CREAR : Permisos::CAJA_CREAR, $ambito);
        $encargado = isset($datos['encargado_uuid']) ? $this->buscarUsuario($datos['encargado_uuid'], 'encargado_uuid') : null;
        if ($encargado !== null) {
            $this->autorizador->verificar($usuario, Permisos::ASIGNACION_GESTIONAR, $ambito);
        }

        $atributos = $this->atributos($datos, $sucursal, $catalogo);
        // G12: la bóveda custodia de forma continua (recibe entregas de días anteriores y las deposita o
        // traslada después); por omisión no tiene ciclo diario. Puede activarse explícitamente.
        if ($datos['tipo'] === TipoCaja::Boveda->value && ! array_key_exists('requiere_ciclo_diario', $datos)) {
            $atributos['requiere_ciclo_diario'] = false;
        }
        if (Caja::query()->where('codigo', $atributos['codigo'])->exists()) {
            throw new ErrorCaja('codigo_duplicado', "Ya existe una caja con código {$atributos['codigo']}.", null, 409);
        }

        $caja = DB::transaction(function () use ($atributos, $auditoria, $encargado, $usuario) {
            $caja = Caja::query()->create($atributos + ['estado' => EstadoCaja::Activa]);
            $auditoria->registrar('caja.caja.crear', $caja, null, ['codigo' => $caja->codigo, 'tipo' => $caja->tipo->value]);
            if ($encargado !== null) {
                app(ServicioAsignacionesCaja::class)->asignar($caja->uuid, $encargado, RolAsignacionCaja::Encargado, $usuario, 'Alta de caja');
            }

            return $caja;
        });

        return response()->json(['data' => PresentadorCaja::caja($caja->refresh())], 201);
    }

    public function update(Request $request, string $caja, Auditoria $auditoria, ServicioCatalogo $catalogo): JsonResponse
    {
        $modelo = $this->buscarCaja($caja);
        $this->autorizar($request, $modelo->esBoveda() ? Permisos::BOVEDA_EDITAR : Permisos::CAJA_EDITAR, $modelo);
        $datos = $request->validate($this->reglas(false));
        $sucursal = Sucursal::query()->findOrFail($modelo->sucursal_id);
        $atributos = $this->atributos($datos, $sucursal, $catalogo, $modelo);
        unset($atributos['codigo'], $atributos['sucursal_id']);

        DB::transaction(function () use ($modelo, $atributos, $auditoria) {
            $antes = $modelo->only(array_keys($atributos));
            $modelo->fill($atributos)->save();
            $auditoria->registrar('caja.caja.editar', $modelo, self::serializable($antes), self::serializable($modelo->only(array_keys($atributos))));
        });

        return response()->json(['data' => PresentadorCaja::caja($modelo->refresh())]);
    }

    public function estado(Request $request, string $caja, Auditoria $auditoria): JsonResponse
    {
        $modelo = $this->buscarCaja($caja);
        $this->autorizar($request, Permisos::CAJA_CAMBIAR_ESTADO, $modelo);
        $datos = $request->validate(['estado' => ['required', Rule::enum(EstadoCaja::class)], 'motivo' => ['required', 'string', 'min:5', 'max:500']]);

        DB::transaction(function () use ($modelo, $datos, $auditoria) {
            $antes = $modelo->estado->value;
            $modelo->estado = EstadoCaja::from($datos['estado']);
            $modelo->save();
            $auditoria->registrar('caja.caja.cambiar_estado', $modelo, ['estado' => $antes], ['estado' => $modelo->estado->value], ['motivo' => $datos['motivo']]);
        });

        return response()->json(['data' => PresentadorCaja::caja($modelo)]);
    }

    /** Reemplaza la lista de dispositivos autorizados para operar la caja. */
    public function dispositivos(Request $request, string $caja, Auditoria $auditoria): JsonResponse
    {
        $modelo = $this->buscarCaja($caja);
        $usuario = $this->autorizar($request, Permisos::CAJA_DISPOSITIVOS, $modelo);
        $datos = $request->validate(['dispositivos' => ['present', 'array', 'max:50'], 'dispositivos.*' => ['uuid']]);
        $ids = Dispositivo::query()->whereIn('uuid', $datos['dispositivos'])->pluck('id')->all();
        if (count($ids) !== count(array_unique($datos['dispositivos']))) {
            throw new ErrorCaja('dispositivo_no_encontrado', 'Algún dispositivo no existe en la empresa.', null, 404);
        }

        DB::transaction(function () use ($modelo, $ids, $usuario, $auditoria) {
            DispositivoCaja::query()->where('caja_id', $modelo->id)->delete();
            foreach ($ids as $id) {
                DispositivoCaja::query()->create(['caja_id' => $modelo->id, 'dispositivo_id' => $id, 'autorizado_por' => $usuario->id]);
            }
            $auditoria->registrar('caja.caja.dispositivos', $modelo, null, ['dispositivos' => count($ids)]);
        });

        return response()->json(['data' => PresentadorCaja::caja($modelo)]);
    }

    public function denominaciones(Request $request): JsonResponse
    {
        $datos = $request->validate(['moneda' => ['nullable', 'regex:/^[A-Z]{3}$/'], 'caja_uuid' => ['nullable', 'uuid']]);
        // Con caja_uuid se evalúa en el ámbito de esa caja (cajero con ámbito de sucursal/nodo).
        $this->autorizar($request, Permisos::DENOMINACION_VER, isset($datos['caja_uuid']) ? $this->buscarCaja($datos['caja_uuid']) : null);
        $moneda = $datos['moneda'] ?? 'MXN';

        $lista = Denominacion::query()->where('moneda', $moneda)->orderBy('orden')->get();

        return response()->json(['data' => $lista->map(fn (Denominacion $d) => PresentadorCaja::denominacion($d))->all()]);
    }

    public function instalarDenominaciones(Request $request, InstalarDenominacionesBase $accion): JsonResponse
    {
        $this->autorizar($request, Permisos::DENOMINACION_GESTIONAR);
        $moneda = $request->validate(['moneda' => ['nullable', 'in:MXN']])['moneda'] ?? 'MXN';

        return response()->json(['data' => ['creadas' => $accion->ejecutar($moneda)]]);
    }

    /** Instala (idempotente) las reglas contables plantilla de Caja en la empresa en contexto. */
    public function instalarReglasContables(Request $request, InstalarReglasContablesCaja $accion): JsonResponse
    {
        $this->autorizar($request, Permisos::REGLAS_CONTABLES_INSTALAR);

        return response()->json(['data' => ['agregadas' => $accion->ejecutar()]]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function reglas(bool $alta): array
    {
        $req = $alta ? 'required' : 'sometimes';
        $monto = ['nullable', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'];

        return [
            'codigo' => [$alta ? 'required' : 'prohibited', 'string', 'max:40', 'regex:/^[A-Za-z0-9\-_.]+$/'],
            'nombre' => [$req, 'string', 'max:150'],
            'tipo' => [$req, Rule::enum(TipoCaja::class)],
            'sucursal_uuid' => [$alta ? 'required' : 'prohibited', 'uuid'],
            'nodo_uuid' => ['sometimes', 'nullable', 'uuid'],
            'responsable_uuid' => ['sometimes', 'nullable', 'uuid'],
            'moneda' => [$alta ? 'sometimes' : 'prohibited', 'regex:/^[A-Z]{3}$/'],
            'limite_efectivo' => ['sometimes', ...$monto],
            'fondo_fijo' => ['sometimes', ...$monto],
            'tolerancia_diferencia' => ['sometimes', ...$monto],
            'permite_pagos' => ['sometimes', 'boolean'],
            'permite_desembolsos' => ['sometimes', 'boolean'],
            'una_sesion_por_usuario' => ['sometimes', 'boolean'],
            'requiere_dispositivo_autorizado' => ['sometimes', 'boolean'],
            'cuenta_contable_efectivo' => ['sometimes', 'string', 'max:40'],
            'modalidad' => ['sometimes', Rule::enum(ModalidadCaja::class)],
            'conserva_fondo_fijo' => ['sometimes', 'boolean'],
            'requiere_ciclo_diario' => ['sometimes', 'boolean'],
            'encargado_uuid' => [$alta ? 'sometimes' : 'prohibited', 'nullable', 'uuid'],
        ];
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private function atributos(array $datos, Sucursal $sucursal, ServicioCatalogo $catalogo, ?Caja $actual = null): array
    {
        $atributos = array_intersect_key($datos, array_flip([
            'codigo', 'nombre', 'tipo', 'moneda', 'limite_efectivo', 'fondo_fijo', 'tolerancia_diferencia', 'permite_pagos',
            'permite_desembolsos', 'una_sesion_por_usuario', 'requiere_dispositivo_autorizado', 'cuenta_contable_efectivo',
            'modalidad', 'conserva_fondo_fijo', 'requiere_ciclo_diario',
        ]));
        foreach (['fondo_fijo', 'tolerancia_diferencia'] as $campo) {
            if (array_key_exists($campo, $atributos) && $atributos[$campo] === null) {
                $atributos[$campo] = '0.00';
            }
        }
        $atributos['sucursal_id'] = $sucursal->id;

        if (array_key_exists('nodo_uuid', $datos)) {
            $nodo = $datos['nodo_uuid'] !== null ? NodoOperativo::query()->where('uuid', $datos['nodo_uuid'])->first() : null;
            if ($datos['nodo_uuid'] !== null && ($nodo === null || $nodo->sucursal_id !== $sucursal->id)) {
                throw new ErrorCaja('nodo_invalido', 'El nodo no existe o no pertenece a la sucursal de la caja.');
            }
            $atributos['nodo_operativo_id'] = $nodo?->id;
        }
        if (array_key_exists('responsable_uuid', $datos)) {
            $atributos['responsable_usuario_id'] = $datos['responsable_uuid'] !== null
                ? (User::query()->where('uuid', $datos['responsable_uuid'])->value('id') ?? throw new ErrorCaja('usuario_no_encontrado', 'Responsable no encontrado.', null, 404))
                : null;
        }

        $cuenta = $atributos['cuenta_contable_efectivo'] ?? ($actual === null ? '1.1.01' : null);
        if ($cuenta !== null) {
            try {
                $catalogoId = $catalogo->catalogoVigente()->id;
            } catch (Throwable) {
                throw new ErrorCaja('sin_catalogo_contable', 'La empresa no tiene catálogo contable vigente.');
            }
            $valida = CuentaContable::query()->where('catalogo_id', $catalogoId)->where('codigo', $cuenta)
                ->where('acepta_movimientos', true)->where('activa', true)->exists();
            if (! $valida) {
                throw new ErrorCaja('cuenta_invalida', "La cuenta {$cuenta} no existe o no es de detalle activa en el catálogo vigente.");
            }
            $atributos['cuenta_contable_efectivo'] = $cuenta;
        }

        return $atributos;
    }

    /**
     * @param  array<string, mixed>  $valores
     * @return array<string, mixed>
     */
    private static function serializable(array $valores): array
    {
        return array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : ($v instanceof \Stringable ? (string) $v : $v), $valores);
    }
}
