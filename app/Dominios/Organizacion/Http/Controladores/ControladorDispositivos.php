<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Controladores;

use App\Dominios\Organizacion\Acciones\AsignarDispositivo;
use App\Dominios\Organizacion\Acciones\CambiarEstadoDispositivo;
use App\Dominios\Organizacion\Enums\EstadoDispositivo;
use App\Dominios\Organizacion\Http\Recursos\RecursoDispositivo;
use App\Dominios\Organizacion\Http\Solicitudes\ReglasOrganizacion;
use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Dispositivos de la empresa. Alcance: con asignación de empresa se ven todos; con asignaciones
 * inferiores, los dispositivos de usuarios asignados dentro de las unidades cubiertas.
 */
final class ControladorDispositivos extends ControladorBase
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $alcance = $this->alcance($request, 'organizacion.dispositivo.ver');
        $consulta = Dispositivo::query()->with('usuario')->orderBy('id');
        $this->filtrar($consulta, $alcance);

        if ($request->filled('estado')) {
            $consulta->where('estado', $request->string('estado')->toString());
        }

        return RecursoDispositivo::collection($consulta->cursorPaginate($this->porPagina($request)));
    }

    public function show(Request $request, string $dispositivo): RecursoDispositivo
    {
        return new RecursoDispositivo($this->autorizado($request, $dispositivo, 'organizacion.dispositivo.ver'));
    }

    public function autorizarDispositivo(Request $request, string $dispositivo, CambiarEstadoDispositivo $accion): RecursoDispositivo
    {
        return $this->cambiar($request, $dispositivo, 'organizacion.dispositivo.autorizar', EstadoDispositivo::Autorizado, $accion);
    }

    public function bloquear(Request $request, string $dispositivo, CambiarEstadoDispositivo $accion): RecursoDispositivo
    {
        return $this->cambiar($request, $dispositivo, 'organizacion.dispositivo.bloquear', EstadoDispositivo::Bloqueado, $accion);
    }

    public function revocar(Request $request, string $dispositivo, CambiarEstadoDispositivo $accion): RecursoDispositivo
    {
        return $this->cambiar($request, $dispositivo, 'organizacion.dispositivo.revocar', EstadoDispositivo::Revocado, $accion);
    }

    public function asignar(Request $request, string $dispositivo, AsignarDispositivo $accion): RecursoDispositivo
    {
        $datos = $request->validate(['usuario' => ['present', 'nullable', 'uuid', ReglasOrganizacion::usuarioDeEmpresa()]]);
        $modelo = $this->autorizado($request, $dispositivo, 'organizacion.dispositivo.asignar');
        $usuario = $datos['usuario'] === null ? null : User::query()->where('uuid', $datos['usuario'])->firstOrFail();

        return new RecursoDispositivo($accion->ejecutar($modelo, $usuario)->load('usuario'));
    }

    private function cambiar(Request $request, string $uuid, string $permiso, EstadoDispositivo $destino, CambiarEstadoDispositivo $accion): RecursoDispositivo
    {
        $motivo = $request->validate(['motivo' => ['nullable', 'string', 'max:300']])['motivo'] ?? null;
        $modelo = $this->autorizado($request, $uuid, $permiso);

        return new RecursoDispositivo($accion->ejecutar($modelo, $destino, $motivo)->load('usuario'));
    }

    private function autorizado(Request $request, string $uuid, string $permiso): Dispositivo
    {
        $alcance = $this->alcance($request, $permiso);
        $consulta = Dispositivo::query()->with('usuario')->where('uuid', $uuid);
        $this->filtrar($consulta, $alcance);

        /** @var Dispositivo|null $modelo */
        $modelo = $consulta->first();

        if ($modelo === null) {
            // Existe en la empresa pero fuera del ámbito → 403; no existe (u otra empresa) → 404.
            abort_if(Dispositivo::query()->where('uuid', $uuid)->exists(), 403, 'Fuera de su ámbito.');
            abort(404);
        }

        return $modelo;
    }

    /**
     * @param  Builder<Dispositivo>  $consulta
     */
    private function filtrar(Builder $consulta, AlcanceUsuario $alcance): void
    {
        if ($alcance->total) {
            return;
        }

        $nodos = $alcance->nodos === [] ? [0] : $alcance->nodos;
        $usuarios = DB::table('asignaciones_organizacionales')->select('usuario_id')
            ->where('empresa_id', $this->contexto->idRequerido())->where('activa', true)
            ->where(fn ($w) => $w->whereIn('sucursal_id', FiltroAlcance::sucursales($alcance))
                ->orWhereIn('nodo_operativo_id', DB::table('nodos_operativos')->select('id')->whereIn('sucursal_id', FiltroAlcance::sucursales($alcance)))
                ->orWhereIn('nodo_operativo_id', $nodos));

        $consulta->whereIn('usuario_id', $usuarios);
    }
}
