<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Servicios;

use App\Dominios\Organizacion\Enums\TipoConfiguracion;
use App\Nucleo\Auditoria\Auditoria;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Configuraciones tipadas por empresa (tabla configuraciones).
 *
 * Lee por empresa explícita (no depende del contexto) para poder usarse en
 * autenticación antes de fijar la empresa. Los decimales se guardan como cadena.
 */
final class ServicioConfiguracion
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function obtener(int $empresaId, string $clave, mixed $defecto = null): mixed
    {
        $fila = DB::table('configuraciones')
            ->where('empresa_id', $empresaId)
            ->where('clave', $clave)
            ->first(['tipo', 'valor']);

        if ($fila === null) {
            return $defecto;
        }

        $valor = json_decode((string) $fila->valor, true, 512, JSON_THROW_ON_ERROR);

        return match (TipoConfiguracion::from((string) $fila->tipo)) {
            TipoConfiguracion::Entero => (int) $valor,
            TipoConfiguracion::Booleano => (bool) $valor,
            TipoConfiguracion::Decimal => BigDecimal::of((string) $valor),
            default => $valor,
        };
    }

    public function entero(int $empresaId, string $clave, int $defecto): int
    {
        $valor = $this->obtener($empresaId, $clave);

        return is_int($valor) ? $valor : $defecto;
    }

    public function booleano(int $empresaId, string $clave, bool $defecto): bool
    {
        $valor = $this->obtener($empresaId, $clave);

        return is_bool($valor) ? $valor : $defecto;
    }

    public function establecer(int $empresaId, string $clave, TipoConfiguracion $tipo, mixed $valor, ?int $usuarioId = null, ?string $descripcion = null): void
    {
        if (! preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/', $clave)) {
            throw new InvalidArgumentException("Clave de configuración inválida: {$clave}");
        }

        $normalizado = $this->normalizar($tipo, $valor);

        DB::transaction(function () use ($empresaId, $clave, $tipo, $normalizado, $usuarioId, $descripcion): void {
            $anterior = DB::table('configuraciones')->where('empresa_id', $empresaId)->where('clave', $clave)->lockForUpdate()->value('valor');

            DB::table('configuraciones')->upsert([[
                'empresa_id' => $empresaId,
                'clave' => $clave,
                'tipo' => $tipo->value,
                'valor' => json_encode($normalizado, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'descripcion' => $descripcion,
                'actualizado_por' => $usuarioId,
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['empresa_id', 'clave'], ['tipo', 'valor', 'descripcion', 'actualizado_por', 'updated_at']);

            $this->auditoria->registrar('organizacion.configuracion.editada', null,
                ['clave' => $clave, 'valor' => $anterior === null ? null : json_decode((string) $anterior, true)],
                ['clave' => $clave, 'valor' => $normalizado],
                ['empresa_id' => $empresaId],
            );
        });
    }

    private function normalizar(TipoConfiguracion $tipo, mixed $valor): mixed
    {
        $valido = match ($tipo) {
            TipoConfiguracion::Texto => is_string($valor),
            TipoConfiguracion::Entero => is_int($valor),
            TipoConfiguracion::Booleano => is_bool($valor),
            TipoConfiguracion::Lista => is_array($valor) && array_is_list($valor),
            TipoConfiguracion::Objeto => is_array($valor) && ($valor === [] || ! array_is_list($valor)),
            TipoConfiguracion::Decimal => $valor instanceof BigDecimal || is_string($valor) || is_int($valor),
        };

        if (! $valido) {
            throw new InvalidArgumentException("El valor no corresponde al tipo {$tipo->value}.");
        }

        if ($tipo === TipoConfiguracion::Decimal) {
            try {
                return (string) BigDecimal::of($valor instanceof BigDecimal ? (string) $valor : (string) $valor);
            } catch (MathException) {
                throw new InvalidArgumentException('Valor decimal inválido.');
            }
        }

        return $valor;
    }
}
