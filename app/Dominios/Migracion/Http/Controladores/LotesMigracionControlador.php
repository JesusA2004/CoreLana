<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Http\Controladores;

use App\Dominios\Migracion\Enums\EstadoFila;
use App\Dominios\Migracion\Enums\TipoFuente;
use App\Dominios\Migracion\Enums\TipoMapeo;
use App\Dominios\Migracion\Excepciones\ErrorMigracion;
use App\Dominios\Migracion\Modelos\FilaMigracion;
use App\Dominios\Migracion\Modelos\LoteMigracion;
use App\Dominios\Migracion\Modelos\MapeoMigracion;
use App\Dominios\Migracion\Permisos;
use App\Dominios\Migracion\Servicios\Normalizador;
use App\Dominios\Migracion\Servicios\Plantillas;
use App\Dominios\Migracion\Servicios\ServicioLotesMigracion;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * API v1 de migración (docs/migracion.md §6). Cada acción con su permiso en el ámbito de la empresa;
 * autorizar exige segregación (otra persona) y aplicar/revertir usan Idempotency-Key.
 * Las respuestas nunca incluyen la fila original (puede traer PII): solo campos normalizados sin PII,
 * errores y advertencias.
 */
final class LotesMigracionControlador
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ContextoEmpresa $contexto,
        private readonly Idempotencia $idempotencia,
        private readonly ServicioLotesMigracion $lotes,
        private readonly Auditoria $auditoria,
    ) {}

    public function plantillas(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::PLANTILLA_VER);
        $r = [];
        foreach (TipoFuente::cases() as $tipo) {
            $archivos = [];
            foreach (Plantillas::archivos($tipo) as $rol => $registro) {
                $archivos[] = ['archivo' => $rol, 'tipo_registro' => $registro, 'columnas' => Plantillas::describir($registro)];
            }
            $r[] = ['tipo_fuente' => $tipo->value, 'archivos' => $archivos];
        }

        return response()->json(['data' => $r]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::LOTE_VER);
        $q = LoteMigracion::query()->orderByDesc('id')
            ->when($request->query('tipo_fuente'), fn ($q, $v) => $q->where('tipo_fuente', $v))
            ->when($request->query('estado'), fn ($q, $v) => $q->where('estado', $v));
        $pagina = $q->paginate(min(100, max(1, (int) $request->query('por_pagina', 25))));

        return response()->json([
            'data' => array_map(fn (LoteMigracion $l) => $this->presentar($l), $pagina->items()),
            'meta' => ['total' => $pagina->total(), 'pagina' => $pagina->currentPage(), 'por_pagina' => $pagina->perPage()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::LOTE_CARGAR);
        $datos = $request->validate([
            'tipo_fuente' => ['required', Rule::enum(TipoFuente::class)],
            'fecha_corte' => ['nullable', 'date_format:Y-m-d'],
            'crear_usuarios' => ['sometimes', 'boolean'],
            'archivos' => ['required', 'array'],
            'archivos.*' => ['file', 'max:204800', 'extensions:csv,txt,xlsx'],
        ]);
        /** @var array<string, UploadedFile> $archivos */
        $archivos = $request->file('archivos', []);
        $lote = $this->lotes->cargar(TipoFuente::from($datos['tipo_fuente']), $archivos, $datos['fecha_corte'] ?? null, (bool) ($datos['crear_usuarios'] ?? false), $usuario);

        return response()->json(['data' => $this->presentar($lote->fresh() ?? $lote)], $lote->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, string $lote): JsonResponse
    {
        $this->autorizar($request, Permisos::LOTE_VER);

        return response()->json(['data' => $this->presentar($this->buscar($lote), true)]);
    }

    public function filas(Request $request, string $lote): JsonResponse
    {
        $this->autorizar($request, Permisos::LOTE_VER);
        $l = $this->buscar($lote);
        $q = FilaMigracion::query()->where('lote_id', $l->id)->orderBy('tipo_registro')->orderBy('numero_fila')
            ->when($request->query('estado'), fn ($q, $v) => $q->where('estado', $v))
            ->when($request->query('tipo_registro'), fn ($q, $v) => $q->where('tipo_registro', $v))
            ->when($request->boolean('con_advertencias'), fn ($q) => $q->whereRaw('jsonb_array_length(advertencias) > 0'))
            ->when($request->string('clave')->toString(), fn ($q, $v) => $q->where('clave', Normalizador::codigo($v)));
        $pagina = $q->paginate(min(500, max(1, (int) $request->query('por_pagina', 100))));

        return response()->json([
            'data' => array_map(fn (FilaMigracion $f) => [
                'uuid' => $f->uuid,
                'tipo_registro' => $f->tipo_registro,
                'numero_fila' => $f->numero_fila,
                'clave' => $f->clave,
                'estado' => $f->estado->value,
                'errores' => $f->errores,
                'advertencias' => $f->advertencias,
                'entidad' => $f->entidad_uuid !== null ? ['tipo' => $f->entidad_tipo, 'uuid' => $f->entidad_uuid] : null,
            ], $pagina->items()),
            'meta' => ['total' => $pagina->total(), 'pagina' => $pagina->currentPage(), 'por_pagina' => $pagina->perPage()],
        ]);
    }

    public function validar(Request $request, string $lote): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::LOTE_VALIDAR);

        return $this->respuesta($this->lotes->validar($this->buscar($lote), $usuario), 202);
    }

    public function simular(Request $request, string $lote): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::LOTE_SIMULAR);
        $datos = $request->validate(['omitir_errores' => ['sometimes', 'boolean']]);

        return $this->respuesta($this->lotes->simular($this->buscar($lote), $usuario, (bool) ($datos['omitir_errores'] ?? false)), 202);
    }

    public function autorizarLote(Request $request, string $lote): JsonResponse
    {
        $usuario = $this->usuario($request);

        return $this->respuesta($this->lotes->autorizar($this->buscar($lote), $usuario));
    }

    public function aplicar(Request $request, string $lote): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::LOTE_APLICAR);
        $l = $this->buscar($lote);

        return $this->idempotente($request, 'migracion.lote.aplicar', ['lote' => $l->uuid], fn () => $this->lotes->aplicar($l, $usuario), $usuario);
    }

    public function revertir(Request $request, string $lote): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::LOTE_REVERTIR);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']]);
        $l = $this->buscar($lote);

        return $this->idempotente($request, 'migracion.lote.revertir', ['lote' => $l->uuid, 'motivo' => $datos['motivo']], fn () => $this->lotes->revertir($l, $usuario, $datos['motivo']), $usuario);
    }

    public function conciliar(Request $request, string $lote): JsonResponse
    {
        $this->autorizar($request, Permisos::CONCILIACION_VER);

        return response()->json(['data' => $this->lotes->conciliar($this->buscar($lote))]);
    }

    public function conciliacion(Request $request, string $lote): JsonResponse
    {
        $this->autorizar($request, Permisos::CONCILIACION_VER);
        $l = $this->buscar($lote);
        $etapa = $this->etapa($request, $l);
        $q = $this->renglones($l, $etapa)
            ->when($request->boolean('solo_diferencias'), fn ($q) => $q->where('estado', 'diferencia'))
            ->when($request->string('numero_contrato')->toString(), fn ($q, $v) => $q->where('numero_contrato', Normalizador::codigo($v)));
        $pagina = $q->paginate(min(1000, max(1, (int) $request->query('por_pagina', 200))));
        $totales = $this->renglones($l, $etapa)->whereNull('numero_contrato')->get();

        return response()->json([
            'data' => array_map(fn ($r) => self::renglon($r), $pagina->items()),
            'totales' => $totales->map(fn ($r) => self::renglon($r))->values(),
            'meta' => ['etapa' => $etapa, 'total' => $pagina->total(), 'pagina' => $pagina->currentPage(), 'por_pagina' => $pagina->perPage()],
        ]);
    }

    public function exportarConciliacion(Request $request, string $lote): StreamedResponse
    {
        $this->autorizar($request, Permisos::CONCILIACION_EXPORTAR);
        $l = $this->buscar($lote);
        $etapa = $this->etapa($request, $l);
        $this->auditoria->registrar('migracion.conciliacion.exportada', $l, null, ['etapa' => $etapa]);
        $consulta = $this->renglones($l, $etapa);

        return response()->streamDownload(function () use ($consulta): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fwrite($out, "\u{FEFF}");
            fputcsv($out, ['numero_contrato', 'concepto', 'saldo_origen', 'saldo_corelana', 'diferencia', 'estado'], ',', '"', '');
            foreach ($consulta->lazyById(1000, 'id') as $r) {
                fputcsv($out, [$r->numero_contrato ?? 'TOTAL LOTE', $r->concepto, $r->saldo_origen, $r->saldo_corelana, $r->diferencia, $r->estado], ',', '"', '');
            }
            fclose($out);
        }, "conciliacion-{$l->uuid}-{$etapa}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function mapeos(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::MAPEO_VER);
        $q = MapeoMigracion::query()->orderBy('tipo')->orderBy('valor_origen')
            ->when($request->query('tipo'), fn ($q, $v) => $q->where('tipo', $v))
            ->where('tipo', '<>', TipoMapeo::Cliente->value);

        return response()->json(['data' => $q->get()->map(fn (MapeoMigracion $m) => [
            'tipo' => $m->tipo->value,
            'valor_origen' => $m->valor_origen,
            'destino' => $this->destinoPublico($m),
            'automatico' => $m->automatico,
        ])->values()]);
    }

    public function guardarMapeos(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::MAPEO_CONFIGURAR);
        $datos = $request->validate([
            'mapeos' => ['required', 'array', 'min:1', 'max:1000'],
            'mapeos.*.tipo' => ['required', Rule::in(array_values(array_diff(array_map(fn ($c) => $c->value, TipoMapeo::cases()), [TipoMapeo::Cliente->value])))],
            'mapeos.*.valor_origen' => ['required', 'string', 'max:120'],
            'mapeos.*.destino_uuid' => ['nullable', 'uuid'],
            'mapeos.*.destino_valor' => ['nullable', 'string', 'max:60'],
        ]);
        $guardados = DB::transaction(function () use ($datos, $usuario): int {
            $n = 0;
            foreach ($datos['mapeos'] as $m) {
                $tipo = TipoMapeo::from($m['tipo']);
                $valor = (string) Normalizador::codigo($m['valor_origen']);
                [$destinoId, $destinoValor] = $this->destino($tipo, $m['destino_uuid'] ?? null, $m['destino_valor'] ?? null);
                MapeoMigracion::query()->updateOrCreate(['tipo' => $tipo->value, 'valor_origen' => $valor], [
                    'destino_id' => $destinoId, 'destino_valor' => $destinoValor, 'automatico' => false, 'creado_por' => $usuario->id,
                ]);
                $n++;
            }
            $this->auditoria->registrar('migracion.mapeos.configurados', null, null, ['mapeos' => $n]);

            return $n;
        });

        return response()->json(['data' => ['guardados' => $guardados]]);
    }

    // ------------------------------------------------------------------ apoyo

    /** @return array{0: int|null, 1: string|null} */
    private function destino(TipoMapeo $tipo, ?string $uuid, ?string $valor): array
    {
        $tabla = match ($tipo) {
            TipoMapeo::Sucursal => 'sucursales',
            TipoMapeo::Producto => 'versiones_producto',
            TipoMapeo::Puesto => 'puestos',
            TipoMapeo::Usuario => 'users',
            default => null,
        };
        if ($tabla === null) {
            $permitidos = $tipo === TipoMapeo::Frecuencia ? array_map(fn (Frecuencia $f) => $f->value, Frecuencia::cases()) : ['vigente', 'vencido', 'excluir'];
            if ($valor === null || ! in_array($valor, $permitidos, true)) {
                throw new ErrorMigracion('mapeo_invalido', 'Valor destino inválido para '.$tipo->value.'.', ['destino_valor' => $permitidos]);
            }

            return [null, $valor];
        }
        if ($uuid === null) {
            throw new ErrorMigracion('mapeo_invalido', 'El mapeo de '.$tipo->value.' requiere destino_uuid.');
        }
        $q = DB::table($tabla)->where('uuid', $uuid);
        if ($tabla === 'users') {
            $q->whereExists(fn ($e) => $e->selectRaw('1')->from('asignaciones_organizacionales as a')
                ->whereColumn('a.usuario_id', 'users.id')->where('a.empresa_id', $this->contexto->idRequerido())->where('a.activa', true));
        } else {
            $q->where('empresa_id', $this->contexto->idRequerido());
        }
        $id = $q->value('id');
        if ($id === null) {
            throw new ErrorMigracion('mapeo_invalido', 'El destino del mapeo no existe en la empresa.', ['destino_uuid' => [$uuid]]);
        }

        return [(int) $id, null];
    }

    private function destinoPublico(MapeoMigracion $m): ?string
    {
        if ($m->destino_id === null) {
            return $m->destino_valor;
        }
        $tabla = match ($m->tipo) {
            TipoMapeo::Sucursal => 'sucursales',
            TipoMapeo::Producto => 'versiones_producto',
            TipoMapeo::Puesto => 'puestos',
            TipoMapeo::Usuario => 'users',
            default => null,
        };

        return $tabla !== null ? (string) DB::table($tabla)->where('id', $m->destino_id)->value('uuid') : null;
    }

    private function etapa(Request $request, LoteMigracion $l): string
    {
        $etapa = (string) $request->query('etapa', '');
        if ($etapa === '') {
            $etapa = (string) (DB::table('conciliaciones_migracion')->where('empresa_id', $l->empresa_id)->where('lote_id', $l->id)
                ->orderByRaw("CASE etapa WHEN 'revision' THEN 0 WHEN 'aplicacion' THEN 1 ELSE 2 END")->value('etapa') ?? 'simulacion');
        }
        if (! in_array($etapa, ['simulacion', 'aplicacion', 'revision'], true)) {
            throw new ErrorMigracion('etapa_invalida', 'Etapa de conciliación inválida.', ['etapa' => ['simulacion', 'aplicacion', 'revision']]);
        }

        return $etapa;
    }

    private function renglones(LoteMigracion $l, string $etapa): Builder
    {
        return DB::table('conciliaciones_migracion')->where('empresa_id', $l->empresa_id)->where('lote_id', $l->id)->where('etapa', $etapa)
            ->orderBy('id')->select(['id', 'numero_contrato', 'concepto', 'saldo_origen', 'saldo_corelana', 'diferencia', 'estado']);
    }

    /** @return array<string, string|null> */
    private static function renglon(object $r): array
    {
        $r = (array) $r;

        return [
            'numero_contrato' => $r['numero_contrato'] ?? null,
            'concepto' => (string) $r['concepto'],
            'saldo_origen' => (string) $r['saldo_origen'],
            'saldo_corelana' => (string) $r['saldo_corelana'],
            'diferencia' => (string) $r['diferencia'],
            'estado' => (string) $r['estado'],
        ];
    }

    /** @return array<string, mixed> */
    private function presentar(LoteMigracion $l, bool $detalle = false): array
    {
        $r = [
            'uuid' => $l->uuid,
            'tipo_fuente' => $l->tipo_fuente->value,
            'sistema_origen' => $l->sistema_origen,
            'nombre_archivo' => $l->nombre_archivo,
            'archivo_sha256' => $l->archivo_sha256,
            'fecha_corte' => $l->fecha_corte?->toDateString(),
            'estado' => $l->estado->value,
            'etapa_en_curso' => $l->etapa_en_curso,
            'progreso' => ['procesadas' => $l->progreso_procesadas, 'total' => $l->progreso_total],
            'filas' => [
                'total' => $l->filas_total, 'validas' => $l->filas_validas, 'con_error' => $l->filas_con_error,
                'con_advertencia' => $l->filas_con_advertencia, 'aplicadas' => $l->filas_aplicadas,
            ],
            'omitir_errores' => $l->omitir_errores,
            'error' => $l->error,
            'poliza_uuid' => $l->poliza_uuid,
            'iniciado_por' => User::query()->whereKey($l->iniciado_por)->value('uuid'),
            'autorizado_por' => $l->autorizado_por !== null ? User::query()->whereKey($l->autorizado_por)->value('uuid') : null,
            'autorizado_en' => $l->autorizado_en?->toIso8601String(),
            'simulado_en' => $l->simulado_en?->toIso8601String(),
            'aplicado_en' => $l->aplicado_en?->toIso8601String(),
            'revertido_en' => $l->revertido_en?->toIso8601String(),
            'creado_en' => $l->created_at?->toIso8601String(),
        ];
        if ($detalle) {
            $r['resumen'] = $l->resumen;
            $r['archivos'] = array_map(fn (array $a) => ['archivo' => $a['rol'], 'nombre' => $a['nombre'], 'sha256' => $a['sha256']], $l->archivos);
            $r['errores_por_codigo'] = DB::select(
                "SELECT e->>'codigo' AS codigo, COUNT(*) AS filas FROM filas_migracion f, jsonb_array_elements(f.errores) e
                  WHERE f.lote_id = ? AND f.estado = ? GROUP BY 1 ORDER BY 2 DESC LIMIT 50",
                [$l->id, EstadoFila::ConError->value]
            );
            $r['historial'] = DB::table('historial_lotes_migracion')->where('lote_id', $l->id)->orderBy('id')
                ->get(['estado_anterior', 'estado_nuevo', 'motivo', 'ocurrido_en']);
        }

        return $r;
    }

    private function respuesta(LoteMigracion $l, int $estado = 200): JsonResponse
    {
        return response()->json(['data' => $this->presentar($l->fresh() ?? $l)], $estado);
    }

    /**
     * @param  array<string, mixed>  $contenido
     * @param  Closure(): LoteMigracion  $operacion
     */
    private function idempotente(Request $request, string $alcance, array $contenido, Closure $operacion, User $usuario): JsonResponse
    {
        $clave = (string) $request->header('Idempotency-Key', '');
        if (trim($clave) === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }
        $resultado = $this->idempotencia->ejecutar($alcance, $clave, $contenido, function () use ($operacion) {
            $lote = $operacion();

            return new ResultadoOperacion(['data' => ['uuid' => $lote->uuid, 'estado' => $lote->estado->value]], $lote->getMorphClass(), $lote->id);
        }, $usuario->id);
        /** @var LoteMigracion $lote */
        $lote = LoteMigracion::query()->where('uuid', $resultado->respuesta['data']['uuid'])->firstOrFail();

        return response()->json(['data' => $this->presentar($lote)], $resultado->repetida ? 200 : 202);
    }

    private function buscar(string $uuid): LoteMigracion
    {
        /** @var LoteMigracion|null $l */
        $l = LoteMigracion::query()->where('uuid', $uuid)->first();

        return $l ?? throw ErrorMigracion::noEncontrado();
    }

    private function usuario(Request $request): User
    {
        $u = $request->user();
        if (! $u instanceof User) {
            throw new HttpException(401, 'No autenticado.');
        }

        return $u;
    }

    private function autorizar(Request $request, string $permiso): User
    {
        $u = $this->usuario($request);
        $this->autorizador->verificar($u, $permiso, AmbitoOperacion::empresa($this->contexto->idRequerido()));

        return $u;
    }
}
