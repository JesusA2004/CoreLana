<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sesiones (tokens) PROPIAS del usuario autenticado: listar y revocar.
 */
final class ControladorSesiones
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function listar(Request $request): JsonResponse
    {
        /** @var User $usuario */
        $usuario = $request->user();
        $actual = $usuario->currentAccessToken();
        $actualId = $actual instanceof PersonalAccessToken ? $actual->getKey() : null;

        $filas = DB::table('personal_access_tokens as t')
            ->leftJoin('dispositivos as d', 'd.id', '=', 't.dispositivo_id')
            ->leftJoin('empresas as e', 'e.id', '=', 't.empresa_id')
            ->where('t.tokenable_type', $usuario->getMorphClass())
            ->where('t.tokenable_id', $usuario->id)
            ->whereNotNull('t.uuid')
            ->orderByDesc('t.id')
            ->get(['t.id', 't.uuid', 't.last_used_at', 't.expires_at', 't.created_at', 'd.uuid as dispositivo_uuid', 'd.nombre as dispositivo_nombre',
                'd.plataforma', 'e.uuid as empresa_uuid', 'e.nombre_comercial as empresa_nombre']);

        return new JsonResponse(['data' => $filas->map(fn ($f) => [
            'uuid' => $f->uuid,
            'actual' => $f->id === $actualId,
            'creada_en' => self::fecha($f->created_at),
            'ultimo_uso_en' => self::fecha($f->last_used_at),
            'expira_en' => self::fecha($f->expires_at),
            'dispositivo' => $f->dispositivo_uuid === null ? null : ['uuid' => $f->dispositivo_uuid, 'nombre' => $f->dispositivo_nombre, 'plataforma' => $f->plataforma],
            'empresa' => $f->empresa_uuid === null ? null : ['uuid' => $f->empresa_uuid, 'nombre' => $f->empresa_nombre],
        ])->values()]);
    }

    public function revocar(Request $request, string $sesion): JsonResponse
    {
        /** @var User $usuario */
        $usuario = $request->user();

        $eliminados = $usuario->tokensPersonales()->where('uuid', $sesion)->delete();

        abort_if($eliminados === 0, 404);

        $this->auditoria->registrar('seguridad.token.revocado', null, null, null, ['token_uuid' => $sesion, 'motivo' => 'revocado_por_usuario']);

        return new JsonResponse(null, 204);
    }

    private static function fecha(mixed $valor): ?string
    {
        return $valor === null ? null : now()->parse((string) $valor)->toIso8601String();
    }
}
