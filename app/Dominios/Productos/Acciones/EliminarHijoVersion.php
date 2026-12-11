<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\ConceptoConfigurable;
use App\Dominios\Productos\Modelos\ReglaTasa;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\GuardiaBorrador;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Elimina una regla de tasa, cargo o seguro de un borrador.
 */
final class EliminarHijoVersion
{
    public function __construct(private readonly GuardiaBorrador $guardia, private readonly Auditoria $auditoria) {}

    public function ejecutar(ReglaTasa|ConceptoConfigurable $hijo): void
    {
        DB::transaction(function () use ($hijo) {
            /** @var VersionProducto $version */
            $version = VersionProducto::query()->findOrFail($hijo->version_producto_id);
            $v = $this->guardia->bloquear($version);
            if ($hijo->version_producto_id !== $v->id) {
                throw ErrorConfiguracionProducto::conflicto('El elemento no pertenece a la versión.');
            }

            $this->auditoria->registrar('productos.'.$hijo->getTable().'.eliminado', $hijo, $hijo->attributesToArray(), null, ['version_uuid' => $v->uuid]);
            $hijo->delete();
        });
    }
}
