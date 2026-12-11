<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Consultas;

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Originacion\Contratos\ConsultaExposicionCliente;
use App\Dominios\Personas\Contratos\ConsultaCreditosCliente;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Contratos de Originación (exposición) y Personas (tiene crédito vigente).
 * Activo = pendiente_desembolso, vigente o vencido. Exposición = Σ saldo_capital de los activos
 * (pendiente de desembolso cuenta por su monto autorizado).
 */
final class ExposicionClienteCreditos implements ConsultaCreditosCliente, ConsultaExposicionCliente
{
    public function creditosActivos(int $clienteId): int
    {
        return Credito::query()->where('cliente_id', $clienteId)->whereIn('estado', self::activos())->count();
    }

    public function exposicion(int $clienteId): BigDecimal
    {
        $valor = Credito::query()->where('creditos.cliente_id', $clienteId)->whereIn('creditos.estado', self::activos())
            ->leftJoin('saldos_credito as s', 's.credito_id', '=', 'creditos.id')
            ->sum(DB::raw("CASE WHEN creditos.estado = 'pendiente_desembolso' THEN creditos.monto ELSE COALESCE(s.saldo_capital, 0) END"));

        return BigDecimal::of((string) ($valor ?: '0'))->toScale(2);
    }

    public function tieneCreditoVigente(int $clienteId): bool
    {
        return Credito::query()->where('cliente_id', $clienteId)->whereIn('estado', self::activos())->exists();
    }

    /** @return list<string> */
    private static function activos(): array
    {
        return [EstadoCredito::PendienteDesembolso->value, EstadoCredito::Vigente->value, EstadoCredito::Vencido->value];
    }
}
