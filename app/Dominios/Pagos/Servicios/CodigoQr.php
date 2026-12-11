<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/** QR en SVG en línea (sin recursos externos) para los PDF. */
final class CodigoQr
{
    public static function svg(string $contenido, int $tamano = 132): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle($tamano, 1), new SvgImageBackEnd)))->writeString($contenido);

        // Sin la declaración XML para incrustarlo en HTML.
        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);
    }
}
