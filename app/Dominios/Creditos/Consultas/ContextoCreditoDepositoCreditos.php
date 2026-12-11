<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Consultas;

use App\Dominios\Tesoreria\Contratos\ContextoCreditoDeposito;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

/** Implementación de Créditos del contrato de Tesorería (cuenta de depósito por sucursal/producto). */
final class ContextoCreditoDepositoCreditos implements ContextoCreditoDeposito
{
    public function contexto(int $creditoId): ?array
    {
        $fila = DB::table('creditos')->where('id', $creditoId)
            ->where('empresa_id', app(ContextoEmpresa::class)->idRequerido())
            ->first(['sucursal_id', 'producto_crediticio_id', 'uuid']);

        return $fila === null ? null : [
            'sucursal_id' => (int) $fila->sucursal_id,
            'producto_id' => (int) $fila->producto_crediticio_id,
            'credito_uuid' => (string) $fila->uuid,
        ];
    }
}
