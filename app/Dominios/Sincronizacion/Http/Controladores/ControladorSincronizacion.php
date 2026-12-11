<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Base de la API de Sincronización: usuario, dispositivo del token y autorización con el Autorizador.
 */
abstract class ControladorSincronizacion
{
    public function __construct(
        protected readonly AutorizadorCoreLana $autorizador,
        protected readonly ContextoEmpresa $contexto,
    ) {}

    protected function usuario(Request $request): User
    {
        $usuario = $request->user();
        if (! $usuario instanceof User) {
            throw new HttpException(401, 'No autenticado.');
        }

        return $usuario;
    }

    protected function autorizar(Request $request, string $permiso, ?AmbitoOperacion $ambito = null): User
    {
        $usuario = $this->usuario($request);
        $this->autorizador->verificar($usuario, $permiso, $ambito);

        return $usuario;
    }

    protected function alcance(Request $request, string $permiso): AlcanceUsuario
    {
        $usuario = $this->autorizar($request, $permiso);

        return $this->autorizador->alcance($usuario, $permiso, $this->contexto->idRequerido());
    }

    /**
     * Dispositivo del token (ExigirTokenDispositivo garantiza que existe y EstablecerContextoEmpresa que está
     * autorizado y asignado al usuario).
     */
    protected function dispositivo(Request $request): Dispositivo
    {
        $token = $this->usuario($request)->currentAccessToken();
        $id = $token instanceof PersonalAccessToken ? $token->getAttribute('dispositivo_id') : null;

        if ($id === null) {
            throw new HttpException(403, 'Token sin dispositivo.');
        }

        return Dispositivo::query()->findOrFail((int) $id);
    }

    protected function claveIdempotencia(Request $request): string
    {
        $clave = (string) $request->header('Idempotency-Key', '');
        if (trim($clave) === '') {
            throw new HttpException(428, 'La cabecera Idempotency-Key es obligatoria en esta operación.');
        }

        return $clave;
    }

    protected function porPagina(Request $request): int
    {
        return max(1, min(100, $request->integer('por_pagina', 25)));
    }
}
