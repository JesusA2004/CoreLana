<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Tesoreria\Contratos\FuenteOperacionesConciliables;
use App\Dominios\Tesoreria\Datos\OperacionConciliable;
use Carbon\CarbonImmutable;

/**
 * Reúne las fuentes de operaciones conciliables: la propia (fondeos/remesas) + las etiquetadas
 * por otros dominios con FuenteOperacionesConciliables::ETIQUETA.
 */
final class RegistroFuentesConciliacion
{
    public function __construct(private readonly FuenteTrasladosConciliables $traslados) {}

    /**
     * @return list<FuenteOperacionesConciliables>
     */
    public function fuentes(): array
    {
        $fuentes = [$this->traslados];
        foreach (app()->tagged(FuenteOperacionesConciliables::ETIQUETA) as $fuente) {
            if ($fuente instanceof FuenteOperacionesConciliables) {
                $fuentes[] = $fuente;
            }
        }

        return $fuentes;
    }

    /**
     * @return list<OperacionConciliable>
     */
    public function candidatas(int $cuentaBancariaId, CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $resultado = [];
        foreach ($this->fuentes() as $fuente) {
            foreach ($fuente->candidatas($cuentaBancariaId, $desde, $hasta) as $op) {
                $resultado[$op->clave()] = $op;
            }
        }

        return array_values($resultado);
    }

    public function buscar(string $tipo, string $uuid): ?OperacionConciliable
    {
        foreach ($this->fuentes() as $fuente) {
            if (in_array($tipo, $fuente->tipos(), true)) {
                return $fuente->buscar($tipo, $uuid);
            }
        }

        return null;
    }
}
