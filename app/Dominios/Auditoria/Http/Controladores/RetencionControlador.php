<?php

declare(strict_types=1);

namespace App\Dominios\Auditoria\Http\Controladores;

use App\Dominios\Auditoria\Permisos;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Models\User;
use App\Nucleo\Auditoria\ArchivadorAuditoria;
use App\Nucleo\Auditoria\ParticionesAuditoria;
use App\Nucleo\Retencion\EjecutorRetencion;
use App\Nucleo\Retencion\PoliticaRetencion;
use App\Nucleo\Retencion\ResultadoRetencion;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/**
 * Retención de datos de plataforma (docs/retencion-datos.md). Solo superadministrador con el
 * permiso plataforma.retencion.*: las políticas son globales (no por empresa).
 *
 *  GET  /api/v1/auditoria/retencion/registros   ejecuciones (registros_retencion), cursor por id
 *  GET  /api/v1/auditoria/retencion/politicas   políticas configuradas + tablas particionadas
 *  POST /api/v1/auditoria/retencion/simular     simulación (no borra; deja registro modo=simulacion)
 *
 * La ejecución real solo existe por consola/programador: corelana:retencion:ejecutar --ejecutar.
 */
final class RetencionControlador
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ContextoEmpresa $contexto,
    ) {}

    public function registros(Request $request): JsonResponse
    {
        $this->autorizar($request, Permisos::RETENCION_VER);
        $datos = $request->validate([
            'tabla' => ['nullable', 'string', 'max:120'],
            'por_pagina' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $pagina = DB::table('registros_retencion as r')
            ->leftJoin('users as u', 'u.id', '=', 'r.ejecutado_por')
            ->when($datos['tabla'] ?? null, fn ($q, $v) => $q->where('r.tabla', $v))
            ->select(['r.*', 'u.uuid as usuario_uuid'])
            ->orderByDesc('r.id')
            ->cursorPaginate((int) ($datos['por_pagina'] ?? 25));

        return response()->json([
            'data' => collect($pagina->items())->map(fn (stdClass $r) => [
                'uuid' => $r->uuid,
                'tabla' => $r->tabla,
                'politica' => $r->politica,
                'accion' => $r->accion,
                'modo' => $r->modo,
                'resultado' => $r->resultado,
                'filas_candidatas' => (int) $r->filas_candidatas,
                'filas_eliminadas' => (int) $r->filas_eliminadas,
                'filas_archivadas' => (int) $r->filas_archivadas,
                'lotes' => (int) $r->lotes,
                'desde' => $r->desde,
                'hasta' => $r->hasta,
                'duracion_ms' => (int) $r->duracion_ms,
                'archivo' => $r->archivo,
                'hash_sha256' => $r->hash_sha256,
                'error' => $r->error,
                'ejecutado_por' => $r->usuario_uuid,
                'ejecutado_en' => $r->ejecutado_en,
            ])->all(),
            'meta' => ['siguiente' => $pagina->nextCursor()?->encode()],
        ]);
    }

    public function politicas(Request $request, EjecutorRetencion $ejecutor, ParticionesAuditoria $particiones): JsonResponse
    {
        $this->autorizar($request, Permisos::RETENCION_VER);

        $auditoria = $particiones->listar();

        return response()->json(['data' => [
            'politicas' => array_values(array_map(fn (PoliticaRetencion $p) => [
                'nombre' => $p->nombre,
                'tabla' => $p->tabla,
                'columna' => $p->columna,
                'dias' => $p->dias,
                'condicion' => $p->condicion,
                'descripcion' => $p->descripcion,
                'activa' => $p->activa,
            ], $ejecutor->politicas())),
            'particionadas' => [
                [
                    'tabla' => ParticionesAuditoria::TABLA,
                    'estrategia' => 'archivo + DETACH/DROP (corelana:auditoria:archivar)',
                    'meses_en_linea' => (int) config('retencion.auditoria.meses_en_linea', 24),
                    'particiones' => count($auditoria),
                    'mas_antigua' => $auditoria[0]['nombre'] ?? null,
                ],
                $this->estadoRastreo(),
            ],
        ]]);
    }

    public function simular(Request $request, EjecutorRetencion $ejecutor, ArchivadorAuditoria $archivador): JsonResponse
    {
        $usuario = $this->autorizar($request, Permisos::RETENCION_SIMULAR);
        $datos = $request->validate(['tabla' => ['nullable', 'string', 'max:120']]);
        $tabla = $datos['tabla'] ?? null;

        try {
            $resultados = $tabla === ParticionesAuditoria::TABLA
                ? []
                : array_map(fn (ResultadoRetencion $r) => $r->aArreglo(), $ejecutor->ejecutarTodas($tabla, false, $usuario->id));
        } catch (InvalidArgumentException $e) {
            throw new ExcepcionApi(422, 'politica_desconocida', $e->getMessage());
        }

        $auditoria = $tabla === null || $tabla === ParticionesAuditoria::TABLA
            ? $archivador->ejecutar(false, null, null, $usuario->id)
            : [];

        return response()->json(['data' => ['politicas' => $resultados, 'auditoria' => $auditoria]]);
    }

    /**
     * Rutas administra su propia retención de puntos_rastreo (corelana:rutas:particiones --depurar);
     * aquí solo se informa su estado.
     *
     * @return array<string, mixed>
     */
    private function estadoRastreo(): array
    {
        $filas = DB::select(
            "SELECT c.relname AS nombre FROM pg_inherits i
               JOIN pg_class c ON c.oid = i.inhrelid JOIN pg_class p ON p.oid = i.inhparent
              WHERE p.relname = 'puntos_rastreo' AND c.relname ~ '^puntos_rastreo_[0-9]{4}_[0-9]{2}$' ORDER BY c.relname"
        );

        return [
            'tabla' => 'puntos_rastreo',
            'estrategia' => 'DROP de particiones (corelana:rutas:particiones --depurar, dominio Rutas)',
            'particiones' => count($filas),
            'mas_antigua' => $filas[0]->nombre ?? null,
        ];
    }

    private function autorizar(Request $request, string $permiso): User
    {
        $usuario = $request->user();
        if (! $usuario instanceof User) {
            throw new ExcepcionApi(401, 'no_autenticado', 'Se requiere autenticación.');
        }
        if (! $usuario->esSuperadministrador()) {
            throw new ExcepcionApi(403, 'solo_plataforma', 'La retención de datos es una función de plataforma (superadministrador).');
        }
        $this->autorizador->verificar($usuario, $permiso, AmbitoOperacion::empresa($this->contexto->idRequerido()));

        return $usuario;
    }
}
