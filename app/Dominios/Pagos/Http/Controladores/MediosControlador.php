<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Http\Controladores;

use App\Dominios\Pagos\Acciones\InstalarMediosPagoBase;
use App\Dominios\Pagos\Enums\TipoMedioPago;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Http\Recursos\PresentadorPago;
use App\Dominios\Pagos\Modelos\MedioPago;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Catálogo de medios de pago de la empresa. */
final class MediosControlador extends ControladorPagos
{
    public function index(Request $request, InstalarMediosPagoBase $base): JsonResponse
    {
        $this->autorizar($request, Permisos::MEDIO_VER);
        if (! MedioPago::query()->exists()) {
            DB::transaction(fn () => $base->ejecutar());
        }

        return response()->json(['data' => MedioPago::query()->orderBy('codigo')->get()->map(fn (MedioPago $m) => PresentadorPago::medio($m))->all()]);
    }

    public function store(Request $request, Auditoria $auditoria): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::MEDIO_CREAR);
        $d = $request->validate([
            'codigo' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,39}$/'],
            'nombre' => ['required', 'string', 'max:120'],
            'tipo' => ['required', Rule::enum(TipoMedioPago::class)],
            'requiere_caja' => ['boolean'],
            'requiere_referencia' => ['boolean'],
            'cuenta_bancaria_uuid' => ['nullable', 'uuid'],
            'cuenta_contable' => ['nullable', 'string', 'max:40'],
        ]);
        if (MedioPago::query()->where('codigo', $d['codigo'])->exists()) {
            throw new ErrorPago('medio_duplicado', 'Ya existe un medio con ese código.', null, 409);
        }
        $medio = DB::transaction(function () use ($d, $usuario, $auditoria) {
            $medio = MedioPago::query()->create([
                'codigo' => $d['codigo'], 'nombre' => $d['nombre'], 'tipo' => $d['tipo'],
                'requiere_caja' => (bool) ($d['requiere_caja'] ?? false), 'requiere_referencia' => (bool) ($d['requiere_referencia'] ?? false),
                'cuenta_bancaria_id' => $this->cuentaBancaria($d['cuenta_bancaria_uuid'] ?? null),
                'cuenta_contable' => $d['cuenta_contable'] ?? null, 'activo' => true, 'creado_por' => $usuario->id,
            ]);
            $auditoria->registrar('pagos.medio.creado', $medio, null, PresentadorPago::medio($medio));

            return $medio;
        });

        return response()->json(['data' => PresentadorPago::medio($medio)], 201);
    }

    public function update(Request $request, string $medio, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, Permisos::MEDIO_EDITAR);
        $d = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:120'],
            'activo' => ['sometimes', 'boolean'],
            'requiere_referencia' => ['sometimes', 'boolean'],
            'cuenta_bancaria_uuid' => ['sometimes', 'nullable', 'uuid'],
            'cuenta_contable' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        /** @var MedioPago $modelo */
        $modelo = MedioPago::query()->where('uuid', $medio)->first() ?? throw ErrorPago::noEncontrado('Medio de pago');
        DB::transaction(function () use ($modelo, $d, $auditoria) {
            $antes = PresentadorPago::medio($modelo);
            if (array_key_exists('cuenta_bancaria_uuid', $d)) {
                $d['cuenta_bancaria_id'] = $this->cuentaBancaria($d['cuenta_bancaria_uuid']);
                unset($d['cuenta_bancaria_uuid']);
            }
            $modelo->fill($d)->save();
            $auditoria->registrar('pagos.medio.editado', $modelo, $antes, PresentadorPago::medio($modelo));
        });

        return response()->json(['data' => PresentadorPago::medio($modelo)]);
    }

    private function cuentaBancaria(?string $uuid): ?int
    {
        if ($uuid === null) {
            return null;
        }
        $id = CuentaBancaria::query()->where('uuid', $uuid)->value('id');

        return $id !== null ? (int) $id : throw new ErrorPago('cuenta_bancaria_no_encontrada', 'Cuenta bancaria no encontrada.', null, 404);
    }
}
