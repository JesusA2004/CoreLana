<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Tesoreria\Contratos\FuenteOperacionesConciliables;
use App\Dominios\Tesoreria\Datos\OperacionConciliable;
use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use Carbon\CarbonImmutable;

/**
 * Pagos que entran a una cuenta bancaria (SPEI, depósito referenciado, nómina, corresponsal, app)
 * como operaciones conciliables (abonos) para Tesorería. Tipo 'pago'. Los pagos creados DESDE un
 * movimiento bancario ya nacen ligados a él, por eso también se ofrecen (Tesorería filtra los ya
 * conciliados). Los reversados no se ofrecen.
 */
final class FuentePagosConciliables implements FuenteOperacionesConciliables
{
    public const TIPO = 'pago';

    public function tipos(): array
    {
        return [self::TIPO];
    }

    public function candidatas(int $cuentaBancariaId, CarbonImmutable $desde, CarbonImmutable $hasta): iterable
    {
        $consulta = Pago::query()->where('cuenta_bancaria_id', $cuentaBancariaId)
            ->whereIn('estado', [EstadoPago::Registrado->value, EstadoPago::Aplicado->value, EstadoPago::AplicadoConObservacion->value, EstadoPago::EnRevision->value])
            ->whereBetween('fecha_valor', [$desde->toDateString(), $hasta->toDateString()])
            ->orderBy('id');
        foreach ($consulta->lazyById(500) as $pago) {
            yield $this->operacion($pago);
        }
    }

    public function buscar(string $tipo, string $uuid): ?OperacionConciliable
    {
        if ($tipo !== self::TIPO) {
            return null;
        }
        /** @var Pago|null $pago */
        $pago = Pago::query()->where('uuid', $uuid)->whereNotNull('cuenta_bancaria_id')->first();

        return $pago === null ? null : $this->operacion($pago);
    }

    private function operacion(Pago $pago): OperacionConciliable
    {
        return new OperacionConciliable(
            tipo: self::TIPO,
            id: $pago->id,
            uuid: $pago->uuid,
            cuentaBancariaId: (int) $pago->cuenta_bancaria_id,
            sentido: SentidoMovimiento::Abono,
            monto: $pago->monto,
            fecha: $pago->fecha_valor,
            referencia: $pago->referencia ?? $pago->referencia_externa,
            descripcion: 'Pago '.$pago->folio,
        );
    }
}
