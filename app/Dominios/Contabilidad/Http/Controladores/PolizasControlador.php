<?php

namespace App\Dominios\Contabilidad\Http\Controladores;

use App\Dominios\Contabilidad\Datos\DatosPartida;
use App\Dominios\Contabilidad\Datos\DatosPoliza;
use App\Dominios\Contabilidad\Datos\DimensionesContables;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Enums\EstadoPoliza;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Dominios\Contabilidad\Http\Recursos\PolizaRecurso;
use App\Dominios\Contabilidad\Http\Solicitudes\GuardarPolizaSolicitud;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\PartidaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Permisos;
use App\Dominios\Contabilidad\Servicios\ServicioCatalogo;
use App\Dominios\Contabilidad\Servicios\ServicioPolizas;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use InvalidArgumentException;

final class PolizasControlador extends ControladorContable
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::POLIZA_VER);
        $filtros = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
            'estado' => ['nullable', 'in:borrador,contabilizada'],
            'tipo' => ['nullable', 'in:diario,ingreso,egreso,ajuste,cierre,reverso'],
            'evento_tipo' => ['nullable', 'string', 'max:100'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $polizas = Poliza::query()
            ->with(['polizaReversada', 'reverso'])
            ->when($filtros['desde'] ?? null, fn ($q, $v) => $q->where('fecha_contable', '>=', $v))
            ->when($filtros['hasta'] ?? null, fn ($q, $v) => $q->where('fecha_contable', '<=', $v))
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('estado', $v))
            ->when($filtros['tipo'] ?? null, fn ($q, $v) => $q->where('tipo', $v))
            ->when($filtros['evento_tipo'] ?? null, fn ($q, $v) => $q->where('evento_tipo', $v))
            ->orderByDesc('fecha_contable')
            ->orderByDesc('id')
            ->cursorPaginate((int) ($filtros['por_pagina'] ?? 50));

        return PolizaRecurso::collection($polizas);
    }

    public function show(Request $request, Poliza $poliza): PolizaRecurso
    {
        $this->autorizar($request, Permisos::POLIZA_VER);

        return new PolizaRecurso($poliza->load(['partidas.cuenta', 'polizaReversada', 'reverso']));
    }

    /**
     * Captura de póliza manual (borrador o contabilizada si contabilizar=true). Idempotente.
     */
    public function store(GuardarPolizaSolicitud $request, ServicioPolizas $servicio, ServicioCatalogo $catalogo, Idempotencia $idempotencia): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::POLIZA_CREAR);
        $datos = $request->validated();
        $contabilizar = (bool) ($datos['contabilizar'] ?? false);

        $partidas = $this->construirPartidas($datos['partidas'], $catalogo);
        if ($contabilizar) {
            $total = Decimal::sumar(array_map(fn (DatosPartida $p) => $p->cargo, $partidas));
            $this->autorizar($request, Permisos::POLIZA_CONTABILIZAR, $total);
        }

        $resultado = $idempotencia->ejecutar('contabilidad.poliza.crear', $this->claveIdempotencia($request), $datos, function () use ($servicio, $datos, $partidas, $contabilizar, $usuario) {
            $poliza = $servicio->crearBorrador(new DatosPoliza(
                tipo: TipoPoliza::from($datos['tipo']),
                fechaContable: CarbonImmutable::createFromFormat('!Y-m-d', $datos['fecha_contable']) ?: throw new ErrorContable('Fecha inválida.'),
                concepto: $datos['concepto'],
                moneda: $datos['moneda'] ?? null,
                tipoCambio: isset($datos['tipo_cambio']) ? BigDecimal::of($datos['tipo_cambio']) : null,
                creadaPor: $usuario->id,
            ), $partidas);

            if ($contabilizar) {
                $poliza = $servicio->contabilizar($poliza, $usuario->id);
            }

            return $this->resultado($poliza);
        }, $usuario->id);

        return response()->json($resultado->respuesta, $resultado->repetida ? 200 : 201);
    }

    public function contabilizar(Request $request, Poliza $poliza, ServicioPolizas $servicio, Idempotencia $idempotencia): JsonResponse
    {
        $total = BigDecimal::of((string) (PartidaContable::query()->where('poliza_id', $poliza->id)->sum('cargo') ?: '0'));
        $usuario = $this->autorizar($request, Permisos::POLIZA_CONTABILIZAR, $total);

        $resultado = $idempotencia->ejecutar('contabilidad.poliza.contabilizar', $this->claveIdempotencia($request), ['poliza' => $poliza->uuid], function () use ($servicio, $poliza, $usuario) {
            return $this->resultado($servicio->contabilizar($poliza, $usuario->id));
        }, $usuario->id);

        return response()->json($resultado->respuesta);
    }

    public function reversar(Request $request, Poliza $poliza, ServicioPolizas $servicio, Idempotencia $idempotencia): JsonResponse
    {
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:1000'],
            'fecha_contable' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $total = BigDecimal::of((string) (PartidaContable::query()->where('poliza_id', $poliza->id)->sum('cargo') ?: '0'));
        $usuario = $this->autorizar($request, Permisos::POLIZA_REVERSAR, $total);

        $resultado = $idempotencia->ejecutar('contabilidad.poliza.reversar', $this->claveIdempotencia($request), ['poliza' => $poliza->uuid] + $datos, function () use ($servicio, $poliza, $datos, $usuario) {
            $fecha = isset($datos['fecha_contable']) ? (CarbonImmutable::createFromFormat('!Y-m-d', $datos['fecha_contable']) ?: null) : null;

            return $this->resultado($servicio->reversar($poliza, $datos['motivo'], $usuario->id, $fecha, $usuario->id));
        }, $usuario->id);

        return response()->json($resultado->respuesta, $resultado->repetida ? 200 : 201);
    }

    public function destroy(Request $request, Poliza $poliza, ServicioPolizas $servicio): JsonResponse
    {
        $this->autorizar($request, Permisos::POLIZA_ELIMINAR_BORRADOR);
        if ($poliza->estado !== EstadoPoliza::Borrador) {
            throw new ErrorContable('Una póliza contabilizada no se elimina: se revierte.');
        }
        $servicio->eliminarBorrador($poliza);

        return response()->json(null, 204);
    }

    private function resultado(Poliza $poliza): ResultadoOperacion
    {
        $poliza->load(['partidas.cuenta', 'polizaReversada', 'reverso']);

        return new ResultadoOperacion(
            ['data' => (new PolizaRecurso($poliza))->resolve()],
            $poliza->getMorphClass(),
            $poliza->id,
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $entrada
     * @return list<DatosPartida>
     */
    private function construirPartidas(array $entrada, ServicioCatalogo $catalogo): array
    {
        $codigos = array_values(array_unique(array_map(fn (array $p) => (string) $p['cuenta'], $entrada)));
        $cuentas = CuentaContable::query()
            ->where('catalogo_id', $catalogo->catalogoVigente()->id)
            ->whereIn('codigo', $codigos)
            ->pluck('id', 'codigo');

        $partidas = [];
        foreach ($entrada as $i => $p) {
            $codigo = (string) $p['cuenta'];
            if (! $cuentas->has($codigo)) {
                throw new ErrorContable("Partida {$i}: la cuenta {$codigo} no existe en el catálogo vigente.");
            }

            try {
                $partidas[] = new DatosPartida(
                    cuentaId: (int) $cuentas->get($codigo),
                    cargo: (string) ($p['cargo'] ?? '0'),
                    abono: (string) ($p['abono'] ?? '0'),
                    descripcion: $p['descripcion'] ?? null,
                    tercero: isset($p['tercero_tipo']) ? new TerceroContable((string) $p['tercero_tipo'], null, (string) $p['tercero_uuid']) : null,
                    dimensiones: isset($p['centro_costo']) ? new DimensionesContables(centroCosto: (string) $p['centro_costo']) : null,
                    moneda: $p['moneda'] ?? null,
                    tipoCambio: isset($p['tipo_cambio']) ? BigDecimal::of((string) $p['tipo_cambio']) : null,
                );
            } catch (InvalidArgumentException $e) {
                throw new ErrorContable("Partida {$i}: {$e->getMessage()}");
            }
        }

        return $partidas;
    }
}
