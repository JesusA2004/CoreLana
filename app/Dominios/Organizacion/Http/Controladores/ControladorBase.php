<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Controladores;

use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Utilidades comunes: usuario autenticado, autorización con ámbito y búsqueda por uuid
 * (siempre bajo el AlcanceEmpresa: un uuid de otra empresa responde 404).
 */
abstract class ControladorBase
{
    public function __construct(
        protected readonly AutorizadorCoreLana $autorizador,
        protected readonly ContextoEmpresa $contexto,
    ) {}

    protected function usuario(Request $request): User
    {
        $usuario = $request->user();
        abort_unless($usuario instanceof User, 401);

        return $usuario;
    }

    protected function autorizar(Request $request, string $permiso, ?AmbitoOperacion $ambito = null): void
    {
        $this->autorizador->verificar($this->usuario($request), $permiso, $ambito);
    }

    protected function alcance(Request $request, string $permiso): AlcanceUsuario
    {
        $this->autorizar($request, $permiso);

        return $this->autorizador->alcance($this->usuario($request), $permiso, $this->contexto->idRequerido());
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $clase
     * @param  list<string>  $con
     * @return T
     */
    protected function buscar(string $clase, string $uuid, array $con = []): Model
    {
        /** @var T $modelo */
        $modelo = $clase::query()->with($con)->where('uuid', $uuid)->firstOrFail();

        return $modelo;
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $clase
     * @return T|null
     */
    protected function buscarOpcional(string $clase, mixed $uuid): ?Model
    {
        if (! is_string($uuid) || $uuid === '') {
            return null;
        }

        /** @var T $modelo */
        $modelo = $clase::query()->where('uuid', $uuid)->firstOrFail();

        return $modelo;
    }

    protected function idUsuario(mixed $uuid): ?int
    {
        if (! is_string($uuid) || $uuid === '') {
            return null;
        }

        return (int) User::query()->where('uuid', $uuid)->valueOrFail('id');
    }

    /**
     * Ejecuta una acción convirtiendo errores de dominio (InvalidArgumentException) en 422.
     *
     * @template R
     *
     * @param  \Closure(): R  $accion
     * @return R
     */
    protected function ejecutar(\Closure $accion): mixed
    {
        try {
            return $accion();
        } catch (\InvalidArgumentException $e) {
            throw new ExcepcionApi(422, 'datos_invalidos', $e->getMessage());
        }
    }

    protected function porPagina(Request $request): int
    {
        return max(1, min(100, $request->integer('por_pagina', 25)));
    }
}
