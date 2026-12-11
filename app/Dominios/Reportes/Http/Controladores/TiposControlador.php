<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Http\Controladores;

use App\Dominios\Reportes\Contratos\DefinicionReporte;
use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Enums\TipoColumna;
use App\Dominios\Reportes\Servicios\RegistroReportes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Catálogo de reportes que el usuario puede solicitar: columnas, ordenables, parámetros y formatos. */
final class TiposControlador extends ControladorReportes
{
    public function index(Request $request, RegistroReportes $registro): JsonResponse
    {
        $usuario = $this->usuario($request);
        $tipos = array_values(array_filter($registro->todas(), fn (DefinicionReporte $d) => $this->autorizador->puede($usuario, $d->permiso())));

        return response()->json(['data' => array_map(fn (DefinicionReporte $d) => $this->resumen($d), $tipos)]);
    }

    public function show(Request $request, string $tipo, RegistroReportes $registro): JsonResponse
    {
        $definicion = $registro->obtener($tipo);
        $this->exigirPermiso($request, $definicion->permiso());

        return response()->json(['data' => $this->resumen($definicion) + [
            'columnas' => array_map(fn (Columna $c) => $c->aArreglo(), $definicion->columnas()),
            'ordenables' => $definicion->ordenables(),
            'parametros' => array_map(fn ($r) => is_array($r) ? array_map(fn ($x) => is_string($x) ? $x : get_debug_type($x), $r) : (string) $r, $definicion->reglas()),
            'diseno_predeterminado' => $definicion->disenoPredeterminado(),
            'formatos_columna' => TipoColumna::FORMATOS_VISTA,
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function resumen(DefinicionReporte $d): array
    {
        return [
            'clave' => $d->clave(), 'nombre' => $d->nombre(), 'descripcion' => $d->descripcion(),
            'layout_fijo' => $d->esLayoutFijo(), 'formatos' => array_map(fn ($f) => $f->value, $d->formatos()),
        ];
    }
}
