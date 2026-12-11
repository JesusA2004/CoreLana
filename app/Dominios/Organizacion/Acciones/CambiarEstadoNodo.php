<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Enums\EstadoOperativoNodo;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Transición de estado operativo (máquina de estados de EstadoOperativoNodo) con historial.
 */
final class CambiarEstadoNodo
{
    public function __construct(private readonly RegistrarHistorialNodo $historial) {}

    public function ejecutar(NodoOperativo $nodo, EstadoOperativoNodo $destino, ?string $motivo = null): NodoOperativo
    {
        return $this->historial->ejecutar($nodo, function (NodoOperativo $n) use ($destino): array {
            if (! $n->estado_operativo->puedeCambiarA($destino)) {
                throw new HttpException(422, "Transición inválida: {$n->estado_operativo->value} → {$destino->value}.");
            }

            $anterior = $n->estado_operativo->value;
            $n->estado_operativo = $destino;

            return ['accion' => 'organizacion.nodo.estado_cambiado', 'antes' => ['estado_operativo' => $anterior], 'despues' => ['estado_operativo' => $destino->value]];
        }, $motivo);
    }
}
