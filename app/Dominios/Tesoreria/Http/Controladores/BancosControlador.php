<?php

namespace App\Dominios\Tesoreria\Http\Controladores;

use App\Dominios\Tesoreria\Acciones\InstalarCatalogoBancos;
use App\Dominios\Tesoreria\Http\Recursos\BancoRecurso;
use App\Dominios\Tesoreria\Modelos\Banco;
use App\Dominios\Tesoreria\Permisos;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class BancosControlador extends ControladorTesoreria
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->autorizar($request, Permisos::BANCO_VER);

        return BancoRecurso::collection(Banco::query()->when($request->boolean('solo_activos'), fn ($q) => $q->where('activo', true))->orderBy('clave_banxico')->get());
    }

    public function store(Request $request, Auditoria $auditoria): JsonResponse
    {
        $this->autorizar($request, Permisos::BANCO_CREAR);
        $empresaId = $this->contexto->idRequerido();
        $datos = $request->validate([
            'clave_banxico' => ['required', 'string', 'regex:/^\d{3}$/', Rule::unique('bancos', 'clave_banxico')->where('empresa_id', $empresaId)],
            'codigo_spei' => ['nullable', 'string', 'regex:/^\d{5}$/'],
            'nombre' => ['required', 'string', 'max:150'],
            'nombre_corto' => ['nullable', 'string', 'max:60'],
        ]);

        $banco = DB::transaction(function () use ($datos, $auditoria) {
            $banco = Banco::query()->create($datos);
            $auditoria->registrar('tesoreria.banco.creado', $banco, null, $datos);

            return $banco;
        });

        return (new BancoRecurso($banco))->response()->setStatusCode(201);
    }

    public function update(Request $request, Banco $banco, Auditoria $auditoria): BancoRecurso
    {
        $this->autorizar($request, Permisos::BANCO_EDITAR);
        $datos = $request->validate([
            'codigo_spei' => ['sometimes', 'nullable', 'string', 'regex:/^\d{5}$/'],
            'nombre' => ['sometimes', 'string', 'max:150'],
            'nombre_corto' => ['sometimes', 'nullable', 'string', 'max:60'],
            'activo' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($banco, $datos, $auditoria) {
            $antes = $banco->only(array_keys($datos));
            $banco->update($datos);
            $auditoria->registrar('tesoreria.banco.actualizado', $banco, $antes, $datos);
        });

        return new BancoRecurso($banco);
    }

    public function instalarCatalogo(Request $request, InstalarCatalogoBancos $accion): JsonResponse
    {
        $this->autorizar($request, Permisos::BANCO_CREAR);

        return response()->json(['agregados' => $accion->ejecutar()]);
    }
}
