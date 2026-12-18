<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Http\Controladores;

use App\Dominios\Reportes\Servicios\BusquedaGlobal;
use App\Dominios\Reportes\Servicios\TableroIndicadores;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tablero de inicio (indicadores en vivo por rol/ámbito) y búsqueda global de la paleta de
 * comandos. La autorización es por sección/grupo con el permiso de consulta del dominio dueño del
 * dato, en el ámbito del usuario (ver TableroIndicadores y BusquedaGlobal); sin ninguno → 403.
 */
final class TableroControlador extends ControladorReportes
{
    /** Mensajes claros para quien escribe en la paleta (qué falta y cómo corregirlo). */
    private const MENSAJES_BUSQUEDA = [
        'q.required' => 'Escribe lo que quieres buscar: número de contrato o nombre del cliente.',
        'q.min' => 'Escribe al menos 2 letras o números para buscar.',
        'q.max' => 'La búsqueda es demasiado larga: usa como máximo 100 caracteres.',
    ];

    public function indicadores(Request $request, TableroIndicadores $tablero): JsonResponse
    {
        return response()->json(['data' => $tablero->para($this->usuario($request))]);
    }

    public function buscar(Request $request, BusquedaGlobal $busqueda): JsonResponse
    {
        $datos = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']], self::MENSAJES_BUSQUEDA);

        return response()->json(['data' => $busqueda->buscar($this->usuario($request), $datos['q'])]);
    }
}
