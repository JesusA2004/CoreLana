<?php

namespace Database\Factories\Contabilidad;

use App\Dominios\Contabilidad\Enums\NaturalezaCuenta;
use App\Dominios\Contabilidad\Enums\TipoCuenta;
use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Requiere empresa en contexto. Por defecto crea una cuenta de detalle de activo.
 *
 * @extends Factory<CuentaContable>
 */
class CuentaContableFactory extends Factory
{
    protected $model = CuentaContable::class;

    public function definition(): array
    {
        return [
            'catalogo_id' => CatalogoContable::factory(),
            'codigo' => (string) fake()->unique()->numberBetween(10_000, 99_999_999),
            'nombre' => 'Cuenta '.fake()->word(),
            'naturaleza' => NaturalezaCuenta::Deudora,
            'tipo' => TipoCuenta::Activo,
            'acepta_movimientos' => true,
            'requiere_auxiliar' => false,
            'moneda' => null,
            'activa' => true,
        ];
    }

    public function acumulativa(): static
    {
        return $this->state(['acepta_movimientos' => false]);
    }

    public function deTipo(TipoCuenta $tipo): static
    {
        return $this->state(['tipo' => $tipo, 'naturaleza' => $tipo->naturalezaHabitual()]);
    }
}
