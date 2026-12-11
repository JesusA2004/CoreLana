<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Desembolsos\Enums\MetodoDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Tesoreria\Contratos\FuenteOperacionesConciliables;
use App\Dominios\Tesoreria\Datos\OperacionConciliable;
use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use App\Nucleo\Dinero\Decimal;
use Carbon\CarbonImmutable;

/**
 * Desembolsos bancarios (SPEI, layout, cheque, orden de pago) como operaciones conciliables de Tesorería:
 * cargo esperado en la cuenta bancaria por el neto entregado en la fecha valor, con la clave de rastreo
 * (o referencia del documento). Los de neto cero no generan movimiento bancario.
 *
 * Registro (AppServiceProvider::register, sentencia propia):
 *   $this->app->tag([FuenteDesembolsosConciliables::class], FuenteOperacionesConciliables::ETIQUETA);
 */
final class FuenteDesembolsosConciliables implements FuenteOperacionesConciliables
{
    public const TIPO = 'desembolso';

    public function tipos(): array
    {
        return [self::TIPO];
    }

    public function candidatas(int $cuentaBancariaId, CarbonImmutable $desde, CarbonImmutable $hasta): iterable
    {
        $consulta = Desembolso::query()
            ->where('cuenta_bancaria_id', $cuentaBancariaId)
            ->where('metodo', '<>', MetodoDesembolso::EfectivoCaja->value)
            ->where('monto_neto_entregado', '>', 0)
            ->whereBetween('fecha_valor', [$desde->toDateString(), $hasta->toDateString()])
            ->orderBy('id');

        foreach ($consulta->lazyById(500) as $d) {
            yield $this->operacion($d);
        }
    }

    public function buscar(string $tipo, string $uuid): ?OperacionConciliable
    {
        if ($tipo !== self::TIPO) {
            return null;
        }
        $d = Desembolso::query()->where('uuid', $uuid)->where('metodo', '<>', MetodoDesembolso::EfectivoCaja->value)->where('monto_neto_entregado', '>', 0)->first();

        return $d !== null ? $this->operacion($d) : null;
    }

    private function operacion(Desembolso $d): OperacionConciliable
    {
        return new OperacionConciliable(
            self::TIPO,
            $d->id,
            $d->uuid,
            (int) $d->cuenta_bancaria_id,
            SentidoMovimiento::Cargo,
            Decimal::monto((string) $d->monto_neto_entregado),
            $d->fecha_valor,
            $d->clave_rastreo ?? $d->referencia_bancaria,
            mb_substr("Desembolso {$d->folio} ({$d->metodo->etiqueta()})", 0, 200),
        );
    }
}
