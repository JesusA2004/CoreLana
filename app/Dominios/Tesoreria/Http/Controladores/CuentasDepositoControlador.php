<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Tesoreria\Http\Recursos\CuentaDepositoRecurso;
use App\Dominios\Tesoreria\Modelos\CuentaDepositoCliente;
use App\Dominios\Tesoreria\Permisos;
use App\Dominios\Tesoreria\Servicios\ResolutorCuentaDeposito;
use App\Dominios\Tesoreria\Servicios\ServicioCuentasDeposito;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Configuración versionada de la cuenta de depósito para clientes y su resolución en vivo.
 */
final class CuentasDepositoControlador extends ControladorTesoreria
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::CUENTA_DEPOSITO_VER);
        $f = $request->validate(['solo_vigentes' => ['nullable', 'boolean'], 'alcance' => ['nullable', 'in:empresa,region,producto,sucursal,producto_sucursal']]);
        $this->resolverCompleta($request);
        $ahora = CarbonImmutable::now();

        $configs = CuentaDepositoCliente::query()->with('cuentaBancaria.banco')
            ->when($f['alcance'] ?? null, fn ($q, $v) => $q->where('alcance', $v))
            ->when($request->boolean('solo_vigentes'), fn ($q) => $q->where('vigente_desde', '<=', $ahora)->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', $ahora)))
            ->orderBy('clave_alcance')->orderByDesc('vigente_desde')->get();

        return CuentaDepositoRecurso::collection($configs);
    }

    public function store(Request $request, ServicioCuentasDeposito $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::CUENTA_DEPOSITO_CONFIGURAR);
        $datos = $request->validate([
            'cuenta_bancaria' => ['required', 'uuid'],
            'region' => ['nullable', 'uuid'],
            'sucursal' => ['nullable', 'uuid'],
            'producto' => ['nullable', 'uuid'],
            'vigente_desde' => ['nullable', 'date'],
            'beneficiario' => ['nullable', 'string', 'max:250'],
            'instrucciones' => ['nullable', 'string', 'max:2000'],
            'convenio' => ['nullable', 'string', 'max:40'],
        ]);

        $config = $servicio->configurar($datos, $usuario->id);

        return (new CuentaDepositoRecurso($config->load('cuentaBancaria.banco')))->response()->setStatusCode(201);
    }

    public function cerrar(Request $request, CuentaDepositoCliente $configuracion, ServicioCuentasDeposito $servicio): CuentaDepositoRecurso
    {
        $usuario = $this->autorizar($request, Permisos::CUENTA_DEPOSITO_CERRAR);
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:300']]);

        return new CuentaDepositoRecurso($servicio->cerrar($configuracion, $datos['motivo'], $usuario->id)->load('cuentaBancaria.banco'));
    }

    /**
     * Uso interno: GET /api/v1/tesoreria/cuenta-deposito?sucursal=uuid&producto=uuid
     * (la app del cliente usará su propio endpoint, ver docs/tesoreria.md).
     */
    public function resolver(Request $request, ResolutorCuentaDeposito $resolutor): JsonResponse
    {
        $f = $request->validate(['sucursal' => ['nullable', 'uuid'], 'producto' => ['nullable', 'uuid'], 'completa' => ['nullable', 'boolean']]);
        $sucursalId = isset($f['sucursal']) ? Sucursal::query()->where('uuid', $f['sucursal'])->value('id') : null;
        if (isset($f['sucursal']) && $sucursalId === null) {
            abort(404, 'Sucursal inexistente.');
        }
        $productoId = isset($f['producto']) ? ProductoCrediticio::query()->where('uuid', $f['producto'])->value('id') : null;
        if (isset($f['producto']) && $productoId === null) {
            abort(404, 'Producto inexistente.');
        }
        $this->autorizar($request, Permisos::CUENTA_DEPOSITO_VER, $sucursalId !== null ? (int) $sucursalId : null);

        $resuelta = $resolutor->paraContexto($sucursalId !== null ? (int) $sucursalId : null, $productoId !== null ? (int) $productoId : null);
        if ($resuelta === null) {
            return response()->json(['message' => 'No hay cuenta de depósito configurada para ese ámbito.', 'codigo' => 'tesoreria.sin_cuenta_deposito'], 404);
        }

        return response()->json(['data' => $resuelta->aArreglo($this->resolverCompleta($request))], 200, ['Cache-Control' => 'no-store']);
    }
}
