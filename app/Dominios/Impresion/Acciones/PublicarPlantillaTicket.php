<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Acciones;

use App\Dominios\Impresion\Modelos\PlantillaTicket;
use App\Dominios\Impresion\Modelos\VersionPlantillaTicket;
use App\Dominios\Impresion\Servicios\PublicadorPlantillas;
use App\Dominios\Impresion\Servicios\ValidadorDiseno;
use Carbon\CarbonImmutable;

/** Publica el borrador actual como nueva versión (con vigencia opcional a futuro). */
final class PublicarPlantillaTicket
{
    public function __construct(
        private readonly ValidadorDiseno $validador,
        private readonly PublicadorPlantillas $publicador,
    ) {}

    public function ejecutar(PlantillaTicket $plantilla, ?CarbonImmutable $vigenteDesde, ?int $usuarioId): VersionPlantillaTicket
    {
        // Se revalida al publicar: un recurso pudo darse de baja después de guardar el borrador.
        $diseno = $this->validador->validar($plantilla->diseno, $plantilla->ancho_papel);

        return $this->publicador->publicar($plantilla, $diseno, $vigenteDesde, null, $usuarioId);
    }
}
