<?php

namespace App\Dominios\Productos\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\Request;

/**
 * Autorización de backend (contrato Autorizador del núcleo) y utilidades comunes de la API.
 */
trait AutorizaProductos
{
    protected function usuario(Request $request): User
    {
        /** @var User $usuario */
        $usuario = $request->user();

        return $usuario;
    }

    protected function autorizar(Request $request, string $permiso): void
    {
        app(Autorizador::class)->verificar(
            $this->usuario($request),
            $permiso,
            AmbitoOperacion::empresa(app(ContextoEmpresa::class)->idRequerido()),
        );
    }

    protected function porPagina(Request $request): int
    {
        return max(1, min(100, (int) $request->query('por_pagina', '25')));
    }

    /**
     * Resuelve uuid de sucursal a id dentro de la empresa en contexto (422 si no existe).
     */
    protected function idSucursal(?string $uuid, string $campo = 'sucursal'): ?int
    {
        if ($uuid === null) {
            return null;
        }
        $id = Sucursal::query()->where('uuid', $uuid)->value('id');
        if ($id === null) {
            throw ErrorConfiguracionProducto::validacion([$campo => ['La sucursal no existe en la empresa.']]);
        }

        return (int) $id;
    }
}
