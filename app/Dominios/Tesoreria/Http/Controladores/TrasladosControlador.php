<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Enums\TipoTraslado;
use App\Dominios\Tesoreria\Http\Recursos\TrasladoRecurso;
use App\Dominios\Tesoreria\Modelos\Fondeo;
use App\Dominios\Tesoreria\Modelos\Remesa;
use App\Dominios\Tesoreria\Modelos\TrasladoTesoreria;
use App\Dominios\Tesoreria\Servicios\ServicioTraslados;
use App\Nucleo\Rendimiento\PrecargaUuids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Acciones comunes de fondeos y remesas. Toda acción que cambia estado exige Idempotency-Key;
 * la autorización de negocio (permiso, ámbito, monto, segregación, dual) la aplica ServicioTraslados.
 */
abstract class TrasladosControlador extends ControladorTesoreria
{
    abstract protected function tipo(): TipoTraslado;

    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, $this->tipo()->permiso('ver'));
        $f = $request->validate([
            'estado' => ['nullable', 'in:solicitado,autorizado,enviado,recibido,rechazado,cancelado'],
            'por_pagina' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $pagina = $this->consulta()
            ->when($f['estado'] ?? null, fn (Builder $q, $v) => $q->where('estado', $v))
            ->orderByDesc('id')
            ->cursorPaginate((int) ($f['por_pagina'] ?? 50));

        // uuid de cuentas y sucursales precargados en lote (sin N+1).
        return PrecargaUuids::durante($pagina->items(), [
            'cuenta_bancaria_origen_id' => 'cuentas_bancarias', 'destino_cuenta_bancaria_id' => 'cuentas_bancarias',
            'origen_sucursal_id' => 'sucursales', 'destino_sucursal_id' => 'sucursales',
        ], fn () => TrasladoRecurso::collection($pagina)->response($request));
    }

    public function show(Request $request, string $traslado): TrasladoRecurso
    {
        $modelo = $this->buscar($traslado);
        $this->autorizar($request, $this->tipo()->permiso('ver'), $modelo->sucursalAmbito());

        return new TrasladoRecurso($modelo);
    }

    public function autorizarTraslado(Request $request, string $traslado, ServicioTraslados $servicio): JsonResponse
    {
        $modelo = $this->buscar($traslado);

        return $this->accion($request, 'autorizar', $modelo, [], fn () => $servicio->autorizar($modelo, $this->usuario($request)));
    }

    public function enviar(Request $request, string $traslado, ServicioTraslados $servicio): JsonResponse
    {
        $modelo = $this->buscar($traslado);
        $datos = $request->validate([
            'referencia' => ['nullable', 'string', 'max:100'],
            'fecha_valor' => ['nullable', 'date_format:Y-m-d'],
            'evidencia' => ['nullable', 'array'],
            'evidencia.folio' => ['nullable', 'string', 'max:100'],
            'evidencia.archivo_hash' => ['nullable', 'string', 'size:64'],
            'evidencia.archivo_ruta' => ['nullable', 'string', 'max:500'],
            'evidencia.descripcion' => ['nullable', 'string', 'max:300'],
        ]);

        return $this->accion($request, 'enviar', $modelo, $datos, fn () => $servicio->enviar($modelo, $this->usuario($request), $datos));
    }

    public function confirmarRecepcion(Request $request, string $traslado, ServicioTraslados $servicio): JsonResponse
    {
        $modelo = $this->buscar($traslado);
        $datos = $request->validate([
            'fecha' => ['nullable', 'date_format:Y-m-d'],
            'evidencia' => ['nullable', 'array'],
            'evidencia.folio' => ['nullable', 'string', 'max:100'],
            'evidencia.archivo_hash' => ['nullable', 'string', 'size:64'],
            'evidencia.archivo_ruta' => ['nullable', 'string', 'max:500'],
            'evidencia.descripcion' => ['nullable', 'string', 'max:300'],
        ]);

        return $this->accion($request, 'confirmar_recepcion', $modelo, $datos, fn () => $servicio->confirmarRecepcion($modelo, $this->usuario($request), $datos));
    }

    public function rechazar(Request $request, string $traslado, ServicioTraslados $servicio): JsonResponse
    {
        $modelo = $this->buscar($traslado);
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:500']]);

        return $this->accion($request, 'rechazar', $modelo, $datos, fn () => $servicio->rechazar($modelo, $this->usuario($request), $datos['motivo']));
    }

    public function cancelar(Request $request, string $traslado, ServicioTraslados $servicio): JsonResponse
    {
        $modelo = $this->buscar($traslado);
        $datos = $request->validate(['motivo' => ['required', 'string', 'max:500']]);

        return $this->accion($request, 'cancelar', $modelo, $datos, fn () => $servicio->cancelar($modelo, $this->usuario($request), $datos['motivo']));
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  \Closure(): TrasladoTesoreria  $operacion
     */
    protected function accion(Request $request, string $accion, TrasladoTesoreria $modelo, array $datos, \Closure $operacion): JsonResponse
    {
        $this->usuario($request);

        return $this->idempotente($request, 'tesoreria.'.$this->tipo()->value.'.'.$accion, $datos + ['traslado' => $modelo->uuid], function () use ($operacion, $request) {
            $t = $operacion();

            return [['data' => (new TrasladoRecurso($t))->toArray($request)], $t];
        }, 200);
    }

    /**
     * @return Builder<Fondeo>|Builder<Remesa>
     */
    protected function consulta(): Builder
    {
        return $this->tipo() === TipoTraslado::Fondeo ? Fondeo::query() : Remesa::query();
    }

    protected function buscar(string $uuid): TrasladoTesoreria
    {
        /** @var TrasladoTesoreria $modelo */
        $modelo = $this->consulta()->where('uuid', $uuid)->firstOrFail();

        return $modelo;
    }
}
