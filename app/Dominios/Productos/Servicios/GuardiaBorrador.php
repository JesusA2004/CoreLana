<?php

namespace App\Dominios\Productos\Servicios;

use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\VersionProducto;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Punto único para modificar un borrador: bloquea la fila de la versión (FOR UPDATE),
 * verifica que siga en borrador e invalida cualquier solicitud de publicación pendiente
 * (lo aprobado en autorización dual debe ser exactamente lo que se publica).
 *
 * Debe llamarse dentro de DB::transaction.
 */
final class GuardiaBorrador
{
    public function bloquear(VersionProducto $version): VersionProducto
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('GuardiaBorrador::bloquear() requiere una transacción.');
        }

        /** @var VersionProducto $bloqueada */
        $bloqueada = VersionProducto::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();

        if (! $bloqueada->esBorrador()) {
            throw ErrorConfiguracionProducto::conflicto('La versión ya fue publicada y es inmutable: cree una nueva versión.');
        }

        if ($bloqueada->publicacion_solicitada_por !== null) {
            $bloqueada->forceFill(['publicacion_solicitada_por' => null, 'publicacion_solicitada_en' => null])->save();
        }

        return $bloqueada;
    }
}
