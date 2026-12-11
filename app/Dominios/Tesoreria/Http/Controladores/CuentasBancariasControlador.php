<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Http\Recursos\CuentaBancariaRecurso;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Permisos;
use App\Dominios\Tesoreria\Servicios\ServicioCuentasBancarias;
use App\Dominios\Tesoreria\Servicios\ServicioPosicionEfectivo;
use App\Nucleo\Dinero\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class CuentasBancariasControlador extends ControladorTesoreria
{
    private const RELACIONES = ['banco', 'sucursal', 'cuentaContable'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::CUENTA_VER);
        $filtros = $request->validate([
            'estado' => ['nullable', 'in:activa,inactiva'],
            'tipo' => ['nullable', 'in:operativa,concentradora,dispersion,recaudacion,nomina'],
        ]);
        $this->resolverCompleta($request);

        $cuentas = CuentaBancaria::query()->with(self::RELACIONES)
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($filtros['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v))
            ->orderBy('alias')->get();

        return CuentaBancariaRecurso::collection($cuentas);
    }

    public function show(Request $request, CuentaBancaria $cuenta): CuentaBancariaRecurso
    {
        $this->autorizar($request, Permisos::CUENTA_VER);
        $this->resolverCompleta($request, $cuenta);

        return new CuentaBancariaRecurso($cuenta->load(self::RELACIONES));
    }

    public function store(Request $request, ServicioCuentasBancarias $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::CUENTA_CREAR);
        $datos = $request->validate([
            'banco' => ['required', 'uuid'],
            'alias' => ['required', 'string', 'max:100'],
            'titular' => ['required', 'string', 'max:250'],
            'numero_cuenta' => ['required', 'string', 'max:30'],
            'clabe' => ['nullable', 'string', 'max:30'],
            'moneda' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'tipo' => ['required', 'in:operativa,concentradora,dispersion,recaudacion,nomina'],
            'sucursal' => ['nullable', 'uuid'],
            'cuenta_contable' => ['nullable', 'uuid'],
            'saldo_apertura' => ['nullable', 'string', 'regex:/^-?\d+(\.\d{1,2})?$/'],
            'fecha_apertura' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $cuenta = $servicio->crear($datos, $usuario->id);

        return (new CuentaBancariaRecurso($cuenta->load(self::RELACIONES)))->response()->setStatusCode(201);
    }

    public function update(Request $request, CuentaBancaria $cuenta, ServicioCuentasBancarias $servicio): CuentaBancariaRecurso
    {
        $this->autorizar($request, Permisos::CUENTA_EDITAR);
        $datos = $request->validate([
            'alias' => ['sometimes', 'string', 'max:100'],
            'titular' => ['sometimes', 'string', 'max:250'],
            'tipo' => ['sometimes', 'in:operativa,concentradora,dispersion,recaudacion,nomina'],
            'estado' => ['sometimes', 'in:activa,inactiva'],
            'sucursal' => ['sometimes', 'nullable', 'uuid'],
            'cuenta_contable' => ['sometimes', 'nullable', 'uuid'],
            'clabe' => ['sometimes', 'nullable', 'string', 'max:30'],
        ]);

        return new CuentaBancariaRecurso($servicio->actualizar($cuenta, $datos)->load(self::RELACIONES));
    }

    public function integracion(Request $request, CuentaBancaria $cuenta, ServicioCuentasBancarias $servicio): JsonResponse
    {
        $this->autorizar($request, Permisos::CUENTA_CONFIGURAR_INTEGRACION);
        $datos = $request->validate([
            'credenciales' => ['present', 'array'],
            'credenciales.*' => ['string', 'max:2000'],
        ]);
        $servicio->configurarIntegracion($cuenta, $datos['credenciales']);

        return response()->json(['integracion_configurada' => $datos['credenciales'] !== []]);
    }

    public function saldo(Request $request, CuentaBancaria $cuenta, ServicioPosicionEfectivo $posicion): JsonResponse
    {
        $this->autorizar($request, Permisos::POSICION_VER);
        $datos = $request->validate(['al' => ['nullable', 'date_format:Y-m-d']]);
        $al = isset($datos['al']) ? CarbonImmutable::createFromFormat('!Y-m-d', $datos['al']) : null;

        return response()->json(['data' => [
            'cuenta_bancaria_uuid' => $cuenta->uuid,
            'al' => $al?->toDateString(),
            'saldo' => Decimal::texto($posicion->saldoCuenta($cuenta, $al ?: null)),
            'moneda' => $cuenta->moneda,
        ]]);
    }
}
