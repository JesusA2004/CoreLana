<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Acciones;

use App\Dominios\Pagos\Enums\TipoMedioPago;
use App\Dominios\Pagos\Modelos\MedioPago;

/**
 * Catálogo base de medios de pago de la empresa en contexto (idempotente: no modifica los existentes).
 */
final class InstalarMediosPagoBase
{
    /** @var list<array{0: string, 1: string, 2: TipoMedioPago, 3: bool, 4: bool}> codigo, nombre, tipo, requiere_caja, requiere_referencia */
    public const BASE = [
        ['efectivo', 'Efectivo', TipoMedioPago::Efectivo, true, false],
        ['transferencia_spei', 'Transferencia SPEI', TipoMedioPago::TransferenciaSpei, false, true],
        ['deposito_referenciado', 'Depósito bancario referenciado', TipoMedioPago::DepositoReferenciado, false, false],
        ['tarjeta_terminal', 'Tarjeta (terminal externa)', TipoMedioPago::TarjetaTerminal, true, true],
        ['descuento_nomina', 'Descuento de nómina', TipoMedioPago::DescuentoNomina, false, false],
        ['corresponsal', 'Corresponsal (OXXO y tiendas)', TipoMedioPago::Corresponsal, false, true],
        ['app', 'Pago en app', TipoMedioPago::App, false, true],
    ];

    /** @return int medios creados */
    public function ejecutar(?int $usuarioId = null): int
    {
        $creados = 0;
        foreach (self::BASE as [$codigo, $nombre, $tipo, $caja, $referencia]) {
            $medio = MedioPago::query()->firstOrCreate(['codigo' => $codigo], [
                'nombre' => $nombre, 'tipo' => $tipo, 'requiere_caja' => $caja, 'requiere_referencia' => $referencia,
                'activo' => true, 'creado_por' => $usuarioId,
            ]);
            $creados += $medio->wasRecentlyCreated ? 1 : 0;
        }

        return $creados;
    }
}
