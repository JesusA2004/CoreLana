<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Acciones;

use App\Dominios\Caja\Enums\TipoDenominacion;
use App\Dominios\Caja\Modelos\Denominacion;
use Illuminate\Support\Facades\DB;

/**
 * Instala (idempotente) el catálogo de denominaciones vigentes de una moneda en la empresa en
 * contexto. MXN: billetes 1000/500/200/100/50/20 y monedas 20/10/5/2/1/0.50 (Banco de México;
 * las monedas de 0.20 y 0.10 se incluyen por circular aún, desactivables por empresa).
 */
final class InstalarDenominacionesBase
{
    /** @var array<string, list<array{0: TipoDenominacion, 1: string}>> */
    public const CATALOGOS = [
        'MXN' => [
            [TipoDenominacion::Billete, '1000.00'], [TipoDenominacion::Billete, '500.00'], [TipoDenominacion::Billete, '200.00'],
            [TipoDenominacion::Billete, '100.00'], [TipoDenominacion::Billete, '50.00'], [TipoDenominacion::Billete, '20.00'],
            [TipoDenominacion::Moneda, '20.00'], [TipoDenominacion::Moneda, '10.00'], [TipoDenominacion::Moneda, '5.00'],
            [TipoDenominacion::Moneda, '2.00'], [TipoDenominacion::Moneda, '1.00'], [TipoDenominacion::Moneda, '0.50'],
            [TipoDenominacion::Moneda, '0.20'], [TipoDenominacion::Moneda, '0.10'],
        ],
    ];

    /**
     * @return int denominaciones creadas
     */
    public function ejecutar(string $moneda = 'MXN'): int
    {
        $catalogo = self::CATALOGOS[$moneda] ?? throw new \InvalidArgumentException("No hay catálogo base de denominaciones para {$moneda}.");

        return DB::transaction(function () use ($catalogo, $moneda) {
            $creadas = 0;
            foreach ($catalogo as $orden => [$tipo, $valor]) {
                $denominacion = Denominacion::query()->firstOrCreate(
                    ['moneda' => $moneda, 'tipo' => $tipo, 'valor' => $valor],
                    ['activa' => true, 'orden' => $orden],
                );
                $creadas += $denominacion->wasRecentlyCreated ? 1 : 0;
            }

            return $creadas;
        });
    }
}
