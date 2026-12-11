<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Http\Controladores;

use App\Dominios\Cobranza\Enums\AlcanceMeta;
use App\Dominios\Cobranza\Excepciones\ErrorCobranza;
use App\Dominios\Cobranza\Http\Recursos\PresentadorCobranza;
use App\Dominios\Cobranza\Modelos\PeriodoCobranza;
use App\Dominios\Cobranza\Permisos;
use App\Dominios\Cobranza\Servicios\ServicioMetas;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Periodos de cobranza (metas al abrir, foto de efectividad al cerrar) y consulta de efectividad propia y
 * del equipo (por gestor, ruta y sucursal).
 */
final class MetasControlador extends ControladorCobranza
{
    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::META_VER);

        return response()->json(['data' => PeriodoCobranza::query()->orderByDesc('desde')->get()
            ->map(fn (PeriodoCobranza $p) => PresentadorCobranza::periodo($p))->all()]);
    }

    public function store(Request $request, ServicioMetas $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::META_CONFIGURAR, $this->ambitoEmpresa());
        $datos = $request->validate([
            'clave' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'nombre' => ['required', 'string', 'max:120'],
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d'],
            'periodo_reporte_uuid' => ['nullable', 'uuid'],
        ]);
        $periodoReporteId = $this->idPorUuid('periodos_reporte', $datos['periodo_reporte_uuid'] ?? null, 'periodo_reporte_uuid');
        $p = $servicio->abrir($usuario, $datos['clave'], $datos['nombre'], $datos['desde'], $datos['hasta'], $periodoReporteId);

        return response()->json(['data' => PresentadorCobranza::periodo($p)], 201);
    }

    public function show(Request $request, string $periodo): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::META_VER);
        $p = $this->periodo($periodo);
        $metas = DB::table('metas_cobranza')->where('empresa_id', $p->empresa_id)->where('periodo_id', $p->id)
            ->orderBy('alcance_tipo')->orderBy('alcance_id')->get()
            ->map(fn ($m) => ['alcance_tipo' => (string) $m->alcance_tipo, 'alcance_id' => (int) $m->alcance_id, 'monto_meta' => (string) $m->monto_meta,
                'contratos' => (int) $m->contratos, 'cuotas' => (int) $m->cuotas])->all();

        return response()->json(['data' => PresentadorCobranza::periodo($p) + ['metas' => ServicioMetas::presentar($this->limitar(array_values($metas), $usuario, Permisos::META_VER, $p))]]);
    }

    public function cerrar(Request $request, string $periodo, ServicioMetas $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::PERIODO_CERRAR, $this->ambitoEmpresa());

        return response()->json(['data' => PresentadorCobranza::periodo($servicio->cerrar($this->periodo($periodo), $usuario))]);
    }

    public function efectividad(Request $request, string $periodo, ServicioMetas $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::EFECTIVIDAD_VER_EQUIPO);
        $datos = $request->validate(['alcance' => ['nullable', Rule::enum(AlcanceMeta::class)]]);
        $p = $this->periodo($periodo);
        $filas = $servicio->efectividad($p, isset($datos['alcance']) ? AlcanceMeta::from($datos['alcance']) : null);

        return response()->json(['data' => ServicioMetas::presentar($this->limitar($filas, $usuario, Permisos::EFECTIVIDAD_VER_EQUIPO, $p)), 'periodo' => PresentadorCobranza::periodo($p)]);
    }

    public function miEfectividad(Request $request, string $periodo, ServicioMetas $servicio): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::EFECTIVIDAD_VER_PROPIA);
        $p = $this->periodo($periodo);
        $filas = array_values(array_filter($servicio->efectividad($p, AlcanceMeta::Gestor), fn (array $f) => $f['alcance_id'] === $usuario->id));

        return response()->json(['data' => ServicioMetas::presentar($filas)[0] ?? null, 'periodo' => PresentadorCobranza::periodo($p)]);
    }

    /**
     * Limita filas (gestor/ruta/sucursal) a las sucursales donde el usuario tiene el permiso.
     *
     * @param  list<array<string, mixed>>  $filas
     * @return list<array<string, mixed>>
     */
    private function limitar(array $filas, User $usuario, string $permiso, PeriodoCobranza $p): array
    {
        if (! $this->autorizador instanceof AutorizadorCoreLana) {
            return $filas;
        }
        $a = $this->autorizador->alcance($usuario, $permiso);
        if ($a->total) {
            return $filas;
        }
        $q = DB::table('sucursales')->where('empresa_id', $p->empresa_id);
        $this->filtrarPorAlcance($q, $usuario, $permiso, 'id');
        $sucursales = $q->pluck('id')->map(fn ($v) => (int) $v)->all();
        $permitidos = [
            'sucursal' => $sucursales,
            'ruta' => DB::table('rutas')->where('empresa_id', $p->empresa_id)->whereIn('sucursal_id', $sucursales ?: [0])->pluck('id')->map(fn ($v) => (int) $v)->all(),
            'gestor' => DB::table('metas_cobranza_detalle')->where('empresa_id', $p->empresa_id)->where('periodo_id', $p->id)
                ->whereIn('sucursal_id', $sucursales ?: [0])->whereNotNull('gestor_id')->distinct()->pluck('gestor_id')->map(fn ($v) => (int) $v)->all(),
        ];

        return array_values(array_filter($filas, fn (array $f) => in_array($f['alcance_id'], $permitidos[$f['alcance_tipo']] ?? [], true)));
    }

    private function periodo(string $uuid): PeriodoCobranza
    {
        /** @var PeriodoCobranza|null $p */
        $p = PeriodoCobranza::query()->where('uuid', $uuid)->first();

        return $p ?? throw ErrorCobranza::noEncontrado('El periodo de cobranza');
    }
}
