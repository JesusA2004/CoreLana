<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Servicios;

use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Revisiones\Excepciones\ErrorRevision;
use Illuminate\Contracts\Container\Container;

/**
 * Fuentes registradas con la etiqueta revisiones.fuentes (AppServiceProvider), indexadas por tipo.
 * Se resuelven en cada llamada para respetar registros hechos después del arranque (pruebas).
 */
final class RegistroFuentesRevision
{
    public function __construct(private readonly Container $contenedor) {}

    /** @return array<string, FuenteCasosRevision> */
    public function todas(): array
    {
        $fuentes = [];
        foreach ($this->contenedor->tagged(FuenteCasosRevision::ETIQUETA) as $fuente) {
            if ($fuente instanceof FuenteCasosRevision) {
                $fuentes[$fuente->tipo()] = $fuente;
            }
        }
        ksort($fuentes);

        return $fuentes;
    }

    public function buscar(string $tipo): ?FuenteCasosRevision
    {
        return $this->todas()[$tipo] ?? null;
    }

    public function exigir(string $tipo): FuenteCasosRevision
    {
        return $this->buscar($tipo) ?? throw new ErrorRevision('fuente_no_registrada', "No hay una fuente registrada para el tipo {$tipo}.", ['tipo' => $tipo], 409);
    }
}
