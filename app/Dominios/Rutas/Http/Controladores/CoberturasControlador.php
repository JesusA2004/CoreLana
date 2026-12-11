<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Http\Controladores;

use App\Dominios\Rutas\Enums\MotivoCobertura;
use App\Dominios\Rutas\Http\Recursos\PresentadorRutas as P;
use App\Dominios\Rutas\Modelos\CoberturaRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Permisos;
use App\Dominios\Rutas\Servicios\ConsultasCampo;
use App\Dominios\Rutas\Servicios\ServicioCoberturas;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Coberturas de ruta por gestor volante. Ámbito: el de la ruta cubierta. Autorizar exige un usuario
 * distinto del solicitante (segregación, verificarAprobacion).
 */
final class CoberturasControlador extends ControladorDominioRutas
{
    public function index(Request $request): JsonResponse
    {
        $alcance = $this->alcance($request, Permisos::COBERTURA_VER);
        $consulta = CoberturaRuta::query()->join('rutas', 'rutas.id', '=', 'coberturas_ruta.ruta_id')
            ->select('coberturas_ruta.*')->orderByDesc('coberturas_ruta.desde')->orderByDesc('coberturas_ruta.id');
        ConsultasCampo::filtrarAlcance($consulta, $alcance, 'rutas');

        if ($request->filled('ruta_uuid')) {
            $consulta->where('coberturas_ruta.ruta_id', $this->idPorUuid('rutas', $request->input('ruta_uuid')));
        }

        if ($request->filled('estado')) {
            $consulta->where('coberturas_ruta.estado', (string) $request->input('estado'));
        }

        $pagina = $consulta->cursorPaginate($this->porPagina($request));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (CoberturaRuta $c) => P::cobertura($c))->all(),
            'meta' => ['siguiente_cursor' => $pagina->nextCursor()?->encode()],
        ]);
    }

    public function store(Request $request, ServicioCoberturas $servicio): JsonResponse
    {
        $datos = $request->validate([
            'ruta_uuid' => ['required', 'uuid'],
            'gestor_volante_uuid' => ['required', 'uuid'],
            'motivo' => ['required', Rule::enum(MotivoCobertura::class)],
            'detalle' => ['nullable', 'string', 'max:500'],
            'desde' => ['required', 'date'],
            'hasta' => ['nullable', 'date', 'after:desde'],
        ]);
        $ruta = $this->buscar(Ruta::class, $datos['ruta_uuid']);
        $actor = $this->autorizar($request, Permisos::COBERTURA_CREAR, $ruta->ambito());
        $volante = User::query()->where('uuid', $datos['gestor_volante_uuid'])->firstOrFail();

        $cobertura = $servicio->crear($ruta, $volante, [
            'motivo' => $datos['motivo'],
            'detalle' => $datos['detalle'] ?? null,
            'desde' => CarbonImmutable::parse($datos['desde']),
            'hasta' => isset($datos['hasta']) ? CarbonImmutable::parse($datos['hasta']) : null,
        ], $actor);

        return response()->json(['data' => P::cobertura($cobertura)], 201);
    }

    public function show(Request $request, string $cobertura): JsonResponse
    {
        $modelo = $this->buscar(CoberturaRuta::class, $cobertura);
        $usuario = $this->usuario($request);

        if ($modelo->gestor_volante_id !== $usuario->id && $modelo->gestor_titular_id !== $usuario->id) {
            $this->autorizar($request, Permisos::COBERTURA_VER, $modelo->ruta->ambito());
        }

        return response()->json(['data' => P::cobertura($modelo)]);
    }

    public function autorizarCobertura(Request $request, string $cobertura, ServicioCoberturas $servicio): JsonResponse
    {
        $modelo = $this->buscar(CoberturaRuta::class, $cobertura);
        $actor = $this->usuario($request);
        $this->autorizador->verificarAprobacion($actor, $modelo->solicitada_por, Permisos::COBERTURA_AUTORIZAR, $modelo->ruta->ambito());

        // Volante de otra sucursal: gerente regional o superior con alcance sobre ambas sucursales.
        if ($modelo->entre_sucursales) {
            $this->autorizador->verificarAprobacion($actor, $modelo->solicitada_por, Permisos::COBERTURA_AUTORIZAR_ENTRE_SUCURSALES, $modelo->ruta->ambito());

            if ($modelo->sucursal_volante_id !== null) {
                $this->autorizador->verificarAprobacion($actor, $modelo->solicitada_por, Permisos::COBERTURA_AUTORIZAR_ENTRE_SUCURSALES,
                    new AmbitoOperacion($modelo->empresa_id, sucursalId: $modelo->sucursal_volante_id));
            }
        }

        return response()->json(['data' => P::cobertura($servicio->autorizar($modelo, $actor))]);
    }

    public function finalizar(Request $request, string $cobertura, ServicioCoberturas $servicio): JsonResponse
    {
        $modelo = $this->buscar(CoberturaRuta::class, $cobertura);
        $datos = $request->validate(['motivo' => ['nullable', 'string', 'max:300']]);
        $actor = $this->autorizar($request, Permisos::COBERTURA_FINALIZAR, $modelo->ruta->ambito());

        return response()->json(['data' => P::cobertura($servicio->finalizar($modelo, $actor, $datos['motivo'] ?? null))]);
    }
}
