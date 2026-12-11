<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Http\Controladores;

use App\Dominios\Creditos\Datos\DatosCargo;
use App\Dominios\Creditos\Datos\DatosCondonacion;
use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Http\Recursos\PresentadorCredito;
use App\Dominios\Creditos\Modelos\CalendarioPago;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\MovimientoCredito;
use App\Dominios\Creditos\Modelos\VersionCondicionesCredito;
use App\Dominios\Creditos\Permisos;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\ServicioCartera;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Consulta de créditos (listado con cursor, detalle, calendario, movimientos, estado de cuenta,
 * cotización) y operaciones sensibles (condonación, cargos).
 */
final class CreditosControlador extends ControladorCreditos
{
    public function index(Request $request, ServicioCartera $cartera): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::CREDITO_VER);
        $f = $request->validate([
            'numero_contrato' => ['sometimes', 'string', 'max:21', 'regex:/^[A-Za-z0-9]+\*?$/'],
            'nombre' => ['sometimes', 'string', 'min:3', 'max:100'],
            'cliente' => ['sometimes', 'uuid'],
            'sucursal' => ['sometimes', 'uuid'],
            'ruta' => ['sometimes', 'uuid'],
            'gestor' => ['sometimes', 'uuid'],
            'estado' => ['sometimes', 'array'],
            'estado.*' => [Rule::enum(EstadoCredito::class)],
            'tramo' => ['sometimes', Rule::in(['0', '1-30', '31-60', '61-90', '91-120', '>120'])],
            'dias_atraso_min' => ['sometimes', 'integer', 'min:0'],
            'dias_atraso_max' => ['sometimes', 'integer', 'min:0'],
            'por_pagina' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $q = Credito::query()->with('saldo')->orderByDesc('creditos.id');
        $this->filtrarPorAlcance($q, $usuario, Permisos::CREDITO_VER);
        $filtro = array_intersect_key($f, array_flip(['numero_contrato', 'nombre', 'estado', 'tramo', 'dias_atraso_min', 'dias_atraso_max']));
        $filtro['sucursal_id'] = $this->idPorUuid('sucursales', $f['sucursal'] ?? null, 'sucursal');
        $filtro['ruta_id'] = $this->idPorUuid('rutas', $f['ruta'] ?? null, 'ruta');
        $cartera->aplicarFiltro($q, array_filter($filtro, fn ($v) => $v !== null));
        if (isset($f['cliente'])) {
            $q->where('creditos.cliente_id', $this->idPorUuid('clientes', $f['cliente'], 'cliente'));
        }
        if (isset($f['gestor'])) {
            $gestor = $this->buscarUsuarioId($f['gestor'], 'gestor');
            $q->whereExists(fn ($s) => $s->selectRaw('1')->from('asignaciones_cartera as a')->whereColumn('a.credito_id', 'creditos.id')
                ->where('a.usuario_id', $gestor)->whereIn('a.rol', ['titular', 'volante_temporal'])->whereNull('a.vigente_hasta'));
        }
        $pagina = $q->cursorPaginate((int) ($f['por_pagina'] ?? 50));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (Credito $c) => PresentadorCredito::credito($c))->all(),
            'meta' => ['siguiente' => $pagina->nextCursor()?->encode(), 'anterior' => $pagina->previousCursor()?->encode()],
        ]);
    }

    public function show(Request $request, string $credito): JsonResponse
    {
        $c = $this->buscarCredito($credito);
        $this->autorizar($request, Permisos::CREDITO_VER, $c);

        return response()->json(['data' => PresentadorCredito::credito($c, true)]);
    }

    public function calendario(Request $request, string $credito): JsonResponse
    {
        $c = $this->buscarCredito($credito);
        $this->autorizar($request, Permisos::CALENDARIO_VER, $c);
        $historial = $request->boolean('historial');
        $cuotas = Cuota::query()->with('conceptos')->where('credito_id', $c->id)
            ->when(! $historial, fn ($q) => $q->where('vigente', true))->orderBy('numero')->orderBy('id')->get();
        $version = $c->version_condiciones_vigente_id !== null ? VersionCondicionesCredito::query()->find($c->version_condiciones_vigente_id) : null;

        return response()->json(['data' => [
            'version_vigente' => $version !== null ? PresentadorCredito::version($version) : null,
            'versiones' => $historial ? VersionCondicionesCredito::query()->where('credito_id', $c->id)->orderBy('numero')->get()->map(fn (VersionCondicionesCredito $v) => PresentadorCredito::version($v))->all() : null,
            'calendarios' => $historial ? CalendarioPago::query()->where('credito_id', $c->id)->orderBy('numero_version')->get()
                ->map(fn (CalendarioPago $k) => ['uuid' => $k->uuid, 'numero_version' => $k->numero_version, 'desde_cuota' => $k->desde_cuota, 'motivo' => $k->motivo])->all() : null,
            'cuotas' => $cuotas->map(fn (Cuota $q) => PresentadorCredito::cuota($q))->all(),
        ]]);
    }

    public function movimientos(Request $request, string $credito): JsonResponse
    {
        $c = $this->buscarCredito($credito);
        $this->autorizar($request, Permisos::MOVIMIENTO_VER, $c);
        $pagina = MovimientoCredito::query()->with('detalles')->where('credito_id', $c->id)->orderByDesc('id')
            ->cursorPaginate(min(200, max(1, (int) $request->query('por_pagina', '50'))));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (MovimientoCredito $m) => PresentadorCredito::movimiento($m))->all(),
            'meta' => ['siguiente' => $pagina->nextCursor()?->encode()],
        ]);
    }

    public function estadoCuenta(Request $request, string $credito): JsonResponse
    {
        $c = $this->buscarCredito($credito);
        $this->autorizar($request, Permisos::ESTADO_CUENTA_VER, $c);

        return response()->json(['data' => self::estadoDeCuenta($c)]);
    }

    public function cotizacion(Request $request, string $credito, ServicioCredito $servicio): JsonResponse
    {
        $c = $this->buscarCredito($credito);
        $this->autorizar($request, Permisos::LIQUIDACION_COTIZAR, $c);
        $f = $request->validate(['fecha' => ['sometimes', 'date_format:Y-m-d']]);

        return response()->json(['data' => $servicio->cotizarLiquidacion($c->uuid, $f['fecha'] ?? null)]);
    }

    /** Condonación: la solicita el usuario autenticado y la autoriza otro (token en X-Autorizacion-Supervisor). */
    public function condonar(Request $request, string $credito, ServicioCredito $servicio): JsonResponse
    {
        $c = $this->buscarCredito($credito);
        $solicitante = $this->autorizar($request, Permisos::CONDONACION_SOLICITAR, $c);
        $d = $request->validate([
            'monto' => self::REGLA_MONTO,
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
            'fecha_valor' => ['sometimes', 'date_format:Y-m-d'],
            'categorias' => ['sometimes', 'array'],
            'categorias.*' => [Rule::enum(CategoriaConcepto::class)],
            'solo_vencidas' => ['sometimes', 'boolean'],
        ]);
        $autoriza = $this->autorizadorPresente($request)
            ?? throw new ErrorCredito('autorizacion_requerida', 'La condonación requiere la credencial de quien autoriza (X-Autorizacion-Supervisor).', null, 403);

        return $this->idempotente($request, 'creditos.condonacion', $d + ['credito' => $c->uuid], function () use ($c, $d, $solicitante, $autoriza, $servicio) {
            $r = $servicio->condonar(new DatosCondonacion(
                creditoUuid: $c->uuid,
                monto: $d['monto'],
                fechaValor: $d['fecha_valor'] ?? app(FechaNegocio::class)->hoy(),
                origenUuid: (string) Str::uuid7(),
                motivo: $d['motivo'],
                solicitante: $solicitante,
                autorizadoPor: $autoriza,
                categorias: array_values(array_map(fn (string $x) => CategoriaConcepto::from($x), $d['categorias'] ?? [])),
                soloVencidas: (bool) ($d['solo_vencidas'] ?? false),
            ));

            return [$r->aArreglo(), MovimientoCredito::query()->where('uuid', $r->movimientoUuid)->firstOrFail()];
        });
    }

    public function cargo(Request $request, string $credito, ServicioCredito $servicio): JsonResponse
    {
        $c = $this->buscarCredito($credito);
        $d = $request->validate([
            'monto' => self::REGLA_MONTO,
            'codigo' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9_]{1,59}$/'],
            'categoria' => ['sometimes', Rule::in(['cargo_evento', 'cargo_vencimiento'])],
            'aplica_iva' => ['sometimes', 'boolean'],
            'fecha_valor' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $usuario = $this->autorizar($request, Permisos::CARGO_REGISTRAR, $c, Decimal::de($d['monto']));

        return $this->idempotente($request, 'creditos.cargo', $d + ['credito' => $c->uuid], function () use ($c, $d, $usuario, $servicio) {
            $r = $servicio->registrarCargo(new DatosCargo(
                creditoUuid: $c->uuid,
                categoria: CategoriaConcepto::from($d['categoria'] ?? 'cargo_evento'),
                codigo: $d['codigo'],
                monto: $d['monto'],
                fechaValor: $d['fecha_valor'] ?? app(FechaNegocio::class)->hoy(),
                origenUuid: (string) Str::uuid7(),
                operador: $usuario,
                aplicaIva: (bool) ($d['aplica_iva'] ?? true),
            ));

            return [$r->aArreglo(), MovimientoCredito::query()->where('uuid', $r->movimientoUuid)->firstOrFail()];
        });
    }

    /** @return array<string, mixed> */
    public static function estadoDeCuenta(Credito $c): array
    {
        $cuotas = Cuota::query()->with('conceptos')->where('credito_id', $c->id)->where('vigente', true)->orderBy('numero')->get();
        $pagos = MovimientoCredito::query()->where('credito_id', $c->id)->whereIn('tipo', ['pago', 'condonacion', 'reverso'])->orderBy('fecha_valor')->orderBy('id')->get();

        return [
            'credito' => PresentadorCredito::credito($c),
            'cuotas' => $cuotas->map(fn (Cuota $q) => PresentadorCredito::cuota($q))->all(),
            'pagos' => $pagos->map(fn (MovimientoCredito $m) => [
                'uuid' => $m->uuid, 'tipo' => $m->tipo->value, 'fecha_valor' => $m->fecha_valor->toDateString(),
                'monto' => (string) $m->monto, 'aplicado' => (string) $m->monto_aplicado, 'excedente' => (string) $m->excedente,
            ])->all(),
            'generado_en' => now()->toIso8601String(),
        ];
    }
}
