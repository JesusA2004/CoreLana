<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Http\Recursos\LayoutRecurso;
use App\Dominios\Tesoreria\Modelos\Banco;
use App\Dominios\Tesoreria\Modelos\LayoutEstadoCuenta;
use App\Dominios\Tesoreria\Permisos;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LayoutsControlador extends ControladorTesoreria
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::LAYOUT_VER);

        return LayoutRecurso::collection(LayoutEstadoCuenta::query()->with('banco')->orderBy('nombre')->get());
    }

    public function store(Request $request, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, Permisos::LAYOUT_GESTIONAR);
        $datos = $this->validar($request, true);

        $layout = DB::transaction(function () use ($datos, $auditoria) {
            $layout = LayoutEstadoCuenta::query()->create($datos);
            $auditoria->registrar('tesoreria.layout.creado', $layout, null, $datos);

            return $layout;
        });

        return (new LayoutRecurso($layout->load('banco')))->response()->setStatusCode(201);
    }

    public function update(Request $request, LayoutEstadoCuenta $layout, Auditoria $auditoria): LayoutRecurso
    {
        $this->autorizar($request, Permisos::LAYOUT_GESTIONAR);
        $datos = $this->validar($request, false);

        DB::transaction(function () use ($layout, $datos, $auditoria) {
            $antes = $layout->only(array_keys($datos));
            $layout->update($datos);
            $auditoria->registrar('tesoreria.layout.actualizado', $layout, $antes, $datos);
        });

        return new LayoutRecurso($layout->load('banco'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validar(Request $request, bool $alta): array
    {
        $req = $alta ? 'required' : 'sometimes';
        $datos = $request->validate([
            'nombre' => [$req, 'string', 'max:120'],
            'banco' => ['sometimes', 'nullable', 'uuid'],
            'formato' => [$req, 'in:csv,xlsx'],
            'delimitador' => ['sometimes', 'string', 'size:1'],
            'codificacion' => ['sometimes', 'string', 'in:UTF-8,ISO-8859-1,Windows-1252'],
            'filas_encabezado' => ['sometimes', 'integer', 'between:0,50'],
            'formato_fecha' => ['sometimes', 'string', 'max:20'],
            'separador_decimal' => ['sometimes', 'in:.,\,'],
            'separador_miles' => ['sometimes', 'nullable', 'string', 'max:1'],
            'mapeo' => [$req, 'array'],
            'mapeo.*' => ['integer', 'between:0,200'],
            'activo' => ['sometimes', 'boolean'],
        ]);

        if (isset($datos['mapeo'])) {
            $desconocidos = array_diff(array_keys($datos['mapeo']), LayoutEstadoCuenta::CAMPOS);
            $faltantes = array_diff(['fecha_operacion', 'concepto'], array_keys($datos['mapeo']));
            $sinImporte = ! isset($datos['mapeo']['monto']) && ! isset($datos['mapeo']['cargo'], $datos['mapeo']['abono']);
            if ($desconocidos !== [] || $faltantes !== [] || $sinImporte) {
                throw ValidationException::withMessages(['mapeo' => 'El mapeo requiere fecha_operacion, concepto y monto (o cargo y abono); campos válidos: '.implode(', ', LayoutEstadoCuenta::CAMPOS).'.']);
            }
        }
        if (array_key_exists('separador_miles', $datos)) {
            $datos['separador_miles'] = (string) ($datos['separador_miles'] ?? '');
        }
        if (array_key_exists('banco', $datos)) {
            $datos['banco_id'] = $datos['banco'] !== null ? Banco::query()->where('uuid', $datos['banco'])->value('id') : null;
            if ($datos['banco'] !== null && $datos['banco_id'] === null) {
                throw ValidationException::withMessages(['banco' => 'El banco no existe.']);
            }
            unset($datos['banco']);
        }

        return $datos;
    }
}
