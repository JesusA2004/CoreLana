<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\GuardiaBorrador;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Descarta un borrador (y en cascada sus reglas, cargos, seguros, políticas y niveles).
 * Las versiones publicadas no se pueden eliminar (trigger).
 */
final class EliminarVersionBorrador
{
    public function __construct(private readonly GuardiaBorrador $guardia, private readonly Auditoria $auditoria) {}

    public function ejecutar(VersionProducto $version): void
    {
        DB::transaction(function () use ($version) {
            $v = $this->guardia->bloquear($version);
            $this->auditoria->registrar('productos.version.borrador_eliminado', $v, ['numero_version' => $v->numero_version]);
            $v->delete();
        });
    }
}
