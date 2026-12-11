<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Enums\EstadoVersion;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Illuminate\Support\Facades\DB;

/**
 * Marca como retirada una versión publicada que YA NO es la vigente (fue reemplazada).
 * La versión vigente solo se retira retirando el producto o publicando otra.
 * Retirar no modifica parámetros: los créditos que la usan conservan sus condiciones.
 */
final class RetirarVersion
{
    public function __construct(private readonly Auditoria $auditoria, private readonly Outbox $outbox) {}

    public function ejecutar(VersionProducto $version, User $usuario, ?string $motivo = null): VersionProducto
    {
        return DB::transaction(function () use ($version, $usuario, $motivo) {
            /** @var ProductoCrediticio $producto */
            $producto = ProductoCrediticio::query()->whereKey($version->producto_crediticio_id)->lockForUpdate()->firstOrFail();
            /** @var VersionProducto $v */
            $v = VersionProducto::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();

            if ($v->estado !== EstadoVersion::Publicada) {
                throw ErrorConfiguracionProducto::conflicto('Solo se retiran versiones publicadas.');
            }
            if ($producto->version_vigente_id === $v->id) {
                throw ErrorConfiguracionProducto::conflicto('La versión es la vigente: publique otra versión o retire el producto.');
            }

            $ahora = now();
            $v->forceFill([
                'estado' => EstadoVersion::Retirada,
                'vigente_hasta' => $v->vigente_hasta ?? $ahora,
                'retirada_por' => $usuario->id,
                'retirada_en' => $ahora,
            ])->save();

            $this->auditoria->registrar('productos.version.retirada', $v, ['estado' => 'publicada'], ['estado' => 'retirada'], ['motivo' => $motivo]);
            $this->outbox->registrar('productos.version_retirada', 'version_producto', $v->id, [
                'producto_uuid' => $producto->uuid,
                'version_uuid' => $v->uuid,
            ]);

            return $v;
        });
    }
}
