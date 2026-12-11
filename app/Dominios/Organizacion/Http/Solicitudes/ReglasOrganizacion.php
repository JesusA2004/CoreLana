<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Http\Solicitudes;

use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * Reglas de validación ligadas a la empresa en contexto.
 */
final class ReglasOrganizacion
{
    public static function empresaId(): int
    {
        return app(ContextoEmpresa::class)->idRequerido();
    }

    /** uuid existente en una tabla de la MISMA empresa. */
    public static function existe(string $tabla): Exists
    {
        return (new Exists($tabla, 'uuid'))->where('empresa_id', self::empresaId());
    }

    /** Valor único por empresa (ignorando el registro actual por uuid). */
    public static function unico(string $tabla, string $columna, ?string $ignorarUuid = null): Unique
    {
        $regla = (new Unique($tabla, $columna))->where('empresa_id', self::empresaId());

        return $ignorarUuid === null ? $regla : $regla->ignore($ignorarUuid, 'uuid');
    }

    /** Usuario (por uuid) con acceso vigente a la empresa en contexto. */
    public static function usuarioDeEmpresa(): \Closure
    {
        return function (string $atributo, mixed $valor, \Closure $falla): void {
            $ok = is_string($valor) && DB::table('users as u')
                ->join('asignaciones_organizacionales as a', 'a.usuario_id', '=', 'u.id')
                ->where('u.uuid', $valor)->where('a.empresa_id', self::empresaId())->where('a.activa', true)
                ->exists();

            if (! $ok) {
                $falla('El usuario no pertenece a la empresa.');
            }
        };
    }

    /** @return list<mixed> */
    public static function decimal(): array
    {
        return ['nullable', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'];
    }
}
