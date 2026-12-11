<?php

namespace App\Nucleo\Folios;

use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Folios de negocio consecutivos por empresa/serie/ámbito.
 *
 * - Nunca MAX(id)+1.
 * - El incremento es un UPSERT atómico que bloquea la fila de la serie hasta el fin
 *   de la transacción de negocio: si la transacción revierte, el número se libera
 *   (folios sin huecos). Se exige transacción activa por eso mismo.
 * - Contención: las operaciones de la misma serie se serializan; usar `ambito`
 *   (p. ej. sucursal) para series de alto volumen. Ver docs/postgresql.md.
 */
final class Folios
{
    public function __construct(private readonly ContextoEmpresa $contexto) {}

    public function siguiente(string $serie, string $ambito = '', string $prefijo = '', int $relleno = 8): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Los folios deben generarse dentro de la transacción de negocio.');
        }

        $ahora = Carbon::now();
        $fila = DB::selectOne(
            'INSERT INTO secuencias_folios (empresa_id, serie, ambito, prefijo, relleno, ultimo_valor, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 1, ?, ?)
             ON CONFLICT (empresa_id, serie, ambito)
             DO UPDATE SET ultimo_valor = secuencias_folios.ultimo_valor + 1, updated_at = EXCLUDED.updated_at
             RETURNING ultimo_valor, prefijo, relleno',
            [$this->contexto->idRequerido(), $serie, $ambito, $prefijo, $relleno, $ahora, $ahora]
        );

        return $fila->prefijo.str_pad((string) $fila->ultimo_valor, (int) $fila->relleno, '0', STR_PAD_LEFT);
    }
}
