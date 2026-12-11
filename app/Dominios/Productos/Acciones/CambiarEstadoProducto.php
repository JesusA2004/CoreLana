<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Enums\EstadoProducto;
use App\Dominios\Productos\Enums\EstadoVersion;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Illuminate\Support\Facades\DB;

/**
 * Suspender / reactivar / retirar un producto. La activación inicial ocurre solo al
 * publicar la primera versión (PublicarVersion). Al retirar, la versión vigente se
 * retira y su vigencia se cierra; los créditos existentes no cambian.
 */
final class CambiarEstadoProducto
{
    public function __construct(private readonly Auditoria $auditoria, private readonly Outbox $outbox) {}

    public function ejecutar(ProductoCrediticio $producto, EstadoProducto $destino, User $usuario, ?string $motivo = null): ProductoCrediticio
    {
        return DB::transaction(function () use ($producto, $destino, $usuario, $motivo) {
            /** @var ProductoCrediticio $p */
            $p = ProductoCrediticio::query()->whereKey($producto->id)->lockForUpdate()->firstOrFail();
            $origen = $p->estado;

            if (! $origen->puedeTransitarA($destino) || ($origen === EstadoProducto::Borrador && $destino === EstadoProducto::Activo)) {
                throw ErrorConfiguracionProducto::conflicto("Transición de producto no permitida: {$origen->value} -> {$destino->value}.");
            }

            if ($destino === EstadoProducto::Retirado && $p->version_vigente_id !== null) {
                /** @var VersionProducto $vigente */
                $vigente = VersionProducto::query()->whereKey($p->version_vigente_id)->lockForUpdate()->firstOrFail();
                if ($vigente->estado === EstadoVersion::Publicada) {
                    $ahora = now();
                    $vigente->forceFill([
                        'estado' => EstadoVersion::Retirada,
                        'vigente_hasta' => $vigente->vigente_hasta ?? $ahora,
                        'retirada_por' => $usuario->id,
                        'retirada_en' => $ahora,
                    ])->save();
                }
            }

            $p->forceFill(['estado' => $destino])->save();

            $this->auditoria->registrar('productos.producto.estado_cambiado', $p, ['estado' => $origen->value], ['estado' => $destino->value], ['motivo' => $motivo]);
            $this->outbox->registrar('productos.producto_estado_cambiado', 'producto_crediticio', $p->id, [
                'producto_uuid' => $p->uuid,
                'estado_anterior' => $origen->value,
                'estado_nuevo' => $destino->value,
            ]);

            return $p;
        });
    }
}
