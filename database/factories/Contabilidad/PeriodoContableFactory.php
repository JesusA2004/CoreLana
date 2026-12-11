<?php

namespace Database\Factories\Contabilidad;

use App\Dominios\Contabilidad\Enums\EstadoPeriodo;
use App\Dominios\Contabilidad\Modelos\PeriodoContable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PeriodoContable>
 */
class PeriodoContableFactory extends Factory
{
    protected $model = PeriodoContable::class;

    public function definition(): array
    {
        return $this->delMes(2026, 1);
    }

    public function mes(int $anio, int $mes): static
    {
        return $this->state($this->delMes($anio, $mes));
    }

    /**
     * @return array<string, mixed>
     */
    private function delMes(int $anio, int $mes): array
    {
        $inicio = CarbonImmutable::create($anio, $mes, 1);

        return [
            'anio' => $anio,
            'mes' => $mes,
            'fecha_inicio' => $inicio->toDateString(),
            'fecha_fin' => $inicio->endOfMonth()->toDateString(),
            'estado' => EstadoPeriodo::Abierto,
            'bloqueado_en' => null,
        ];
    }
}
