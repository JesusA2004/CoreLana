<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Http\Controladores;

use App\Dominios\Reportes\Excepciones\ErrorReportes;
use App\Dominios\Reportes\Modelos\VistaReporte;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\RegistroReportes;
use App\Dominios\Reportes\Servicios\ResolutorDiseno;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Diseños de reporte: compartidos (empresa, permiso vista.gestionar_compartidas) o privados (usuario).
 * Se validan contra el catálogo de columnas; los layouts Lendus no admiten vistas.
 */
final class VistasControlador extends ControladorReportes
{
    public function index(Request $request): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::VISTA_VER);
        $tipo = $request->query('tipo');

        return response()->json(['data' => VistaReporte::query()
            ->where(fn ($q) => $q->whereNull('usuario_id')->orWhere('usuario_id', $usuario->id))
            ->when(is_string($tipo), fn ($q) => $q->where('tipo_reporte', $tipo))
            ->where('activa', true)->orderBy('tipo_reporte')->orderBy('nombre')
            ->get()->map(fn (VistaReporte $v) => $v->aArreglo())->all()]);
    }

    public function show(Request $request, VistaReporte $vista): JsonResponse
    {
        $usuario = $this->exigirPermiso($request, Permisos::VISTA_VER);
        $this->accesible($vista, $usuario);

        return response()->json(['data' => $vista->aArreglo()]);
    }

    public function store(Request $request, RegistroReportes $registro, ResolutorDiseno $resolutor): JsonResponse
    {
        $usuario = $this->usuario($request);
        $d = $request->validate([
            'tipo_reporte' => ['required', 'string', 'max:60'],
            'nombre' => ['required', 'string', 'max:120'],
            'descripcion' => ['nullable', 'string', 'max:500'],
            'compartida' => ['sometimes', 'boolean'],
            'configuracion' => ['required', 'array'],
        ]);
        $compartida = (bool) ($d['compartida'] ?? false);
        $this->autorizador->verificar($usuario, $compartida ? Permisos::VISTA_GESTIONAR_COMPARTIDAS : Permisos::VISTA_GESTIONAR_PROPIAS);
        $definicion = $registro->obtener($d['tipo_reporte']);
        $this->autorizador->verificar($usuario, $definicion->permiso());
        $resolutor->validar($definicion, $d['configuracion']);

        $vista = DB::transaction(function () use ($d, $compartida, $usuario) {
            $v = VistaReporte::query()->create([
                'tipo_reporte' => $d['tipo_reporte'], 'nombre' => $d['nombre'], 'descripcion' => $d['descripcion'] ?? null,
                'usuario_id' => $compartida ? null : $usuario->id, 'configuracion' => $d['configuracion'],
                'creada_por' => $usuario->id, 'actualizada_por' => $usuario->id,
            ]);
            app(Auditoria::class)->registrar('reportes.vista.crear', $v, null, $v->aArreglo());

            return $v;
        });

        return response()->json(['data' => $vista->aArreglo()], 201);
    }

    public function update(Request $request, VistaReporte $vista, RegistroReportes $registro, ResolutorDiseno $resolutor): JsonResponse
    {
        $usuario = $this->usuario($request);
        $this->gestionable($vista, $usuario);
        $d = $request->validate([
            'nombre' => ['sometimes', 'string', 'max:120'],
            'descripcion' => ['nullable', 'string', 'max:500'],
            'configuracion' => ['sometimes', 'array'],
            'activa' => ['sometimes', 'boolean'],
        ]);
        if (isset($d['configuracion'])) {
            $resolutor->validar($registro->obtener($vista->tipo_reporte), $d['configuracion']);
        }
        DB::transaction(function () use ($vista, $d, $usuario) {
            $antes = $vista->aArreglo();
            $vista->fill($d + ['actualizada_por' => $usuario->id])->save();
            app(Auditoria::class)->registrar('reportes.vista.actualizar', $vista, $antes, $vista->aArreglo());
        });

        return response()->json(['data' => $vista->aArreglo()]);
    }

    private function accesible(VistaReporte $vista, User $usuario): void
    {
        if ($vista->usuario_id !== null && $vista->usuario_id !== $usuario->id) {
            throw new ErrorReportes('vista_ajena', 'La vista es privada de otro usuario.', null, 404);
        }
    }

    private function gestionable(VistaReporte $vista, User $usuario): void
    {
        $this->accesible($vista, $usuario);
        $this->autorizador->verificar($usuario, $vista->usuario_id === null ? Permisos::VISTA_GESTIONAR_COMPARTIDAS : Permisos::VISTA_GESTIONAR_PROPIAS);
    }
}
