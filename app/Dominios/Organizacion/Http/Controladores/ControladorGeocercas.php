<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Controladores;

use App\Dominios\Organizacion\Acciones\GuardarGeocerca;
use App\Dominios\Organizacion\Enums\VinculoGeocerca;
use App\Dominios\Organizacion\Http\Recursos\RecursoGeocerca;
use App\Dominios\Organizacion\Http\Solicitudes\SolicitudGeocerca;
use App\Dominios\Organizacion\Modelos\Geocerca;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Servicios\AmbitosOrganizacion;
use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use App\Dominios\Organizacion\Servicios\ServicioGeocercas;
use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Nucleo\Seguridad\AmbitoOperacion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Geocercas. Ámbito: el de la sucursal/nodo vinculado; sin vínculo (o ruta) = empresa
 * para escribir y "cualquier asignación con el permiso" para leer.
 */
final class ControladorGeocercas extends ControladorBase
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $alcance = $this->alcance($request, 'organizacion.geocerca.ver');
        $consulta = Geocerca::query()->orderBy('id');
        $this->filtrar($consulta, $alcance);

        if ($request->has('activa')) {
            $consulta->where('activa', $request->boolean('activa'));
        }

        return RecursoGeocerca::collection($consulta->cursorPaginate($this->porPagina($request)));
    }

    public function cercanas(Request $request, ServicioGeocercas $geo): AnonymousResourceCollection
    {
        $datos = $request->validate([
            'latitud' => ['required', 'numeric', 'between:-90,90'],
            'longitud' => ['required', 'numeric', 'between:-180,180'],
            'radio_metros' => ['required', 'numeric', 'gt:0', 'max:200000'],
        ]);
        $alcance = $this->alcance($request, 'organizacion.geocerca.ver');

        $ids = $this->filtrar(Geocerca::query(), $alcance)->pluck('id')->all();
        $geocercas = $geo->cercanos((float) $datos['latitud'], (float) $datos['longitud'], (float) $datos['radio_metros'])
            ->filter(fn (Geocerca $g) => in_array($g->id, $ids, true))->values();

        return RecursoGeocerca::collection($geocercas);
    }

    public function store(SolicitudGeocerca $solicitud, GuardarGeocerca $accion): JsonResponse
    {
        [$tipo, $id, $ambito] = $this->vinculo($solicitud->input('vinculo'));
        $this->autorizar($solicitud, 'organizacion.geocerca.crear', $ambito ?? AmbitoOperacion::empresa($this->contexto->idRequerido()));

        /** @var array{nombre?: string, tipo?: string, latitud?: float|null, longitud?: float|null, radio_metros?: float|null, geometria?: array<string, mixed>|null, activa?: bool} $datos */
        $datos = $solicitud->safe()->except(['vinculo']);
        $geocerca = $this->ejecutar(fn () => $accion->ejecutar(null, $datos, $tipo, $id));

        return $this->detalle($geocerca)->response()->setStatusCode(201);
    }

    public function show(Request $request, string $geocerca): RecursoGeocerca
    {
        $modelo = $this->buscar(Geocerca::class, $geocerca);
        $this->autorizar($request, 'organizacion.geocerca.ver', $this->ambitoDe($modelo));

        return $this->detalle($modelo);
    }

    public function update(SolicitudGeocerca $solicitud, string $geocerca, GuardarGeocerca $accion): RecursoGeocerca
    {
        $modelo = $this->buscar(Geocerca::class, $geocerca);
        $permiso = $solicitud->has('activa') && ! $solicitud->boolean('activa') ? 'organizacion.geocerca.desactivar' : 'organizacion.geocerca.editar';
        $this->autorizar($solicitud, $permiso, $this->ambitoDe($modelo) ?? AmbitoOperacion::empresa($this->contexto->idRequerido()));

        $cambiarVinculo = $solicitud->has('vinculo');
        [$tipo, $id, $ambito] = $this->vinculo($solicitud->input('vinculo'));

        if ($cambiarVinculo) {
            $this->autorizar($solicitud, $permiso, $ambito ?? AmbitoOperacion::empresa($this->contexto->idRequerido()));
        }

        /** @var array{nombre?: string, tipo?: string, latitud?: float|null, longitud?: float|null, radio_metros?: float|null, geometria?: array<string, mixed>|null, activa?: bool} $datos */
        $datos = $solicitud->safe()->except(['vinculo']);

        return $this->detalle($this->ejecutar(fn () => $accion->ejecutar($modelo, $datos, $tipo, $id, $cambiarVinculo)));
    }

    /**
     * Evalúa si un punto (con su precisión GPS) cae dentro de la geocerca.
     */
    public function evaluar(Request $request, string $geocerca, ServicioGeocercas $geo): JsonResponse
    {
        $datos = $request->validate([
            'latitud' => ['required', 'numeric', 'between:-90,90'],
            'longitud' => ['required', 'numeric', 'between:-180,180'],
            'precision_metros' => ['nullable', 'numeric', 'min:0'],
        ]);
        $modelo = $this->buscar(Geocerca::class, $geocerca);
        $this->autorizar($request, 'organizacion.geocerca.ver', $this->ambitoDe($modelo));

        $lat = (float) $datos['latitud'];
        $lng = (float) $datos['longitud'];
        $precision = (float) ($datos['precision_metros'] ?? 0);

        return new JsonResponse(['data' => [
            'dentro' => $geo->puntoDentro($modelo, $lat, $lng, $precision),
            'distancia_metros' => round($geo->distanciaMetros($modelo, $lat, $lng), 2),
            'precision_aplicada_metros' => min($precision, ServicioGeocercas::PRECISION_MAXIMA_METROS),
        ]]);
    }

    private function detalle(Geocerca $geocerca): RecursoGeocerca
    {
        $recurso = new RecursoGeocerca($geocerca);
        $recurso->conGeometria = true;

        return $recurso;
    }

    private function ambitoDe(Geocerca $g): ?AmbitoOperacion
    {
        return match ($g->vinculo_tipo) {
            VinculoGeocerca::Sucursal => new AmbitoOperacion($g->empresa_id, sucursalId: $g->vinculo_id),
            VinculoGeocerca::NodoOperativo => new AmbitoOperacion($g->empresa_id, nodoId: $g->vinculo_id),
            default => null,
        };
    }

    /**
     * @return array{0: VinculoGeocerca|null, 1: int|null, 2: AmbitoOperacion|null}
     */
    private function vinculo(mixed $vinculo): array
    {
        if (! is_array($vinculo) || ! isset($vinculo['tipo'], $vinculo['uuid'])) {
            return [null, null, null];
        }

        $tipo = VinculoGeocerca::from((string) $vinculo['tipo']);
        $uuid = (string) $vinculo['uuid'];

        if ($tipo === VinculoGeocerca::Sucursal) {
            $s = $this->buscar(Sucursal::class, $uuid);

            return [$tipo, $s->id, AmbitosOrganizacion::de($s)];
        }

        if ($tipo === VinculoGeocerca::NodoOperativo) {
            $n = $this->buscar(NodoOperativo::class, $uuid);

            return [$tipo, $n->id, AmbitosOrganizacion::de($n)];
        }

        try {
            $id = DB::table('rutas')->where('empresa_id', $this->contexto->idRequerido())->where('uuid', $uuid)->value('id');
        } catch (QueryException) {
            $id = null;
        }

        if ($id === null) {
            throw new ExcepcionApi(422, 'datos_invalidos', 'La ruta no existe.');
        }

        return [$tipo, (int) $id, null];
    }

    /**
     * @param  Builder<Geocerca>  $consulta
     * @return Builder<Geocerca>
     */
    private function filtrar(Builder $consulta, AlcanceUsuario $alcance): Builder
    {
        if ($alcance->total) {
            return $consulta;
        }

        $nodos = DB::table('nodos_operativos')->select('id')->where(fn ($w) => $w->whereIn('sucursal_id', FiltroAlcance::sucursales($alcance))
            ->orWhereIn('id', $alcance->nodos === [] ? [0] : $alcance->nodos));

        return $consulta->where(function ($w) use ($alcance, $nodos): void {
            $w->whereNull('vinculo_tipo')
                ->orWhere('vinculo_tipo', VinculoGeocerca::Ruta->value)
                ->orWhere(fn ($s) => $s->where('vinculo_tipo', VinculoGeocerca::Sucursal->value)->whereIn('vinculo_id', FiltroAlcance::sucursales($alcance)))
                ->orWhere(fn ($n) => $n->where('vinculo_tipo', VinculoGeocerca::NodoOperativo->value)->whereIn('vinculo_id', $nodos));
        });
    }
}
