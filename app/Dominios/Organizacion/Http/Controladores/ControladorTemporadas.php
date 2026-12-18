<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Controladores;

use App\Nucleo\Temporadas\ServicioTemporadas;
use App\Nucleo\Temporadas\Temporada;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Decoración de temporada por empresa (docs/temporadas.md):
 * GET  /api/v1/organizacion/temporadas  → ajustes, temporada vigente y calendario del año.
 * PUT  /api/v1/organizacion/temporadas  → activar/desactivar, excluir temporadas o fijar una.
 */
final class ControladorTemporadas extends ControladorBase
{
    public function show(Request $request, ServicioTemporadas $temporadas): JsonResponse
    {
        $this->autorizar($request, 'organizacion.temporada.ver');

        return response()->json(['data' => $this->estado($temporadas)]);
    }

    public function update(Request $request, ServicioTemporadas $temporadas): JsonResponse
    {
        $this->autorizar($request, 'organizacion.temporada.configurar');

        /** @var array{habilitadas?: bool, forzada?: string|null, excluidas?: list<string>} $datos */
        $datos = $request->validate([
            'habilitadas' => ['sometimes', 'boolean'],
            'forzada' => ['sometimes', 'nullable', 'string', Rule::in(Temporada::claves())],
            'excluidas' => ['sometimes', 'array', 'max:15'],
            'excluidas.*' => ['string', 'distinct', Rule::in(Temporada::claves())],
        ], [
            'habilitadas.boolean' => 'Indica si la decoración está activa con verdadero o falso.',
            'forzada.in' => 'La temporada indicada no existe.',
            'excluidas.array' => 'Las temporadas excluidas deben enviarse como lista.',
            'excluidas.*.in' => 'Una de las temporadas excluidas no existe.',
            'excluidas.*.distinct' => 'Hay temporadas repetidas en la lista de excluidas.',
        ]);

        $empresaId = $this->contexto->idRequerido();
        $this->ejecutar(fn () => $temporadas->configurar($empresaId, $datos, $this->usuario($request)->id));

        return response()->json(['data' => $this->estado(app(ServicioTemporadas::class))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function estado(ServicioTemporadas $temporadas): array
    {
        $empresaId = $this->contexto->idRequerido();
        $ajustes = $temporadas->ajustesEmpresa($empresaId);

        return [
            'habilitadas' => $ajustes['habilitadas'],
            'habilitadas_en_plataforma' => (bool) config('temporadas.habilitadas', true),
            'forzada' => $ajustes['forzada'],
            'excluidas' => $ajustes['excluidas'],
            'zona_horaria' => $ajustes['zona'],
            'vigente' => $temporadas->actual($empresaId),
            'calendario' => $temporadas->catalogo($empresaId),
        ];
    }
}
