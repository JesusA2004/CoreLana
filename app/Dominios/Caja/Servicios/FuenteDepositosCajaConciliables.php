<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Tesoreria\Contratos\FuenteOperacionesConciliables;
use App\Dominios\Tesoreria\Datos\OperacionConciliable;
use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Depósitos bancarios de efectivo hechos desde una caja o bóveda (movimiento `deposito_bancario`, ya sea
 * por POST caja/sesiones/{s}/egresos o por el destino de una entrega resguardada) como operaciones
 * conciliables de Tesorería: abono esperado en la cuenta bancaria indicada al depositar, en su fecha valor,
 * con la referencia capturada. Los depósitos revertidos dejan de ser candidatos.
 *
 * Registro: AppServiceProvider::register (etiqueta FuenteOperacionesConciliables::ETIQUETA).
 */
final class FuenteDepositosCajaConciliables implements FuenteOperacionesConciliables
{
    public const TIPO = 'deposito_caja';

    public function tipos(): array
    {
        return [self::TIPO];
    }

    public function candidatas(int $cuentaBancariaId, CarbonImmutable $desde, CarbonImmutable $hasta): iterable
    {
        $cuentaUuid = CuentaBancaria::query()->whereKey($cuentaBancariaId)->value('uuid');
        if ($cuentaUuid === null) {
            return;
        }
        $consulta = $this->vigentes()
            ->whereRaw("metadatos->>'cuenta_bancaria_uuid' = ?", [(string) $cuentaUuid])
            ->whereBetween('fecha_valor', [$desde->toDateString(), $hasta->toDateString()]);

        foreach ($consulta->lazyById(500) as $movimiento) {
            yield $this->operacion($movimiento, $cuentaBancariaId);
        }
    }

    public function buscar(string $tipo, string $uuid): ?OperacionConciliable
    {
        if ($tipo !== self::TIPO) {
            return null;
        }
        $movimiento = $this->vigentes()->where('uuid', $uuid)->first();
        $cuentaUuid = $movimiento?->metadatos['cuenta_bancaria_uuid'] ?? null;
        $cuentaId = is_string($cuentaUuid) ? CuentaBancaria::query()->where('uuid', $cuentaUuid)->value('id') : null;

        return $movimiento !== null && $cuentaId !== null ? $this->operacion($movimiento, (int) $cuentaId) : null;
    }

    /** @return Builder<MovimientoCaja> */
    private function vigentes(): Builder
    {
        return MovimientoCaja::query()
            ->where('tipo', TipoMovimientoCaja::DepositoBancario->value)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('movimientos_caja as r')->whereColumn('r.movimiento_revertido_id', 'movimientos_caja.id'))
            ->orderBy('id');
    }

    private function operacion(MovimientoCaja $m, int $cuentaBancariaId): OperacionConciliable
    {
        $referencia = $m->metadatos['referencia'] ?? null;

        return new OperacionConciliable(
            self::TIPO,
            $m->id,
            $m->uuid,
            $cuentaBancariaId,
            SentidoMovimiento::Abono,
            $m->monto,
            CarbonImmutable::parse($m->fecha_valor)->startOfDay(),
            is_string($referencia) ? $referencia : null,
            mb_substr('Depósito de caja: '.($m->concepto ?? 'efectivo'), 0, 200),
        );
    }
}
