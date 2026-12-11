<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Enums\EstadoOperativoNodo;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AsignarResponsableNodo
{
    public function __construct(private readonly RegistrarHistorialNodo $historial) {}

    public function ejecutar(NodoOperativo $nodo, ?User $responsable, ?string $motivo = null): NodoOperativo
    {
        return $this->historial->ejecutar($nodo, function (NodoOperativo $n) use ($responsable): array {
            if ($n->estado_operativo === EstadoOperativoNodo::Cerrado) {
                throw new HttpException(422, 'No se puede asignar responsable a un nodo cerrado.');
            }

            $anterior = $n->responsable_usuario_id;
            $n->responsable_usuario_id = $responsable?->id;

            return ['accion' => 'organizacion.nodo.responsable_asignado', 'antes' => ['responsable_usuario_id' => $anterior], 'despues' => ['responsable_usuario_id' => $responsable?->id]];
        }, $motivo);
    }
}
