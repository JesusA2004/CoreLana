<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Http\Controladores;

use App\Dominios\Reportes\Modelos\EquivalenciaLendus;
use App\Dominios\Reportes\Permisos;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Equivalencias de catálogos CoreLana → Lendus (exportación compatible). */
final class EquivalenciasControlador extends ControladorReportes
{
    public function index(Request $request): JsonResponse
    {
        $this->exigirPermiso($request, Permisos::EQUIVALENCIA_VER);
        $catalogo = $request->query('catalogo');

        return response()->json(['data' => EquivalenciaLendus::query()->when(is_string($catalogo), fn ($q) => $q->where('catalogo', $catalogo))
            ->orderBy('catalogo')->orderBy('valor_corelana')->get()->map(fn (EquivalenciaLendus $e) => $e->aArreglo())->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::EQUIVALENCIA_GESTIONAR);
        $d = $request->validate([
            'catalogo' => ['required', Rule::in(EquivalenciaLendus::CATALOGOS)],
            'valor_corelana' => ['required', 'string', 'max:120'],
            'valor_lendus' => ['required', 'string', 'max:200'],
        ]);
        $equivalencia = DB::transaction(function () use ($d, $usuario) {
            $e = EquivalenciaLendus::query()->updateOrCreate(
                ['catalogo' => $d['catalogo'], 'valor_corelana' => $d['valor_corelana']],
                ['valor_lendus' => $d['valor_lendus'], 'activa' => true, 'actualizada_por' => $usuario->id],
            );
            app(Auditoria::class)->registrar('reportes.equivalencia.guardar', $e, null, $e->aArreglo());

            return $e;
        });

        return response()->json(['data' => $equivalencia->aArreglo()], 201);
    }

    public function update(Request $request, EquivalenciaLendus $equivalencia): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::EQUIVALENCIA_GESTIONAR);
        $d = $request->validate(['valor_lendus' => ['sometimes', 'string', 'max:200'], 'activa' => ['sometimes', 'boolean']]);
        DB::transaction(function () use ($equivalencia, $d, $usuario) {
            $antes = $equivalencia->aArreglo();
            $equivalencia->fill($d + ['actualizada_por' => $usuario->id])->save();
            app(Auditoria::class)->registrar('reportes.equivalencia.actualizar', $equivalencia, $antes, $equivalencia->aArreglo());
        });

        return response()->json(['data' => $equivalencia->aArreglo()]);
    }
}
