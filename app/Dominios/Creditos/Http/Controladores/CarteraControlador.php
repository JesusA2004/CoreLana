<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Http\Controladores;

use App\Dominios\Creditos\Enums\CriterioTraspaso;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Http\Recursos\PresentadorCredito;
use App\Dominios\Creditos\Modelos\AsignacionCartera;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\TraspasoCartera;
use App\Dominios\Creditos\Permisos;
use App\Dominios\Creditos\Servicios\ServicioCartera;
use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Nucleo\Api\Paginacion\PaginaCursor;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Cartera: pendiente de traspaso (bajas) y traspasos (crear → validar → autorizar → ejecutar).
 * Los permisos de traspaso los verifica ServicioCartera (creditos.traspaso.*).
 */
final class CarteraControlador extends ControladorCreditos
{
    public function pendienteTraspaso(Request $request): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::CARTERA_VER);
        $q = Credito::query()->whereExists(fn ($s) => $s->selectRaw('1')->from('asignaciones_cartera as a')->whereColumn('a.credito_id', 'creditos.id')
            ->whereNotNull('a.pendiente_traspaso_desde')->whereNull('a.vigente_hasta'));
        $this->filtrarPorAlcance($q, $usuario, Permisos::CARTERA_VER);
        $pagina = $q->orderBy('creditos.id')->cursorPaginate(100);
        $datos = [];
        foreach ($pagina->items() as $c) {
            foreach (AsignacionCartera::query()->where('credito_id', $c->id)->whereNotNull('pendiente_traspaso_desde')->whereNull('vigente_hasta')->get() as $a) {
                $datos[] = PresentadorCredito::asignacion($a, $c);
            }
        }

        return response()->json(PaginaCursor::respuesta($pagina, $datos));
    }

    public function index(Request $request): JsonResponse
    {
        $usuario = $this->usuario($request);
        $q = TraspasoCartera::query()->when($request->filled('estado'), fn ($q) => $q->where('estado', (string) $request->query('estado')));
        // Ámbito: traspasos de las sucursales donde el usuario tiene el permiso (los de nivel empresa,
        // sucursal_id NULL, solo con alcance total), más los que creó o donde es origen/destino.
        if (! $this->autorizador instanceof AutorizadorCoreLana) {
            $this->autorizar($request, Permisos::TRASPASO_VER);
        } else {
            $a = $this->autorizador->alcance($usuario, Permisos::TRASPASO_VER);
            if ($a->vacio()) {
                $this->autorizar($request, Permisos::TRASPASO_VER); // 403 con el mensaje estándar
            }
            if (! $a->total) {
                $q->where(fn ($w) => $w->whereIn('sucursal_id', FiltroAlcance::sucursales($a))
                    ->orWhereIn('sucursal_id', fn ($s) => $s->select('sucursal_id')->from('nodos_operativos')->whereIn('id', $a->nodos === [] ? [0] : $a->nodos))
                    ->orWhere('creado_por', $usuario->id)->orWhere('origen_usuario_id', $usuario->id)->orWhere('destino_usuario_id', $usuario->id));
            }
        }
        $pagina = $q->orderByDesc('id')->cursorPaginate(50);

        return response()->json(PaginaCursor::respuesta($pagina, collect($pagina->items())->map(fn (TraspasoCartera $t) => PresentadorCredito::traspaso($t))->all()));
    }

    public function store(Request $request, ServicioCartera $cartera): JsonResponse
    {
        $usuario = $this->usuario($request);
        $d = $request->validate([
            'criterio' => ['required', Rule::enum(CriterioTraspaso::class)],
            'origen_usuario' => ['nullable', 'uuid'],
            'origen_ruta' => ['nullable', 'uuid'],
            'destino_usuario' => ['required', 'uuid'],
            'destino_ruta' => ['nullable', 'uuid'],
            'sucursal' => ['nullable', 'uuid'],
            'creditos' => ['required_if:criterio,seleccion', 'array', 'max:5000'],
            'creditos.*' => ['uuid'],
            'filtro' => ['required_if:criterio,filtro', 'array'],
            'filtro.nombre' => ['sometimes', 'string', 'min:3', 'max:100'],
            'filtro.numero_contrato' => ['sometimes', 'string', 'max:21'],
            'filtro.estado' => ['sometimes', 'array'],
            'filtro.dias_atraso_min' => ['sometimes', 'integer', 'min:0'],
            'filtro.dias_atraso_max' => ['sometimes', 'integer', 'min:0'],
            'filtro.sucursal' => ['sometimes', 'uuid'],
            'tipo_motivo' => ['sometimes', Rule::in(['operativo', 'baja_colaborador', 'rotacion', 'ausencia', 'otro'])],
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ]);
        $seleccion = null;
        if ($d['criterio'] === CriterioTraspaso::Seleccion->value) {
            $uuids = array_values(array_unique($d['creditos']));
            $seleccion = Credito::query()->whereIn('uuid', $uuids)->pluck('id')->all();
            $seleccion = array_values(array_map('intval', $seleccion));
            if (count($seleccion) !== count($uuids)) {
                throw new ErrorCredito('credito_invalido', 'Algún crédito seleccionado no existe.', ['creditos' => ['Crédito inexistente.']], 422);
            }
        }
        $filtro = $d['filtro'] ?? null;
        if (is_array($filtro) && isset($filtro['sucursal'])) {
            $filtro['sucursal_id'] = $this->idPorUuid('sucursales', $filtro['sucursal'], 'filtro.sucursal');
            unset($filtro['sucursal']);
        }
        $t = $cartera->crearTraspaso([
            'criterio' => $d['criterio'],
            'origen_usuario_id' => isset($d['origen_usuario']) ? $this->buscarUsuarioId($d['origen_usuario'], 'origen_usuario') : null,
            'origen_ruta_id' => $this->idPorUuid('rutas', $d['origen_ruta'] ?? null, 'origen_ruta'),
            'destino_usuario_id' => $this->buscarUsuarioId($d['destino_usuario'], 'destino_usuario'),
            'destino_ruta_id' => $this->idPorUuid('rutas', $d['destino_ruta'] ?? null, 'destino_ruta'),
            'sucursal_id' => $this->idPorUuid('sucursales', $d['sucursal'] ?? null, 'sucursal'),
            'filtro' => $filtro,
            'seleccion' => $seleccion,
            'tipo_motivo' => $d['tipo_motivo'] ?? 'operativo',
            'motivo' => $d['motivo'],
        ], $usuario);

        return response()->json(['data' => PresentadorCredito::traspaso($t)], 201);
    }

    public function show(Request $request, string $traspaso): JsonResponse
    {
        $usuario = $this->usuario($request);
        $t = $this->traspaso($traspaso);
        if (! in_array($usuario->id, [$t->creado_por, $t->origen_usuario_id, $t->destino_usuario_id], true)) {
            $this->autorizador->verificar($usuario, Permisos::TRASPASO_VER, new AmbitoOperacion($t->empresa_id, sucursalId: $t->sucursal_id));
        }

        return response()->json(['data' => PresentadorCredito::traspaso($t)]);
    }

    public function validar(Request $request, string $traspaso, ServicioCartera $cartera): JsonResponse
    {
        return response()->json(['data' => PresentadorCredito::traspaso($cartera->validar($this->traspaso($traspaso), $this->usuario($request)))]);
    }

    public function autorizarTraspaso(Request $request, string $traspaso, ServicioCartera $cartera): JsonResponse
    {
        return response()->json(['data' => PresentadorCredito::traspaso($cartera->autorizar($this->traspaso($traspaso), $this->usuario($request)))]);
    }

    public function ejecutar(Request $request, string $traspaso, ServicioCartera $cartera): JsonResponse
    {
        $t = $this->traspaso($traspaso);

        return $this->idempotente($request, 'creditos.traspaso.ejecutar', ['traspaso' => $t->uuid], function () use ($cartera, $t, $request) {
            $r = $cartera->ejecutar($t, $this->usuario($request));

            return [PresentadorCredito::traspaso($r), $r];
        }, 202);
    }

    public function cancelar(Request $request, string $traspaso, ServicioCartera $cartera): JsonResponse
    {
        return response()->json(['data' => PresentadorCredito::traspaso($cartera->cancelar($this->traspaso($traspaso), $this->usuario($request)))]);
    }

    private function traspaso(string $uuid): TraspasoCartera
    {
        /** @var TraspasoCartera|null $t */
        $t = TraspasoCartera::query()->where('uuid', $uuid)->first();

        return $t ?? throw ErrorCredito::noEncontrado('Traspaso');
    }
}
