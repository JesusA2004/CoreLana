<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\ValidadorVersionProducto;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Primer paso de la autorización dual: el solicitante deja el borrador (ya válido)
 * listo para que OTRO usuario lo publique. Editar el borrador anula la solicitud.
 */
final class SolicitarPublicacionVersion
{
    public function __construct(private readonly ValidadorVersionProducto $validador, private readonly Auditoria $auditoria) {}

    public function ejecutar(VersionProducto $version, User $usuario): VersionProducto
    {
        return DB::transaction(function () use ($version, $usuario) {
            /** @var VersionProducto $v */
            $v = VersionProducto::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();
            if (! $v->esBorrador()) {
                throw ErrorConfiguracionProducto::conflicto('La versión ya fue publicada.');
            }

            $errores = $this->validador->errores($v);
            if ($errores !== []) {
                throw ErrorConfiguracionProducto::validacion($errores, 'La versión no se puede enviar a publicación: configuración incompleta o inconsistente.');
            }

            $v->forceFill(['publicacion_solicitada_por' => $usuario->id, 'publicacion_solicitada_en' => now()])->save();
            $this->auditoria->registrar('productos.version.publicacion_solicitada', $v);

            return $v;
        });
    }
}
