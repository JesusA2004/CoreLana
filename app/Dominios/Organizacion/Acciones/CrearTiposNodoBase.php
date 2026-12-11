<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Enums\TipoBaseNodo;
use App\Dominios\Organizacion\Modelos\TipoNodo;

/**
 * Crea (idempotente) un tipo de nodo por cada clase base en la empresa en contexto.
 */
final class CrearTiposNodoBase
{
    public function ejecutar(): int
    {
        $creados = 0;

        foreach (TipoBaseNodo::cases() as $base) {
            $tipo = TipoNodo::query()->firstOrCreate(['clave' => $base->value], [
                'nombre' => $base->etiqueta(),
                'tipo_base' => $base,
                'es_movil' => $base->esMovil(),
                'requiere_geocerca' => $base === TipoBaseNodo::RutaCobranza,
                'activo' => true,
            ]);

            $creados += $tipo->wasRecentlyCreated ? 1 : 0;
        }

        return $creados;
    }
}
