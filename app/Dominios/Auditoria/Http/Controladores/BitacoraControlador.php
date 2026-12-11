<?php

declare(strict_types=1);

namespace App\Dominios\Auditoria\Http\Controladores;

use App\Dominios\Auditoria\Permisos;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Models\User;
use App\Nucleo\Auditoria\CatalogoEntidadesAuditables;
use App\Nucleo\Auditoria\ConsultaBitacora;
use App\Nucleo\Auditoria\FiltrosBitacora;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * API de solo lectura de la bitácora de auditoría (docs/auditoria.md).
 *
 *  GET /api/v1/auditoria/bitacora                    búsqueda (desde/hasta obligatorios)
 *  GET /api/v1/auditoria/bitacora/{referencia}        detalle con antes/después y diferencias
 *  GET /api/v1/auditoria/entidades/{tipo}/{uuid}      historial de una entidad
 *
 * Siempre en la empresa del contexto; permisos auditoria.bitacora.*.
 */
final class BitacoraControlador
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ContextoEmpresa $contexto,
        private readonly ConsultaBitacora $consulta,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::BITACORA_VER);
        $datos = $request->validate([
            'desde' => ['required', 'date'],
            'hasta' => ['required', 'date'],
            'usuario' => ['nullable', 'uuid'],
            'accion' => ['nullable', 'string', 'max:120'],
            'entidad_tipo' => ['nullable', 'string', 'max:80', 'regex:/^[a-z0-9_]+$/'],
            'entidad_uuid' => ['nullable', 'uuid'],
            'ip' => ['nullable', 'string', 'max:50', 'regex:/^[0-9a-fA-F:.\/]+$/'],
            'correlacion' => ['nullable', 'string', 'max:64'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:1000'],
        ]);

        [$desde, $hasta] = $this->rango($datos['desde'], $datos['hasta']);
        $maximo = (int) config('corelana.auditoria.rango_maximo_dias', 93);
        if ($hasta->lessThanOrEqualTo($desde)) {
            throw new ExcepcionApi(422, 'rango_invalido', 'La fecha "hasta" debe ser posterior a "desde".');
        }
        if ($desde->diffInSeconds($hasta) > $maximo * 86400) {
            throw new ExcepcionApi(422, 'rango_excedido', "El rango de fechas no puede exceder {$maximo} días.", ['maximo_dias' => $maximo]);
        }
        if ($this->valorIp($datos['ip'] ?? null) === false) {
            throw new ExcepcionApi(422, 'ip_invalida', 'La IP o red indicada no es válida.');
        }

        $filtros = new FiltrosBitacora(
            empresaId: $this->contexto->idRequerido(),
            desde: $desde,
            hasta: $hasta,
            usuarioId: $this->usuarioId($datos['usuario'] ?? null),
            accionPrefijo: $datos['accion'] ?? null,
            recursoTipos: $this->tipos($datos['entidad_tipo'] ?? null),
            recursoUuid: $datos['entidad_uuid'] ?? null,
            ip: $datos['ip'] ?? null,
            correlacion: $datos['correlacion'] ?? null,
            porPagina: (int) ($datos['por_pagina'] ?? 50),
            cursor: $datos['cursor'] ?? null,
        );

        return $this->respuesta($filtros);
    }

    public function show(Request $request, string $referencia): JsonResponse
    {
        $this->autorizar($request, Permisos::BITACORA_VER_DETALLE);

        try {
            $detalle = $this->consulta->detalle($this->contexto->idRequerido(), $referencia);
        } catch (InvalidArgumentException) {
            $detalle = null;
        }

        if ($detalle === null) {
            throw new ExcepcionApi(404, 'no_encontrado', 'Registro de bitácora no encontrado.');
        }

        return response()->json(['data' => $detalle]);
    }

    public function entidad(Request $request, string $tipo, string $uuid): JsonResponse
    {
        $this->autorizar($request, Permisos::BITACORA_VER);
        $datos = $request->validate([
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
            'accion' => ['nullable', 'string', 'max:120'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:1000'],
        ]);

        if (! preg_match(self::UUID, $uuid) || ! preg_match('/^[a-z0-9_]+$/', $tipo)) {
            throw new ExcepcionApi(404, 'no_encontrado', 'Entidad no encontrada.');
        }
        $tipos = $this->tipos($tipo);

        $desde = isset($datos['desde']) ? $this->rango($datos['desde'], $datos['desde'])[0] : null;
        $hasta = isset($datos['hasta']) ? $this->rango($datos['hasta'], $datos['hasta'])[1] : null;

        return $this->respuesta(new FiltrosBitacora(
            empresaId: $this->contexto->idRequerido(),
            desde: $desde,
            hasta: $hasta,
            accionPrefijo: $datos['accion'] ?? null,
            recursoTipos: $tipos,
            recursoUuid: strtolower($uuid),
            porPagina: (int) ($datos['por_pagina'] ?? 50),
            cursor: $datos['cursor'] ?? null,
        ));
    }

    private function respuesta(FiltrosBitacora $filtros): JsonResponse
    {
        try {
            $pagina = $this->consulta->buscar($filtros);
        } catch (InvalidArgumentException $e) {
            throw new ExcepcionApi(422, 'cursor_invalido', $e->getMessage());
        }

        return response()->json([
            'data' => $pagina['filas'],
            'meta' => ['siguiente' => $pagina['siguiente'], 'por_pagina' => $filtros->porPagina],
        ]);
    }

    private function autorizar(Request $request, string $permiso): User
    {
        $usuario = $request->user();
        if (! $usuario instanceof User) {
            throw new ExcepcionApi(401, 'no_autenticado', 'Se requiere autenticación.');
        }
        $this->autorizador->verificar($usuario, $permiso, AmbitoOperacion::empresa($this->contexto->idRequerido()));

        return $usuario;
    }

    /**
     * Fechas sin hora se interpretan como días completos en la zona horaria de la empresa:
     * desde = inicio del día, hasta = inicio del día siguiente (rango semiabierto).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function rango(string $desde, string $hasta): array
    {
        $zona = (string) (DB::table('empresas')->where('id', $this->contexto->idRequerido())->value('zona_horaria') ?: 'UTC');
        $soloFecha = fn (string $v) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);

        $d = $soloFecha($desde) ? CarbonImmutable::parse($desde, $zona)->startOfDay() : CarbonImmutable::parse($desde, $zona);
        $h = $soloFecha($hasta) ? CarbonImmutable::parse($hasta, $zona)->startOfDay()->addDay() : CarbonImmutable::parse($hasta, $zona);

        return [$d, $h];
    }

    private function usuarioId(?string $uuid): ?int
    {
        if ($uuid === null) {
            return null;
        }
        // Usuario inexistente ⇒ id imposible: la búsqueda devuelve vacío sin revelar existencia.
        $id = DB::table('users')->where('uuid', $uuid)->value('id');

        return $id === null ? 0 : (int) $id;
    }

    /**
     * @return list<string>
     */
    private function tipos(?string $alias): array
    {
        if ($alias === null) {
            return [];
        }
        $clases = CatalogoEntidadesAuditables::clases($alias);
        if ($clases === []) {
            throw new ExcepcionApi(422, 'entidad_tipo_desconocido', "Tipo de entidad desconocido: {$alias}.");
        }

        return $clases;
    }

    private function valorIp(?string $ip): ?bool
    {
        if ($ip === null) {
            return null;
        }
        [$direccion, $mascara] = array_pad(explode('/', $ip, 2), 2, null);
        if (filter_var($direccion, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return $mascara === null || (ctype_digit($mascara) && (int) $mascara <= 128);
    }
}
