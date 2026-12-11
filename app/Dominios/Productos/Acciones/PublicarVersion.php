<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\Productos\Enums\EstadoProducto;
use App\Dominios\Productos\Enums\EstadoVersion;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Permisos;
use App\Dominios\Productos\Servicios\ValidadorVersionProducto;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Publica un borrador: lo vuelve inmutable y vigente para créditos NUEVOS.
 *
 * Orden de bloqueo: producto -> versión borrador -> versión vigente anterior.
 * La versión anterior solo recibe vigente_hasta (= vigente_desde de la nueva); sus
 * parámetros, reglas, cargos y seguros no se tocan, y los créditos que la referencian
 * conservan sus condiciones.
 *
 * Autorización dual (producto.requiere_autorizacion_dual): la publicación debe haber sido
 * solicitada por otro usuario (SolicitarPublicacionVersion) y quien publica es el aprobador
 * (Autorizador::verificarAprobacion: segregación + permiso + ámbito). Cualquier edición del
 * borrador posterior a la solicitud la invalida.
 */
final class PublicarVersion
{
    public function __construct(
        private readonly ValidadorVersionProducto $validador,
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    public function ejecutar(VersionProducto $version, User $usuario): VersionProducto
    {
        return DB::transaction(function () use ($version, $usuario) {
            /** @var ProductoCrediticio $producto */
            $producto = ProductoCrediticio::query()->whereKey($version->producto_crediticio_id)->lockForUpdate()->firstOrFail();
            /** @var VersionProducto $v */
            $v = VersionProducto::query()->whereKey($version->id)->lockForUpdate()->firstOrFail();

            if (! $v->esBorrador()) {
                throw ErrorConfiguracionProducto::conflicto('La versión ya fue publicada.');
            }
            if ($producto->estado === EstadoProducto::Retirado) {
                throw ErrorConfiguracionProducto::conflicto('El producto está retirado.');
            }

            $errores = $this->validador->errores($v);
            if ($errores !== []) {
                throw ErrorConfiguracionProducto::validacion($errores, 'La versión no se puede publicar: configuración incompleta o inconsistente.');
            }

            $aprobador = null;
            if ($producto->requiere_autorizacion_dual) {
                $solicitante = $v->publicacion_solicitada_por;
                if ($solicitante === null) {
                    throw ErrorConfiguracionProducto::conflicto('El producto requiere autorización dual: primero solicite la publicación.');
                }
                if ($solicitante === $usuario->id) {
                    throw new AuthorizationException('Segregación de funciones: quien solicita la publicación no puede aprobarla.');
                }
                $this->autorizador->verificarAprobacion($usuario, $solicitante, Permisos::VERSION_PUBLICAR, AmbitoOperacion::empresa($producto->empresa_id));
                $aprobador = $usuario->id;
            }

            $ahora = now();
            $anterior = null;
            if ($producto->version_vigente_id !== null) {
                /** @var VersionProducto $anterior */
                $anterior = VersionProducto::query()->whereKey($producto->version_vigente_id)->lockForUpdate()->firstOrFail();
                if ($anterior->vigente_hasta === null) {
                    $anterior->forceFill(['vigente_hasta' => $ahora])->save();
                }
            }

            $v->forceFill([
                'estado' => EstadoVersion::Publicada,
                'vigente_desde' => $ahora,
                'publicada_en' => $ahora,
                'publicada_por' => $usuario->id,
                'aprobada_por' => $aprobador,
            ])->save();

            $estadoAnterior = $producto->estado;
            $producto->forceFill([
                'version_vigente_id' => $v->id,
                'estado' => $producto->estado === EstadoProducto::Borrador ? EstadoProducto::Activo : $producto->estado,
            ])->save();

            $this->auditoria->registrar('productos.version.publicada', $v, ['estado' => EstadoVersion::Borrador->value], [
                'estado' => EstadoVersion::Publicada->value,
                'numero_version' => $v->numero_version,
                'vigente_desde' => $ahora->toIso8601String(),
                'version_anterior_uuid' => $anterior?->uuid,
                'estado_producto' => $producto->estado->value,
            ], ['aprobada_por' => $aprobador, 'solicitada_por' => $v->publicacion_solicitada_por, 'estado_producto_anterior' => $estadoAnterior->value]);

            $this->outbox->registrar('productos.version_publicada', 'version_producto', $v->id, [
                'producto_uuid' => $producto->uuid,
                'version_uuid' => $v->uuid,
                'numero_version' => $v->numero_version,
                'version_anterior_uuid' => $anterior?->uuid,
                'vigente_desde' => $ahora->toIso8601String(),
            ]);

            return $v;
        });
    }
}
