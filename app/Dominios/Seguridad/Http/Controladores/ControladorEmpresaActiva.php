<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Dominios\Seguridad\Servicios\AccesoEmpresas;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Selector de empresa activa (web, sesión). POST /empresa-activa {empresa: uuid}
 */
final class ControladorEmpresaActiva
{
    public function __construct(
        private readonly AccesoEmpresas $acceso,
        private readonly Auditoria $auditoria,
        private readonly ContextoEmpresa $contexto,
    ) {}

    public function cambiar(Request $request): RedirectResponse
    {
        $datos = $request->validate(['empresa' => ['required', 'uuid']]);
        /** @var User $usuario */
        $usuario = $request->user();

        $empresa = $this->acceso->empresas($usuario)->firstWhere('uuid', $datos['empresa']);

        if (! $empresa instanceof Empresa) {
            throw new ExcepcionApi(403, 'empresa_no_autorizada', 'No tiene acceso a la empresa indicada.');
        }

        $request->session()->put(EstablecerContextoEmpresa::CLAVE_SESION, $empresa->id);
        $request->session()->regenerate();

        $this->contexto->ejecutarEn($empresa->id, fn () => $this->auditoria->registrar('seguridad.empresa_activa.cambiada', $empresa, null, null, [
            'superadministrador' => $usuario->esSuperadministrador() && ! $this->acceso->puedeEntrarSinPrivilegio($usuario, $empresa->id),
        ]));

        return back();
    }
}
