<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Procesadores;

use App\Dominios\Migracion\Modelos\FilaMigracion;
use App\Dominios\Migracion\Modelos\LoteMigracion;
use App\Dominios\Migracion\Servicios\ResolutorMapeos;
use App\Models\User;

/**
 * Reglas de una fuente de migración. Las implementaciones NO cambian el estado del lote (lo hace
 * ServicioLotesMigracion); solo validan filas, crean entidades y revierten.
 */
interface ProcesadorFuente
{
    /**
     * Normaliza y valida todas las filas del lote (estado, errores y advertencias por fila).
     * Nunca aborta por una fila mala.
     */
    public function validar(LoteMigracion $lote, ResolutorMapeos $mapeos): void;

    /** Tipos de registro de filas «principales» (las que se aplican una por una). */
    public function tipoPrincipal(): string;

    /**
     * Crea la(s) entidad(es) de una fila válida y la marca aplicada. Se llama dentro de una transacción
     * por fila; debe ser idempotente.
     */
    public function aplicarFila(LoteMigracion $lote, FilaMigracion $fila, User $usuario, ResolutorMapeos $mapeos): void;

    /**
     * Cierre del lote tras aplicar todas las filas (póliza, folios...). Dentro de una transacción.
     *
     * @return array<string, mixed> resumen
     */
    public function finalizar(LoteMigracion $lote, User $usuario): array;

    /**
     * Motivos que impiden revertir el lote (operaciones posteriores). Vacío = se puede revertir.
     *
     * @return list<string>
     */
    public function bloqueosReversion(LoteMigracion $lote): array;

    /** Revierte el lote completo (dentro de una transacción). */
    public function revertir(LoteMigracion $lote, User $usuario, string $motivo): void;
}
