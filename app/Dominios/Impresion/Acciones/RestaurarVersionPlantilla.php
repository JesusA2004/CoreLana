<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Acciones;

use App\Dominios\Impresion\Excepciones\ErrorImpresion;
use App\Dominios\Impresion\Modelos\PlantillaTicket;
use App\Dominios\Impresion\Modelos\VersionPlantillaTicket;
use App\Dominios\Impresion\Servicios\PublicadorPlantillas;
use App\Dominios\Impresion\Servicios\ValidadorDiseno;

/**
 * Vuelta atrás: vuelve a publicar el diseño de una versión anterior como versión nueva
 * (las versiones no se modifican). Vigencia inmediata.
 */
final class RestaurarVersionPlantilla
{
    public function __construct(
        private readonly ValidadorDiseno $validador,
        private readonly PublicadorPlantillas $publicador,
    ) {}

    public function ejecutar(PlantillaTicket $plantilla, int $version, ?int $usuarioId): VersionPlantillaTicket
    {
        /** @var VersionPlantillaTicket|null $origen */
        $origen = VersionPlantillaTicket::query()->where('plantilla_id', $plantilla->id)->where('version', $version)->first();
        if ($origen === null) {
            throw new ErrorImpresion('version_inexistente', "La plantilla no tiene la versión $version.");
        }
        $diseno = $this->validador->validar($origen->diseno, $plantilla->ancho_papel, permitirRecursosEliminados: true);

        return $this->publicador->publicar($plantilla, $diseno, null, $origen->version, $usuarioId);
    }
}
