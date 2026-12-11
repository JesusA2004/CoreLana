<?php

namespace App\Dominios\Contabilidad\Http\Controladores;

use App\Dominios\Contabilidad\Http\Recursos\PeriodoRecurso;
use App\Dominios\Contabilidad\Modelos\PeriodoContable;
use App\Dominios\Contabilidad\Permisos;
use App\Dominios\Contabilidad\Servicios\ServicioPeriodos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class PeriodosControlador extends ControladorContable
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::PERIODO_VER);
        $anio = $request->integer('anio');

        $periodos = PeriodoContable::query()
            ->when($anio > 0, fn ($q) => $q->where('anio', $anio))
            ->orderByDesc('fecha_inicio')
            ->limit(240)
            ->get();

        return PeriodoRecurso::collection($periodos);
    }

    public function abrir(Request $request, ServicioPeriodos $periodos): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::PERIODO_ABRIR);
        $datos = $request->validate([
            'anio' => ['required', 'integer', 'min:2000', 'max:2100'],
            'mes' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        return (new PeriodoRecurso($periodos->abrir((int) $datos['anio'], (int) $datos['mes'], $usuario->id)))->response()->setStatusCode(201);
    }

    public function iniciarCierre(Request $request, PeriodoContable $periodo, ServicioPeriodos $periodos): PeriodoRecurso
    {
        $usuario = $this->autorizar($request, Permisos::PERIODO_INICIAR_CIERRE);

        return new PeriodoRecurso($periodos->iniciarCierre($periodo, $usuario->id));
    }

    public function cancelarCierre(Request $request, PeriodoContable $periodo, ServicioPeriodos $periodos): PeriodoRecurso
    {
        $usuario = $this->autorizar($request, Permisos::PERIODO_INICIAR_CIERRE);

        return new PeriodoRecurso($periodos->cancelarCierre($periodo, $usuario->id, $request->string('motivo')->toString() ?: null));
    }

    public function cerrar(Request $request, PeriodoContable $periodo, ServicioPeriodos $periodos): PeriodoRecurso
    {
        $usuario = $this->autorizar($request, Permisos::PERIODO_CERRAR);

        return new PeriodoRecurso($periodos->cerrar($periodo, $usuario->id));
    }

    public function reabrir(Request $request, PeriodoContable $periodo, ServicioPeriodos $periodos): PeriodoRecurso
    {
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:10', 'max:1000']]);
        $usuario = $this->autorizar($request, Permisos::PERIODO_REABRIR);

        return new PeriodoRecurso($periodos->reabrir($periodo, $datos['motivo'], $usuario->id, $usuario->id));
    }
}
