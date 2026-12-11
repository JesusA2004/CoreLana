<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Servicios;

use App\Dominios\Impresion\Excepciones\ErrorImpresion;
use GdImage;

/**
 * Convierte una imagen (PNG/JPEG/WebP) a mapa de bits monocromo de 1 bit para impresora
 * térmica: escala al ancho pedido (GD, sin agrandar), compone la transparencia sobre
 * blanco, aplica la intensidad (marca de agua) y difumina con Floyd–Steinberg en
 * aritmética entera (determinista). Salida: PBM binario (P4), mismo empaquetado que
 * GS v 0 y que el motor TS (bit 7 = píxel izquierdo, 1 = negro).
 */
final class RasterizadorImagen
{
    public const MIMES = ['image/png', 'image/jpeg', 'image/webp'];

    public const MAX_BYTES = 2_097_152;

    public const MAX_LADO_ORIGINAL = 4000;

    public const MIN_LADO_ORIGINAL = 8;

    public const MAX_ALTO_RASTER = 2000;

    /**
     * @return array{ancho: int, alto: int}
     */
    public function dimensiones(string $bytes): array
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false) {
            throw new ErrorImpresion('imagen_invalida', 'El archivo no es una imagen válida.');
        }

        return ['ancho' => (int) $info[0], 'alto' => (int) $info[1]];
    }

    /**
     * @param  int  $intensidad  1–100: % de oscuridad conservada (100 = original; 15 = marca de agua tenue)
     * @return array{pbm: string, ancho: int, alto: int}
     */
    public function rasterizar(string $bytes, int $anchoObjetivo, int $intensidad = 100): array
    {
        if ($anchoObjetivo < 1 || $anchoObjetivo > 576) {
            throw new ErrorImpresion('ancho_invalido', 'El ancho del raster debe estar entre 1 y 576 px.');
        }
        $intensidad = max(1, min(100, $intensidad));

        $origen = @imagecreatefromstring($bytes);
        if (! $origen instanceof GdImage) {
            throw new ErrorImpresion('imagen_invalida', 'No fue posible leer la imagen.');
        }
        $anchoOrigen = imagesx($origen);
        $altoOrigen = imagesy($origen);

        $ancho = min($anchoObjetivo, $anchoOrigen);
        $alto = max(1, (int) round($altoOrigen * $ancho / $anchoOrigen));
        if ($alto > self::MAX_ALTO_RASTER) {
            throw new ErrorImpresion('imagen_muy_alta', 'La imagen escalada excede '.self::MAX_ALTO_RASTER.' px de alto.');
        }

        // Lienzo blanco opaco: la transparencia se compone sobre papel blanco.
        $lienzo = imagecreatetruecolor($ancho, $alto);
        imagealphablending($lienzo, true);
        imagefilledrectangle($lienzo, 0, 0, $ancho - 1, $alto - 1, (int) imagecolorallocate($lienzo, 255, 255, 255));
        imagecopyresampled($lienzo, $origen, 0, 0, 0, 0, $ancho, $alto, $anchoOrigen, $altoOrigen);
        imagedestroy($origen);

        // Gris entero 0–255 (BT.601) con intensidad: 255 − (255 − g)·intensidad/100.
        $gris = [];
        for ($y = 0; $y < $alto; $y++) {
            for ($x = 0; $x < $ancho; $x++) {
                $rgb = imagecolorat($lienzo, $x, $y);
                $g = intdiv(299 * (($rgb >> 16) & 0xFF) + 587 * (($rgb >> 8) & 0xFF) + 114 * ($rgb & 0xFF), 1000);
                $gris[$y * $ancho + $x] = 255 - intdiv((255 - $g) * $intensidad, 100);
            }
        }
        imagedestroy($lienzo);

        return ['pbm' => self::pbm($this->floydSteinberg($gris, $ancho, $alto), $ancho, $alto), 'ancho' => $ancho, 'alto' => $alto];
    }

    /**
     * Floyd–Steinberg (7/16, 3/16, 5/16, 1/16) con errores enteros escalados ×16.
     *
     * @param  array<int, int>  $gris
     * @return array<int, int> 1 = negro
     */
    public function floydSteinberg(array $gris, int $ancho, int $alto): array
    {
        // Valores ×16 para repartir el error sin fracciones.
        $v = array_map(static fn (int $g): int => $g * 16, $gris);
        $salida = [];
        for ($y = 0; $y < $alto; $y++) {
            for ($x = 0; $x < $ancho; $x++) {
                $i = $y * $ancho + $x;
                $viejo = $v[$i];
                $negro = $viejo < 128 * 16;
                $salida[$i] = $negro ? 1 : 0;
                $error = $viejo - ($negro ? 0 : 255 * 16);
                if ($x + 1 < $ancho) {
                    $v[$i + 1] += intdiv($error * 7, 16);
                }
                if ($y + 1 < $alto) {
                    if ($x > 0) {
                        $v[$i + $ancho - 1] += intdiv($error * 3, 16);
                    }
                    $v[$i + $ancho] += intdiv($error * 5, 16);
                    if ($x + 1 < $ancho) {
                        $v[$i + $ancho + 1] += intdiv($error, 16);
                    }
                }
            }
        }

        return $salida;
    }

    /**
     * @param  array<int, int>  $bits  1 = negro, fila por fila
     */
    public static function pbm(array $bits, int $ancho, int $alto): string
    {
        $bytesFila = intdiv($ancho + 7, 8);
        $datos = '';
        for ($y = 0; $y < $alto; $y++) {
            for ($b = 0; $b < $bytesFila; $b++) {
                $byte = 0;
                for ($k = 0; $k < 8; $k++) {
                    $x = $b * 8 + $k;
                    if ($x < $ancho && ($bits[$y * $ancho + $x] ?? 0) === 1) {
                        $byte |= 0x80 >> $k;
                    }
                }
                $datos .= chr($byte);
            }
        }

        return "P4\n{$ancho} {$alto}\n".$datos;
    }
}
