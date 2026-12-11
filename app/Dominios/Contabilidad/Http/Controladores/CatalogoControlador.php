<?php

namespace App\Dominios\Contabilidad\Http\Controladores;

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Contabilidad\Http\Recursos\CuentaRecurso;
use App\Dominios\Contabilidad\Http\Solicitudes\ActualizarCuentaSolicitud;
use App\Dominios\Contabilidad\Http\Solicitudes\GuardarCuentaSolicitud;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Dominios\Contabilidad\Permisos;
use App\Dominios\Contabilidad\Servicios\ServicioCatalogo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class CatalogoControlador extends ControladorContable
{
    public function cuentas(Request $request, ServicioCatalogo $catalogo): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::CATALOGO_VER);

        $cuentas = CuentaContable::query()
            ->with('padre')
            ->where('catalogo_id', $catalogo->catalogoVigente()->id)
            ->when($request->boolean('solo_detalle'), fn ($q) => $q->where('acepta_movimientos', true))
            ->orderByRaw('codigo COLLATE "C"')
            ->get();

        return CuentaRecurso::collection($cuentas);
    }

    public function instalar(Request $request, InstalarCatalogoBase $instalar): JsonResponse
    {
        $this->autorizar($request, Permisos::CATALOGO_INSTALAR);
        $catalogo = $instalar->ejecutar();

        return response()->json(['data' => [
            'uuid' => $catalogo->uuid,
            'version' => $catalogo->version,
            'es_plantilla' => $catalogo->es_plantilla,
            'aviso' => 'Catálogo PLANTILLA: requiere validación del contador antes de operar.',
        ]], 201);
    }

    public function crearCuenta(GuardarCuentaSolicitud $request, ServicioCatalogo $catalogo): JsonResponse
    {
        $this->autorizar($request, Permisos::CUENTA_CREAR);

        /** @var array{codigo: string, nombre: string, padre?: string|null, tipo?: string|null, naturaleza?: string|null, acepta_movimientos?: bool, requiere_auxiliar?: bool, moneda?: string|null, codigo_agrupador?: string|null} $datos */
        $datos = $request->validated();
        $cuenta = $catalogo->crearCuenta($datos);
        $cuenta->load('padre');

        return (new CuentaRecurso($cuenta))->response()->setStatusCode(201);
    }

    public function actualizarCuenta(ActualizarCuentaSolicitud $request, CuentaContable $cuenta, ServicioCatalogo $catalogo): CuentaRecurso
    {
        $this->autorizar($request, Permisos::CUENTA_EDITAR);

        /** @var array{nombre?: string, activa?: bool, requiere_auxiliar?: bool, codigo_agrupador?: string|null} $cambios */
        $cambios = $request->validated();
        $actualizada = $catalogo->actualizarCuenta($cuenta, $cambios);
        $actualizada->load('padre');

        return new CuentaRecurso($actualizada);
    }

    public function reglas(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::REGLA_VER);

        $reglas = ReglaContabilizacion::query()
            ->with(['lineas.cuentaCargo', 'lineas.cuentaAbono'])
            ->orderBy('evento')
            ->orderBy('vigente_desde')
            ->get();

        return response()->json(['data' => $reglas->map(fn (ReglaContabilizacion $r) => [
            'uuid' => $r->uuid,
            'evento' => $r->evento,
            'tipo_poliza' => $r->tipo_poliza->value,
            'descripcion' => $r->descripcion,
            'vigente_desde' => $r->vigente_desde->toDateString(),
            'vigente_hasta' => $r->vigente_hasta?->toDateString(),
            'activa' => $r->activa,
            'es_plantilla' => $r->es_plantilla,
            'por_producto' => $r->producto_id !== null,
            'lineas' => $r->lineas->map(fn (LineaReglaContabilizacion $l) => [
                'concepto' => $l->concepto,
                'cargo' => $l->cuentaCargo->codigo ?? '@'.$l->variable_cargo,
                'abono' => $l->cuentaAbono->codigo ?? '@'.$l->variable_abono,
                'tercero_cargo' => $l->tercero_cargo,
                'tercero_abono' => $l->tercero_abono,
            ])->all(),
        ])->all()]);
    }
}
