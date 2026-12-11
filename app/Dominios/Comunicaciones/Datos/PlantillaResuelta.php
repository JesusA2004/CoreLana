<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Datos;

use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;

final readonly class PlantillaResuelta
{
    public function __construct(
        public string $clave,
        public CategoriaNotificacion $categoria,
        public ?string $asunto,
        public string $cuerpo,
        public ?int $version,
        public string $origen,
    ) {}
}
