<?php

namespace Database\Factories;

use App\Dominios\Organizacion\Modelos\Empresa;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Empresa>
 */
class EmpresaFactory extends Factory
{
    protected $model = Empresa::class;

    public function definition(): array
    {
        $nombre = fake()->unique()->company();

        return [
            'clave' => Str::upper(Str::random(8)),
            'razon_social' => $nombre.' S.A. de C.V.',
            'nombre_comercial' => $nombre,
            'rfc' => null,
            'moneda_base' => 'MXN',
            'zona_horaria' => 'America/Mexico_City',
            'estado' => 'activa',
        ];
    }
}
