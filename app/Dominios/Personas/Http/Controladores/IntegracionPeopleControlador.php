<?php

namespace App\Dominios\Personas\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Integraciones\People\SincronizadorColaboradores;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * Mapeo configurable sucursal de People → sucursal de CoreLana (catálogo sincronizado en
 * sucursales_people). Nunca se adivina por nombre: lo confirma una persona y queda auditado.
 */
final class IntegracionPeopleControlador extends Controller
{
    use AutorizaPersonas;

    public function sucursales(Request $request, ContextoEmpresa $contexto): JsonResponse
    {
        $this->autorizar($request, 'personas.colaborador.sincronizar_people');

        $filas = DB::table('sucursales_people as sp')
            ->leftJoin('sucursales as s', fn ($j) => $j->on('s.id', '=', 'sp.sucursal_id')->on('s.empresa_id', '=', 'sp.empresa_id'))
            ->where('sp.empresa_id', $contexto->idRequerido())
            ->orderBy('sp.nombre')
            ->get(['sp.people_id', 'sp.clave', 'sp.nombre', 'sp.activa', 'sp.eliminada', 's.uuid as sucursal_uuid', 's.nombre as sucursal_nombre', 'sp.mapeada_en'])
            ->map(fn ($f) => [
                'people_id' => (int) $f->people_id,
                'clave' => $f->clave,
                'nombre' => $f->nombre,
                'activa' => (bool) $f->activa,
                'eliminada' => (bool) $f->eliminada,
                'sucursal' => $f->sucursal_uuid === null ? null : ['uuid' => $f->sucursal_uuid, 'nombre' => $f->sucursal_nombre],
                'mapeada_en' => $f->mapeada_en,
            ]);

        return response()->json(['data' => $filas]);
    }

    public function mapearSucursal(Request $request, int $peopleSucursal, SincronizadorColaboradores $sincronizador): JsonResponse
    {
        $this->autorizar($request, 'personas.colaborador.sincronizar_people');
        $datos = $request->validate(
            ['sucursal_uuid' => ['present', 'nullable', 'uuid']],
            ['sucursal_uuid.present' => 'Falta la sucursal de CoreLana (o null para quitar el mapeo).', 'sucursal_uuid.uuid' => 'La sucursal no es válida.'],
        );

        $sucursalId = null;
        if ($datos['sucursal_uuid'] !== null) {
            $sucursalId = Sucursal::query()->where('uuid', $datos['sucursal_uuid'])->value('id');
            abort_if($sucursalId === null, 422, 'La sucursal de CoreLana no existe en esta empresa.');
        }

        abort_unless(DB::table('sucursales_people')->where('empresa_id', app(ContextoEmpresa::class)->idRequerido())->where('people_id', $peopleSucursal)->exists(),
            404, 'La sucursal de People no está en el catálogo sincronizado.');

        $actualizados = $sincronizador->mapearSucursal($peopleSucursal, $sucursalId === null ? null : (int) $sucursalId, (int) $request->user()?->getAuthIdentifier());

        return response()->json(['data' => ['people_id' => $peopleSucursal, 'sucursal_uuid' => $datos['sucursal_uuid'], 'colaboradores_actualizados' => $actualizados]]);
    }
}
