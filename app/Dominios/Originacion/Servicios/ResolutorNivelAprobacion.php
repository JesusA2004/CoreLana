<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\Originacion\Catalogos;
use App\Dominios\Originacion\Datos\NivelAprobacion;
use App\Dominios\Productos\Modelos\NivelAutorizacionProducto;
use App\Dominios\Productos\Modelos\VersionProducto;
use Brick\Math\BigDecimal;

/**
 * Quién aprueba según el monto (configuración de la versión de producto de la solicitud):
 *
 *  1. niveles_autorizacion_producto: el nivel cuyo rango INCLUSIVO [monto_desde, monto_hasta]
 *     contiene el monto (monto_hasta NULL = sin tope) define instancia y aprobaciones requeridas.
 *  2. politicas_producto.monto_requiere_comite: si el monto lo alcanza, la instancia es comité
 *     aunque un nivel indique otra cosa.
 *  3. Sin niveles ni umbral: comité (falla cerrado).
 *
 * Instancia 'comite' = solo se aprueba por resolución de sesión de comité.
 */
final class ResolutorNivelAprobacion
{
    public function resolver(VersionProducto $v, BigDecimal $monto): NivelAprobacion
    {
        $v->loadMissing(['nivelesAutorizacion', 'politica']);

        /** @var NivelAutorizacionProducto|null $nivel */
        $nivel = $v->nivelesAutorizacion
            ->sortBy('nivel')
            ->first(fn (NivelAutorizacionProducto $n) => $monto->isGreaterThanOrEqualTo($n->monto_desde)
                && ($n->monto_hasta === null || $monto->isLessThanOrEqualTo($n->monto_hasta)));

        $umbral = $v->politica?->monto_requiere_comite;
        if ($umbral !== null && $monto->isGreaterThanOrEqualTo($umbral)) {
            return new NivelAprobacion(Catalogos::INSTANCIA_COMITE, $nivel?->nivel, 1, 'politica.monto_requiere_comite');
        }

        if ($nivel !== null) {
            return new NivelAprobacion($nivel->instancia, $nivel->nivel, $nivel->instancia === Catalogos::INSTANCIA_COMITE ? 1 : $nivel->aprobaciones_requeridas, 'niveles_autorizacion_producto');
        }

        if ($umbral !== null) {
            return new NivelAprobacion('gerente_sucursal', null, 1, 'politica.monto_requiere_comite');
        }

        return new NivelAprobacion(Catalogos::INSTANCIA_COMITE, null, 1, 'sin_configuracion');
    }
}
