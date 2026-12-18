<?php

namespace App\Http\Middleware;

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Dominios\Seguridad\Http\Recursos\RecursoEmpresaResumen;
use App\Dominios\Seguridad\Servicios\AccesoEmpresas;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Temporadas\ServicioTemporadas;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Props compartidas. `auth` y `contexto` son perezosas: se resuelven al renderizar, después
     * de que EstablecerContextoEmpresa (middleware de ruta) fijó la empresa activa.
     * Nunca se expone el id interno del usuario ni de la empresa (solo uuid).
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'ambiente' => app()->environment(),
            'auth' => fn () => $this->autenticacion($request),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // Decoración de temporada (docs/temporadas.md): {clave, nombre, desde, hasta, vista_previa} | null.
            'temporada' => fn () => app(ServicioTemporadas::class)->paraSolicitud($request),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function autenticacion(Request $request): array
    {
        $usuario = $request->user();

        if (! $usuario instanceof User) {
            return ['user' => null, 'usuario' => null, 'permisos' => [], 'empresa' => null, 'empresas' => []];
        }

        $acceso = app(AccesoEmpresas::class);
        $empresas = $acceso->empresas($usuario);
        $accesibles = array_values(array_map(intval(...), $empresas->modelKeys()));
        $empresaId = $this->empresaActiva($request, $accesibles);
        $activa = $empresaId === null ? null : $empresas->firstWhere('id', $empresaId);

        $datosUsuario = [
            'uuid' => $usuario->uuid,
            'name' => $usuario->name,
            'email' => $usuario->email,
            'email_verified_at' => $usuario->email_verified_at,
            'es_superadministrador' => $usuario->esSuperadministrador(),
        ];

        return [
            // `user` se conserva para las páginas de ajustes del kit base.
            'user' => $datosUsuario,
            'usuario' => $datosUsuario,
            'permisos' => $empresaId === null ? [] : app(AutorizadorCoreLana::class)->permisosEfectivos($usuario, $empresaId),
            'empresa' => $activa === null ? null : (new RecursoEmpresaResumen($activa))->resolve(),
            'empresas' => RecursoEmpresaResumen::collection($empresas)->resolve(),
        ];
    }

    /**
     * @param  list<int>  $accesibles
     */
    private function empresaActiva(Request $request, array $accesibles): ?int
    {
        $contexto = app(ContextoEmpresa::class);

        if ($contexto->tiene() && in_array($contexto->id(), $accesibles, true)) {
            return $contexto->id();
        }

        $enSesion = $request->hasSession() ? $request->session()->get(EstablecerContextoEmpresa::CLAVE_SESION) : null;

        if (is_numeric($enSesion) && in_array((int) $enSesion, $accesibles, true)) {
            return (int) $enSesion;
        }

        return $accesibles[0] ?? null;
    }
}
