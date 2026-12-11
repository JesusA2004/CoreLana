<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Servicios;

use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Tesoreria\Contratos\FuenteOperacionesConciliables;
use App\Dominios\Tesoreria\Datos\OperacionConciliable;
use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use Carbon\CarbonImmutable;

/**
 * Gastos pagados por banco (transferencia, cheque, tarjeta de la empresa) como operaciones
 * conciliables de Tesorería: cargo esperado en la cuenta bancaria por monto_empresa en fecha_pago,
 * con la referencia capturada al pagar. Los reversados dejan de ser candidatos.
 *
 * Registro (integrador, AppServiceProvider::register):
 *   $this->app->tag([FuenteGastosConciliables::class], FuenteOperacionesConciliables::ETIQUETA);
 */
final class FuenteGastosConciliables implements FuenteOperacionesConciliables
{
    public const TIPO = 'gasto';

    public function tipos(): array
    {
        return [self::TIPO];
    }

    public function candidatas(int $cuentaBancariaId, CarbonImmutable $desde, CarbonImmutable $hasta): iterable
    {
        $consulta = Gasto::query()
            ->where('cuenta_bancaria_id', $cuentaBancariaId)
            ->where('medio_pago', '<>', MedioPagoGasto::EfectivoCaja->value)
            ->whereIn('estado', EstadoGasto::valoresAplicados())
            ->whereBetween('fecha_pago', [$desde->toDateString(), $hasta->toDateString()])
            ->orderBy('id');

        foreach ($consulta->lazyById(500) as $gasto) {
            yield $this->operacion($gasto);
        }
    }

    public function buscar(string $tipo, string $uuid): ?OperacionConciliable
    {
        if ($tipo !== self::TIPO) {
            return null;
        }
        $gasto = Gasto::query()->where('uuid', $uuid)
            ->where('medio_pago', '<>', MedioPagoGasto::EfectivoCaja->value)
            ->whereIn('estado', EstadoGasto::valoresAplicados())
            ->first();

        return $gasto !== null ? $this->operacion($gasto) : null;
    }

    private function operacion(Gasto $gasto): OperacionConciliable
    {
        /** @var CarbonImmutable $fecha */
        $fecha = $gasto->fecha_pago;

        return new OperacionConciliable(
            self::TIPO,
            $gasto->id,
            $gasto->uuid,
            (int) $gasto->cuenta_bancaria_id,
            SentidoMovimiento::Cargo,
            $gasto->monto_empresa,
            $fecha,
            $gasto->referencia_pago,
            mb_substr("Gasto {$gasto->folio}: {$gasto->concepto}", 0, 200),
        );
    }
}
