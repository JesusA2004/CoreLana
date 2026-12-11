<?php

namespace App\Nucleo\Auditoria;

use App\Nucleo\Observabilidad\Correlacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Bitácora de auditoría inmutable (tabla particionada bitacoras_auditoria).
 *
 * Se escribe en la MISMA transacción que la operación auditada: si la operación
 * revierte, su rastro de auditoría también (no hay eventos fantasma) y si se
 * confirma, el rastro existe obligatoriamente.
 *
 * Nunca registrar secretos, tokens, contraseñas, documentos ni datos personales
 * completos: las claves sensibles se enmascaran automáticamente.
 */
final class Auditoria
{
    /** @var list<string> */
    private const CLAVES_SENSIBLES = [
        'password', 'contrasena', 'token', 'secret', 'secreto', 'api_key', 'clave_api',
        'two_factor_secret', 'two_factor_recovery_codes', 'remember_token',
        'curp', 'rfc', 'numero_identificacion', 'clabe', 'numero_cuenta', 'numero_tarjeta', 'cvv',
    ];

    public function __construct(private readonly ContextoEmpresa $contexto) {}

    /**
     * @param  array<string, mixed>|null  $antes
     * @param  array<string, mixed>|null  $despues
     * @param  array<string, mixed>|null  $metadatos
     */
    public function registrar(string $accion, ?Model $recurso = null, ?array $antes = null, ?array $despues = null, ?array $metadatos = null): void
    {
        $solicitud = app()->runningInConsole() ? null : request();

        DB::insert(
            'INSERT INTO bitacoras_auditoria
                (empresa_id, usuario_id, accion, recurso_tipo, recurso_id, recurso_uuid, valores_antes, valores_despues, metadatos, ip, agente_usuario, id_correlacion)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?::jsonb, ?::inet, ?, ?)',
            [
                $this->contexto->id(),
                Auth::id(),
                $accion,
                $recurso?->getMorphClass(),
                $recurso?->getKey(),
                $recurso?->getAttribute('uuid'),
                self::json($antes),
                self::json($despues),
                self::json($metadatos),
                $solicitud?->ip(),
                $solicitud !== null ? mb_substr((string) $solicitud->userAgent(), 0, 400) : null,
                Correlacion::id(),
            ]
        );
    }

    /**
     * @param  array<string, mixed>|null  $datos
     */
    private static function json(?array $datos): ?string
    {
        if ($datos === null) {
            return null;
        }

        return json_encode(self::enmascarar($datos), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<mixed>  $datos
     * @return array<mixed>
     */
    public static function enmascarar(array $datos): array
    {
        foreach ($datos as $clave => $valor) {
            if (is_array($valor)) {
                $datos[$clave] = self::enmascarar($valor);

                continue;
            }

            if (is_string($clave) && in_array(strtolower($clave), self::CLAVES_SENSIBLES, true) && $valor !== null) {
                $texto = (string) $valor;
                $datos[$clave] = strlen($texto) > 4 ? str_repeat('*', strlen($texto) - 4).substr($texto, -4) : '****';
            }
        }

        return $datos;
    }
}
