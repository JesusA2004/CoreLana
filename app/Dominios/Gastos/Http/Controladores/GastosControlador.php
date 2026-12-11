<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Http\Controladores;

use App\Dominios\Contabilidad\Modelos\CentroCosto;
use App\Dominios\Gastos\Datos\DatosGasto;
use App\Dominios\Gastos\Datos\DatosPagoGasto;
use App\Dominios\Gastos\Datos\DatosProrrateo;
use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto;
use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Enums\TipoComprobanteGasto;
use App\Dominios\Gastos\Enums\TipoDestinoProrrateo;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Http\Recursos\ComprobanteGastoRecurso;
use App\Dominios\Gastos\Http\Recursos\GastoRecurso;
use App\Dominios\Gastos\Modelos\AutorizacionGasto;
use App\Dominios\Gastos\Modelos\CategoriaGasto;
use App\Dominios\Gastos\Modelos\ComprobanteGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Gastos\Modelos\HistorialEstadoGasto;
use App\Dominios\Gastos\Modelos\ProrrateoGasto;
use App\Dominios\Gastos\Modelos\ProveedorGasto;
use App\Dominios\Gastos\Permisos;
use App\Dominios\Gastos\Servicios\ServicioComprobantesGasto;
use App\Dominios\Gastos\Servicios\ServicioGastos;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * API de gastos: alta, flujo de autorización, pago (caja propia o banco), comprobación,
 * cancelación, reverso y comprobantes. pagar y reversar exigen Idempotency-Key.
 */
final class GastosControlador extends ControladorGastos
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $usuario = $this->exigirPermiso($request, Permisos::GASTO_VER);
        $f = $request->validate([
            'estado' => ['nullable', Rule::enum(EstadoGasto::class)],
            'sucursal' => ['nullable', 'uuid'],
            'categoria' => ['nullable', 'uuid'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
            'propios' => ['nullable', 'boolean'],
            'por_pagina' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $visibles = $this->sucursalesVisibles($usuario, Permisos::GASTO_VER);

        $pagina = Gasto::query()->with(Gasto::RELACIONES_RECURSO)
            ->when($visibles !== null, fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereIn('sucursal_id', $visibles === [] ? [0] : $visibles)->orWhere('solicitado_por', $usuario->id)))
            ->when($request->boolean('propios'), fn (Builder $q) => $q->where('solicitado_por', $usuario->id))
            ->when($f['estado'] ?? null, fn (Builder $q, $v) => $q->where('estado', $v))
            ->when($f['sucursal'] ?? null, fn (Builder $q, $v) => $q->whereIn('sucursal_id', Sucursal::query()->where('uuid', $v)->select('id')))
            ->when($f['categoria'] ?? null, fn (Builder $q, $v) => $q->whereIn('categoria_id', CategoriaGasto::query()->where('uuid', $v)->select('id')))
            ->when($f['desde'] ?? null, fn (Builder $q, $v) => $q->where('fecha_gasto', '>=', $v))
            ->when($f['hasta'] ?? null, fn (Builder $q, $v) => $q->where('fecha_gasto', '<=', $v))
            ->orderByDesc('id')
            ->cursorPaginate((int) ($f['por_pagina'] ?? 25));

        return GastoRecurso::collection($pagina);
    }

    public function show(Request $request, string $gasto): GastoRecurso
    {
        $modelo = $this->buscarVisible($request, $gasto, Permisos::GASTO_VER);

        return new GastoRecurso($modelo->load(Gasto::RELACIONES_RECURSO));
    }

    public function store(Request $request, ServicioGastos $servicio): JsonResponse
    {
        $usuario = $this->usuario($request);
        $datos = $this->datosGasto($this->validarGasto($request, true));
        $gasto = $servicio->crear($datos, $usuario);

        return (new GastoRecurso($gasto->load(Gasto::RELACIONES_RECURSO)))->response()->setStatusCode(201);
    }

    public function update(Request $request, string $gasto, ServicioGastos $servicio): GastoRecurso
    {
        $modelo = $this->buscar($gasto);
        $entrada = $this->validarGasto($request, false) + $this->entradaActual($modelo);
        $actualizado = $servicio->actualizar($modelo, $this->datosGasto($entrada), $this->usuario($request));

        return new GastoRecurso($actualizado->load(Gasto::RELACIONES_RECURSO));
    }

    public function solicitar(Request $request, string $gasto, ServicioGastos $servicio): GastoRecurso
    {
        return $this->recurso($servicio->solicitar($this->buscar($gasto), $this->usuario($request)));
    }

    public function autorizar(Request $request, string $gasto, ServicioGastos $servicio): GastoRecurso
    {
        $d = $request->validate(['comentario' => ['nullable', 'string', 'max:500']]);

        return $this->recurso($servicio->autorizar($this->buscar($gasto), $this->usuario($request), $d['comentario'] ?? null));
    }

    public function rechazar(Request $request, string $gasto, ServicioGastos $servicio): GastoRecurso
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);

        return $this->recurso($servicio->rechazar($this->buscar($gasto), $this->usuario($request), $d['motivo']));
    }

    public function cancelar(Request $request, string $gasto, ServicioGastos $servicio): GastoRecurso
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);

        return $this->recurso($servicio->cancelar($this->buscar($gasto), $this->usuario($request), $d['motivo']));
    }

    public function comprobar(Request $request, string $gasto, ServicioGastos $servicio): GastoRecurso
    {
        return $this->recurso($servicio->comprobar($this->buscar($gasto), $this->usuario($request)));
    }

    public function pagar(Request $request, string $gasto, ServicioGastos $servicio): JsonResponse
    {
        $modelo = $this->buscar($gasto);
        $d = $request->validate([
            'cuenta_bancaria' => ['nullable', 'uuid'],
            'referencia' => ['nullable', 'string', 'max:100'],
            'fecha_pago' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $supervisor = $this->supervisor($request);
        $cuentaId = isset($d['cuenta_bancaria']) ? (CuentaBancaria::query()->where('uuid', $d['cuenta_bancaria'])->value('id') ?? throw new ErrorGasto('cuenta_bancaria_invalida', 'La cuenta bancaria no existe.')) : null;
        $pago = new DatosPagoGasto($cuentaId !== null ? (int) $cuentaId : null, $d['referencia'] ?? null, $d['fecha_pago'] ?? null, $supervisor);

        return $this->idempotente($request, 'gastos.gasto.pagar', $d + ['gasto' => $modelo->uuid, 'supervisor' => $supervisor?->uuid], function () use ($servicio, $modelo, $request, $pago) {
            $g = $servicio->pagar($modelo, $this->usuario($request), $pago);

            return [['data' => $this->recurso($g)->toArray($request)], $g];
        });
    }

    public function reversar(Request $request, string $gasto, ServicioGastos $servicio): JsonResponse
    {
        $modelo = $this->buscar($gasto);
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);

        return $this->idempotente($request, 'gastos.gasto.reversar', $d + ['gasto' => $modelo->uuid], function () use ($servicio, $modelo, $request, $d) {
            $g = $servicio->reversar($modelo, $this->usuario($request), $d['motivo']);

            return [['data' => $this->recurso($g)->toArray($request)], $g];
        });
    }

    public function historial(Request $request, string $gasto): JsonResponse
    {
        $modelo = $this->buscarVisible($request, $gasto, Permisos::GASTO_VER);
        $usuarios = User::query()->whereIn('id', HistorialEstadoGasto::query()->where('gasto_id', $modelo->id)->select('usuario_id'))->pluck('uuid', 'id');
        $historial = HistorialEstadoGasto::query()->where('gasto_id', $modelo->id)->orderBy('id')->get()->map(fn (HistorialEstadoGasto $h) => [
            'estado_anterior' => $h->estado_anterior,
            'estado_nuevo' => $h->estado_nuevo,
            'usuario' => $h->usuario_id !== null ? ($usuarios[$h->usuario_id] ?? null) : null,
            'motivo' => $h->motivo,
            'datos' => $h->datos,
            'registrado_en' => $h->created_at->toIso8601String(),
        ]);
        $autorizaciones = AutorizacionGasto::query()->where('gasto_id', $modelo->id)->orderBy('id')->get();
        $aprobadores = User::query()->whereIn('id', $autorizaciones->pluck('usuario_id'))->get(['id', 'uuid', 'name'])->keyBy('id');

        return response()->json(['data' => [
            'historial' => $historial,
            'autorizaciones' => $autorizaciones->map(fn (AutorizacionGasto $a) => [
                'usuario' => ['uuid' => $aprobadores[$a->usuario_id]->uuid ?? null, 'nombre' => $aprobadores[$a->usuario_id]->name ?? null],
                'decision' => $a->decision->value, 'nivel' => $a->nivel, 'monto' => (string) $a->monto,
                'comentario' => $a->comentario, 'registrado_en' => $a->created_at->toIso8601String(),
            ]),
        ]]);
    }

    public function comprobantes(Request $request, string $gasto): AnonymousResourceCollection
    {
        $modelo = $this->buscarVisible($request, $gasto, Permisos::COMPROBANTE_VER);

        return ComprobanteGastoRecurso::collection(ComprobanteGasto::query()->where('gasto_id', $modelo->id)->orderBy('id')->get());
    }

    public function subirComprobante(Request $request, string $gasto, ServicioComprobantesGasto $servicio): JsonResponse
    {
        $modelo = $this->buscar($gasto);
        $d = $request->validate([
            'tipo' => ['required', Rule::enum(TipoComprobanteGasto::class)],
            'archivo' => ['required', 'file', 'max:10240'],
        ]);
        /** @var UploadedFile $archivo */
        $archivo = $request->file('archivo');
        $comprobante = $servicio->subir($modelo, (string) file_get_contents($archivo->getRealPath()), TipoComprobanteGasto::from($d['tipo']),
            $archivo->getClientOriginalName(), $archivo->getClientMimeType(), $this->usuario($request));

        return (new ComprobanteGastoRecurso($comprobante))->response()->setStatusCode(201);
    }

    public function descargarComprobante(Request $request, string $gasto, string $comprobante): StreamedResponse
    {
        $modelo = $this->buscarVisible($request, $gasto, Permisos::COMPROBANTE_VER);
        $c = ComprobanteGasto::query()->where('gasto_id', $modelo->id)->where('uuid', $comprobante)->firstOrFail();

        return Storage::disk($c->disco)->download($c->ruta, $c->nombre_original ?? basename($c->ruta));
    }

    // ------------------------------------------------------------------

    private function recurso(Gasto $gasto): GastoRecurso
    {
        return new GastoRecurso($gasto->load(Gasto::RELACIONES_RECURSO));
    }

    private function buscar(string $uuid): Gasto
    {
        return Gasto::query()->where('uuid', $uuid)->firstOrFail();
    }

    /** Busca el gasto y verifica el permiso en su ámbito (el solicitante siempre ve los propios). */
    private function buscarVisible(Request $request, string $uuid, string $permiso): Gasto
    {
        $gasto = $this->buscar($uuid);
        $usuario = $this->usuario($request);
        if ($gasto->solicitado_por !== $usuario->id) {
            $this->autorizador->verificar($usuario, $permiso, $gasto->ambito());
        }

        return $gasto;
    }

    /**
     * @return array<string, mixed>
     */
    private function validarGasto(Request $request, bool $alta): array
    {
        $req = $alta ? 'required' : 'sometimes';

        return $request->validate([
            'sucursal' => [$req, 'uuid'],
            'categoria' => [$req, 'uuid'],
            'concepto' => [$req, 'string', 'max:300'],
            'subtotal' => [$req, ...self::REGLA_MONTO],
            'iva' => ['nullable', ...self::REGLA_MONTO],
            'monto_empleado' => ['nullable', ...self::REGLA_MONTO],
            'fecha_gasto' => [$req, 'date_format:Y-m-d'],
            'medio_pago' => [$req, Rule::enum(MedioPagoGasto::class)],
            'nodo' => ['nullable', 'uuid'],
            'centro_costo' => ['nullable', 'uuid'],
            'proveedor' => ['nullable', 'uuid'],
            'cuenta_bancaria' => ['nullable', 'uuid'],
            'sucursal_destino' => ['nullable', 'uuid'],
            'observacion' => ['nullable', 'string', 'max:1000'],
            'justificacion' => ['nullable', 'string', 'max:1000'],
            'moneda' => ['nullable', 'string', 'size:3'],
            'alcance_atribucion' => ['nullable', Rule::enum(AlcanceAtribucionGasto::class)],
            'atribuido_usuario' => ['nullable', 'uuid'],
            'atribuido_ruta' => ['nullable', 'uuid'],
            'prorrateo' => ['sometimes', 'array', 'max:200'],
            'prorrateo.*.destino_tipo' => ['required', Rule::enum(TipoDestinoProrrateo::class)],
            'prorrateo.*.destino' => ['required', 'uuid'],
            'prorrateo.*.porcentaje' => ['nullable', 'string', 'regex:/^\d{1,3}(\.\d{1,6})?$/'],
            'prorrateo.*.monto' => ['nullable', ...self::REGLA_MONTO],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function entradaActual(Gasto $g): array
    {
        return [
            'sucursal' => Sucursal::query()->whereKey($g->sucursal_id)->value('uuid'),
            'categoria' => CategoriaGasto::query()->whereKey($g->categoria_id)->value('uuid'),
            'concepto' => $g->concepto,
            'subtotal' => (string) $g->subtotal,
            'iva' => (string) $g->iva,
            'monto_empleado' => (string) $g->monto_empleado,
            'fecha_gasto' => $g->fecha_gasto->toDateString(),
            'medio_pago' => $g->medio_pago->value,
            'nodo' => $g->nodo_operativo_id !== null ? NodoOperativo::query()->whereKey($g->nodo_operativo_id)->value('uuid') : null,
            'centro_costo' => $g->centro_costo_id !== null ? CentroCosto::query()->whereKey($g->centro_costo_id)->value('uuid') : null,
            'proveedor' => $g->proveedor_id !== null ? ProveedorGasto::query()->whereKey($g->proveedor_id)->value('uuid') : null,
            'cuenta_bancaria' => $g->cuenta_bancaria_id !== null ? CuentaBancaria::query()->whereKey($g->cuenta_bancaria_id)->value('uuid') : null,
            'sucursal_destino' => $g->sucursal_destino_id !== null ? Sucursal::query()->whereKey($g->sucursal_destino_id)->value('uuid') : null,
            'observacion' => $g->observacion,
            'justificacion' => $g->justificacion,
            'moneda' => $g->moneda,
            'alcance_atribucion' => $g->alcance_atribucion->value,
            'atribuido_usuario' => $g->atribuido_usuario_id !== null ? User::query()->whereKey($g->atribuido_usuario_id)->value('uuid') : null,
            'atribuido_ruta' => $g->atribuido_ruta_id !== null ? Ruta::query()->whereKey($g->atribuido_ruta_id)->value('uuid') : null,
            'prorrateo' => ProrrateoGasto::query()->where('gasto_id', $g->id)->orderBy('id')->get()->map(fn (ProrrateoGasto $p) => [
                'destino_tipo' => $p->destino_tipo->value,
                'destino' => match ($p->destino_tipo) {
                    TipoDestinoProrrateo::Usuario => User::query()->whereKey($p->usuario_id)->value('uuid'),
                    TipoDestinoProrrateo::Ruta => Ruta::query()->whereKey($p->ruta_id)->value('uuid'),
                    TipoDestinoProrrateo::Sucursal => Sucursal::query()->whereKey($p->sucursal_id)->value('uuid'),
                },
                'porcentaje' => (string) $p->porcentaje,
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $e
     */
    private function datosGasto(array $e): DatosGasto
    {
        $id = static function (string $modelo, mixed $uuid, string $campo): ?int {
            if ($uuid === null || $uuid === '') {
                return null;
            }
            /** @var class-string<Model> $modelo */
            $valor = $modelo::query()->where('uuid', $uuid)->value('id');
            if ($valor === null) {
                throw new ErrorGasto('referencia_invalida', "No existe {$campo} {$uuid}.", ['campo' => $campo]);
            }

            return (int) $valor;
        };

        try {
            return new DatosGasto(
                sucursalId: (int) $id(Sucursal::class, $e['sucursal'], 'sucursal'),
                categoriaId: (int) $id(CategoriaGasto::class, $e['categoria'], 'categoria'),
                concepto: (string) $e['concepto'],
                subtotal: (string) $e['subtotal'],
                iva: isset($e['iva']) ? (string) $e['iva'] : null,
                fechaGasto: (string) $e['fecha_gasto'],
                medioPago: MedioPagoGasto::from((string) $e['medio_pago']),
                nodoOperativoId: $id(NodoOperativo::class, $e['nodo'] ?? null, 'nodo'),
                centroCostoId: $id(CentroCosto::class, $e['centro_costo'] ?? null, 'centro_costo'),
                proveedorId: $id(ProveedorGasto::class, $e['proveedor'] ?? null, 'proveedor'),
                cuentaBancariaId: $id(CuentaBancaria::class, $e['cuenta_bancaria'] ?? null, 'cuenta_bancaria'),
                montoEmpleado: isset($e['monto_empleado']) ? (string) $e['monto_empleado'] : null,
                observacion: $e['observacion'] ?? null,
                justificacion: $e['justificacion'] ?? null,
                moneda: isset($e['moneda']) ? strtoupper((string) $e['moneda']) : 'MXN',
                sucursalDestinoId: $id(Sucursal::class, $e['sucursal_destino'] ?? null, 'sucursal_destino'),
                alcance: isset($e['alcance_atribucion']) ? AlcanceAtribucionGasto::from((string) $e['alcance_atribucion']) : null,
                atribuidoUsuarioId: $id(User::class, $e['atribuido_usuario'] ?? null, 'atribuido_usuario'),
                atribuidoRutaId: $id(Ruta::class, $e['atribuido_ruta'] ?? null, 'atribuido_ruta'),
                prorrateo: array_values(array_map(fn (array $r) => new DatosProrrateo(
                    TipoDestinoProrrateo::from((string) $r['destino_tipo']),
                    (int) $id(match ((string) $r['destino_tipo']) {
                        'usuario' => User::class, 'ruta' => Ruta::class, default => Sucursal::class,
                    }, $r['destino'], 'prorrateo.destino'),
                    isset($r['porcentaje']) ? (string) $r['porcentaje'] : null,
                    isset($r['monto']) ? (string) $r['monto'] : null,
                ), $e['prorrateo'] ?? [])),
            );
        } catch (InvalidArgumentException $ex) {
            throw new ErrorGasto('datos_invalidos', $ex->getMessage());
        }
    }
}
