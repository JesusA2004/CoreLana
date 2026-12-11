<?php

namespace App\Nucleo\Idempotencia;

use App\Nucleo\Tenancy\ContextoEmpresa;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Ejecución idempotente de operaciones financieras.
 *
 * Protocolo (una sola transacción PostgreSQL):
 *   1. INSERT de la clave con ON CONFLICT DO NOTHING.
 *      - Si otra transacción con la misma clave está en curso, PostgreSQL bloquea
 *        este INSERT hasta que aquella confirme o revierta (índice único).
 *   2a. Si se insertó: se ejecuta la operación DENTRO de la misma transacción y se
 *       guarda su respuesta. Clave y efectos se confirman juntos (atómico):
 *       si la operación falla, la clave desaparece y el cliente puede reintentar.
 *   2b. Si ya existía: se compara el hash del contenido. Igual => se devuelve la
 *       respuesta original sin re-ejecutar. Distinto => ConflictoIdempotencia.
 *
 * No depende de Redis ni de locks de aplicación: la garantía la da la base de datos.
 */
final class Idempotencia
{
    public function __construct(private readonly ContextoEmpresa $contexto) {}

    /**
     * @param  array<string, mixed>  $contenido  Contenido canónico de la solicitud (para detectar reutilización indebida de la clave)
     * @param  Closure(): ResultadoOperacion  $operacion
     */
    public function ejecutar(string $alcance, string $clave, array $contenido, Closure $operacion, ?int $usuarioId = null, int $horasVigencia = 72): ResultadoIdempotente
    {
        $clave = trim($clave);
        if ($clave === '' || strlen($clave) > 200) {
            throw new ConflictoIdempotencia('La clave de idempotencia es obligatoria y debe tener como máximo 200 caracteres.');
        }

        $hash = self::hash($contenido);
        $empresaId = $this->contexto->id();

        return DB::transaction(function () use ($alcance, $clave, $hash, $empresaId, $operacion, $usuarioId, $horasVigencia) {
            $ahora = Carbon::now();

            $insertada = DB::selectOne(
                'INSERT INTO claves_idempotencia (empresa_id, alcance, clave, hash_solicitud, usuario_id, estado, expira_en, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (empresa_id, alcance, clave) DO NOTHING
                 RETURNING id',
                [$empresaId, $alcance, $clave, $hash, $usuarioId, 'en_proceso', $ahora->copy()->addHours($horasVigencia), $ahora, $ahora]
            );

            if ($insertada === null) {
                $existente = DB::selectOne(
                    'SELECT hash_solicitud, estado, respuesta, recurso_tipo, recurso_id
                       FROM claves_idempotencia
                      WHERE empresa_id IS NOT DISTINCT FROM ? AND alcance = ? AND clave = ?',
                    [$empresaId, $alcance, $clave]
                );

                if ($existente === null || $existente->hash_solicitud !== $hash) {
                    throw new ConflictoIdempotencia('La clave de idempotencia ya fue usada con un contenido distinto.');
                }

                /** @var array<string, mixed> $respuesta */
                $respuesta = json_decode((string) $existente->respuesta, true) ?? [];

                return new ResultadoIdempotente(
                    respuesta: $respuesta,
                    repetida: true,
                    recursoTipo: $existente->recurso_tipo,
                    recursoId: $existente->recurso_id !== null ? (int) $existente->recurso_id : null,
                );
            }

            $resultado = $operacion();

            DB::update(
                'UPDATE claves_idempotencia
                    SET estado = ?, respuesta = ?::jsonb, recurso_tipo = ?, recurso_id = ?, updated_at = ?
                  WHERE id = ?',
                ['completada', json_encode($resultado->respuesta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $resultado->recursoTipo, $resultado->recursoId, Carbon::now(), $insertada->id]
            );

            return new ResultadoIdempotente(
                respuesta: $resultado->respuesta,
                repetida: false,
                recursoTipo: $resultado->recursoTipo,
                recursoId: $resultado->recursoId,
            );
        });
    }

    /**
     * Hash canónico (claves ordenadas recursivamente) del contenido de la solicitud.
     *
     * @param  array<mixed>  $contenido
     */
    public static function hash(array $contenido): string
    {
        return hash('sha256', json_encode(self::ordenar($contenido), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param  array<mixed>  $datos
     * @return array<mixed>
     */
    private static function ordenar(array $datos): array
    {
        foreach ($datos as $k => $v) {
            if (is_array($v)) {
                $datos[$k] = self::ordenar($v);
            }
        }

        if (! array_is_list($datos)) {
            ksort($datos);
        }

        return $datos;
    }
}
