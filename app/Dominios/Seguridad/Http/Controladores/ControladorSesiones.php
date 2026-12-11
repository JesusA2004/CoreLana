<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Dominios\Seguridad\Datos\SesionAcceso;
use App\Dominios\Seguridad\Enums\TipoSesion;
use App\Dominios\Seguridad\Servicios\ServicioSesiones;
use App\Dominios\Seguridad\Servicios\ServicioTitulares;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Módulo de sesiones (API y web). Vista unificada de sesiones web + app.
 *
 *  - Propias (seguridad.sesion.*_propias): listar, cerrar una, cerrar todas (excepto la actual
 *    opcional), eliminar registros cerrados.
 *  - De otro usuario (seguridad.sesion.*_todas, en el ámbito del titular y solo sesiones web o de
 *    la empresa en contexto).
 */
final class ControladorSesiones
{
    public function __construct(
        private readonly ServicioSesiones $sesiones,
        private readonly ServicioTitulares $titulares,
        private readonly Autorizador $autorizador,
        private readonly ContextoEmpresa $contexto,
    ) {}

    // ---------------------------------------------------------------- propias

    public function listarPropias(Request $request): JsonResponse
    {
        $actor = self::usuario($request);
        $this->autorizador->verificar($actor, 'seguridad.sesion.ver_propias');

        return $this->listado($request, $actor, null, $this->autorizador->puede($actor, 'seguridad.sesion.ver_todas'));
    }

    public function cerrarPropia(Request $request, string $sesion): JsonResponse
    {
        $actor = self::usuario($request);
        $this->autorizador->verificar($actor, 'seguridad.sesion.cerrar_propias');

        $tipo = $this->sesiones->cerrar($actor, $sesion, $actor, null);
        $this->salirSiEsActual($request, $tipo === TipoSesion::Web ? [$sesion] : []);

        return new JsonResponse(null, 204);
    }

    public function cerrarTodasPropias(Request $request): JsonResponse
    {
        $actor = self::usuario($request);
        $this->autorizador->verificar($actor, 'seguridad.sesion.cerrar_propias');
        $exceptoActual = $request->validate(['excepto_actual' => ['sometimes', 'boolean']])['excepto_actual'] ?? true;
        $actual = $this->sesiones->uuidActual($request);

        $cerradas = $this->sesiones->cerrarTodas($actor, $actor, null, $exceptoActual ? $actual : null);

        if (! $exceptoActual && $actual !== null) {
            $this->salirSiEsActual($request, [$actual]);
        }

        return new JsonResponse(['data' => ['sesiones_cerradas' => $cerradas]]);
    }

    public function eliminarPropia(Request $request, string $sesion): JsonResponse
    {
        $actor = self::usuario($request);
        $this->autorizador->verificar($actor, 'seguridad.sesion.eliminar_propias');
        $this->sesiones->eliminar($actor, $sesion, $actor, null);

        return new JsonResponse(null, 204);
    }

    public function eliminarCerradasPropias(Request $request): JsonResponse
    {
        $actor = self::usuario($request);
        $this->autorizador->verificar($actor, 'seguridad.sesion.eliminar_propias');

        return new JsonResponse(['data' => ['registros_eliminados' => $this->sesiones->eliminarCerradas($actor, $actor, null)]]);
    }

    // ---------------------------------------------------------------- de otro usuario

    public function listarUsuario(Request $request, string $usuario): JsonResponse
    {
        [$actor, $titular] = $this->titular($request, $usuario, 'seguridad.sesion.ver_todas');

        return $this->listado($request, $titular, $this->contexto->idRequerido(), true, $actor->id === $titular->id);
    }

    public function cerrarUsuario(Request $request, string $usuario, string $sesion): JsonResponse
    {
        [$actor, $titular] = $this->titular($request, $usuario, 'seguridad.sesion.cerrar_todas');
        $tipo = $this->sesiones->cerrar($titular, $sesion, $actor, $this->contexto->idRequerido());

        if ($actor->id === $titular->id) {
            $this->salirSiEsActual($request, $tipo === TipoSesion::Web ? [$sesion] : []);
        }

        return new JsonResponse(null, 204);
    }

    public function cerrarTodasUsuario(Request $request, string $usuario): JsonResponse
    {
        [$actor, $titular] = $this->titular($request, $usuario, 'seguridad.sesion.cerrar_todas');
        $excepto = $actor->id === $titular->id ? $this->sesiones->uuidActual($request) : null;

        return new JsonResponse(['data' => ['sesiones_cerradas' => $this->sesiones->cerrarTodas($titular, $actor, $this->contexto->idRequerido(), $excepto)]]);
    }

    public function eliminarUsuario(Request $request, string $usuario, string $sesion): JsonResponse
    {
        [$actor, $titular] = $this->titular($request, $usuario, 'seguridad.sesion.eliminar_todas');
        $this->sesiones->eliminar($titular, $sesion, $actor, $this->contexto->idRequerido());

        return new JsonResponse(null, 204);
    }

    public function eliminarCerradasUsuario(Request $request, string $usuario): JsonResponse
    {
        [$actor, $titular] = $this->titular($request, $usuario, 'seguridad.sesion.eliminar_todas');

        return new JsonResponse(['data' => ['registros_eliminados' => $this->sesiones->eliminarCerradas($titular, $actor, $this->contexto->idRequerido())]]);
    }

    // ---------------------------------------------------------------- internos

    private function listado(Request $request, User $titular, ?int $empresaId, bool $ipCompleta, bool $marcarActual = true): JsonResponse
    {
        $filtros = $request->validate([
            'estado' => ['sometimes', 'nullable', Rule::in(['activas', 'cerradas', 'activa', 'cerrada', 'revocada', 'expirada'])],
            'por_pagina' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'cursor' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $pagina = $this->sesiones->listar($titular, [
            'empresa_id' => $empresaId,
            'estado' => $filtros['estado'] ?? null,
            'por_pagina' => (int) ($filtros['por_pagina'] ?? 25),
            'actual' => $marcarActual ? $this->sesiones->uuidActual($request) : null,
            'ip_completa' => $ipCompleta,
        ]);

        return new JsonResponse([
            'data' => array_map(static fn (SesionAcceso $s) => $s->aArreglo(), $pagina['datos']),
            'meta' => [
                'por_pagina' => $pagina['por_pagina'],
                'siguiente_cursor' => $pagina['siguiente_cursor'],
                'anterior_cursor' => $pagina['anterior_cursor'],
            ],
        ]);
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function titular(Request $request, string $uuid, string $permiso): array
    {
        $actor = self::usuario($request);
        $titular = $this->titulares->resolver($uuid);
        $this->titulares->verificar($actor, $titular, $permiso);

        return [$actor, $titular];
    }

    /**
     * Si entre las sesiones web cerradas está la de esta misma solicitud, se cierra también aquí
     * (si no, el middleware de sesión la volvería a guardar al terminar la respuesta).
     *
     * @param  list<string>  $uuidsWeb
     */
    private function salirSiEsActual(Request $request, array $uuidsWeb): void
    {
        $actual = $this->sesiones->uuidActual($request);

        if ($actual === null || ! in_array($actual, $uuidsWeb, true) || ! $request->hasSession()) {
            return;
        }

        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();
    }

    private static function usuario(Request $request): User
    {
        /** @var User $usuario */
        $usuario = $request->user();

        return $usuario;
    }
}
