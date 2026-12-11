<?php

namespace App\Dominios\Personas\Http\Controladores;

use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Autorización de backend vía el contrato App\Nucleo\Seguridad\Autorizador (dominio Seguridad).
 */
trait AutorizaPersonas
{
    protected function usuario(Request $request): User
    {
        /** @var User $usuario */
        $usuario = $request->user();

        return $usuario;
    }

    protected function autorizar(Request $request, string $permiso, ?int $sucursalId = null): void
    {
        $empresaId = app(ContextoEmpresa::class)->idRequerido();
        app(Autorizador::class)->verificar(
            $this->usuario($request),
            $permiso,
            new AmbitoOperacion($empresaId, sucursalId: $sucursalId),
        );
    }

    /**
     * Decide si la respuesta lleva PII sin enmascarar. Si es así, se audita la consulta.
     */
    protected function resolverSensibles(Request $request, ?Model $recurso = null): bool
    {
        $ver = app(Autorizador::class)->puede(
            $this->usuario($request),
            'personas.persona.ver_datos_sensibles',
            AmbitoOperacion::empresa(app(ContextoEmpresa::class)->idRequerido()),
        );
        $request->attributes->set('personas.ver_sensibles', $ver);

        if ($ver && $recurso !== null) {
            DB::transaction(fn () => app(Auditoria::class)->registrar('personas.datos_sensibles.consultados', $recurso));
        }

        return $ver;
    }
}
