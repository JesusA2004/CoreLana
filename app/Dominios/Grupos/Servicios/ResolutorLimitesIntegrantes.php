<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Servicios;

use App\Dominios\Grupos\Datos\LimitesIntegrantes;
use App\Dominios\Grupos\Modelos\PoliticaIntegrantesGrupo;
use App\Dominios\Productos\Modelos\ProductoCrediticio;

/**
 * Resuelve mínimo/máximo de integrantes. Prioridad:
 *   1. politicas_integrantes_grupo de la empresa para el PRODUCTO;
 *   2. politicas_integrantes_grupo para el TIPO de producto (por omisión «grupal»);
 *   3. config('grupos.limites.<tipo>') = ['minimo' => n, 'maximo' => m] (opcional);
 *   4. valores por omisión (POR_OMISION).
 */
final class ResolutorLimitesIntegrantes
{
    public const POR_OMISION = ['minimo' => 5, 'maximo' => 30];

    public function resolver(?int $productoId): LimitesIntegrantes
    {
        $tipo = 'grupal';
        if ($productoId !== null) {
            $producto = ProductoCrediticio::query()->find($productoId);
            if ($producto !== null) {
                $tipo = $producto->tipo->value;
                $politica = PoliticaIntegrantesGrupo::query()->where('tipo_producto', $tipo)->where('producto_crediticio_id', $productoId)->first();
                if ($politica !== null) {
                    return self::desdePolitica($politica);
                }
            }
        }

        $politica = PoliticaIntegrantesGrupo::query()->where('tipo_producto', $tipo)->whereNull('producto_crediticio_id')->first();
        if ($politica !== null) {
            return self::desdePolitica($politica);
        }

        $config = config("grupos.limites.{$tipo}");
        if (is_array($config) && isset($config['minimo'], $config['maximo'])) {
            return new LimitesIntegrantes((int) $config['minimo'], (int) $config['maximo'], (bool) ($config['permite_multiples_grupos'] ?? false), 'configuracion');
        }

        return new LimitesIntegrantes(self::POR_OMISION['minimo'], self::POR_OMISION['maximo'], false, 'omision');
    }

    private static function desdePolitica(PoliticaIntegrantesGrupo $p): LimitesIntegrantes
    {
        return new LimitesIntegrantes($p->minimo_integrantes, $p->maximo_integrantes, $p->permite_multiples_grupos, 'politica');
    }
}
