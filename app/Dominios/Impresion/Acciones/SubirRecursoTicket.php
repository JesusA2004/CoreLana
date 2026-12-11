<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Acciones;

use App\Dominios\Impresion\Enums\TipoRecurso;
use App\Dominios\Impresion\Excepciones\ErrorImpresion;
use App\Dominios\Impresion\Modelos\RecursoTicket;
use App\Dominios\Impresion\Servicios\RasterizadorImagen;
use App\Dominios\Impresion\Servicios\ValidadorDiseno;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Documentos\AlmacenDocumentos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sube un logotipo o fondo: valida tipo real (finfo), tamaño y dimensiones; rasteriza a
 * 1 bit al ancho pedido y guarda original + PBM bajo empresas/{uuid}/tickets/recursos/{uuid}/
 * con su SHA-256. Si la transacción revierte, los archivos se borran.
 */
final class SubirRecursoTicket
{
    private const EXTENSIONES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public function __construct(
        private readonly RasterizadorImagen $rasterizador,
        private readonly Auditoria $auditoria,
    ) {}

    public function ejecutar(string $bytes, string $nombre, TipoRecurso $tipo, int $anchoPapel, ?int $anchoPx, int $intensidad, ?int $usuarioId): RecursoTicket
    {
        $anchoPapelPx = ValidadorDiseno::ANCHO_PX[$anchoPapel] ?? throw new ErrorImpresion('ancho_invalido', 'El ancho de papel debe ser 58 u 80.');
        $anchoPx ??= $anchoPapelPx;
        if ($anchoPx < 8 || $anchoPx > $anchoPapelPx) {
            throw new ErrorImpresion('ancho_invalido', "El ancho de la imagen debe estar entre 8 y $anchoPapelPx px.");
        }
        if (strlen($bytes) > RasterizadorImagen::MAX_BYTES) {
            throw new ErrorImpresion('imagen_muy_grande', 'La imagen excede 2 MB.');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! in_array($mime, RasterizadorImagen::MIMES, true)) {
            throw new ErrorImpresion('imagen_tipo_no_permitido', 'Solo se aceptan imágenes PNG, JPEG o WebP.');
        }
        $dim = $this->rasterizador->dimensiones($bytes);
        if (max($dim['ancho'], $dim['alto']) > RasterizadorImagen::MAX_LADO_ORIGINAL || min($dim['ancho'], $dim['alto']) < RasterizadorImagen::MIN_LADO_ORIGINAL) {
            throw new ErrorImpresion('imagen_dimensiones', 'La imagen debe medir entre 8 y 4000 px por lado.');
        }

        $raster = $this->rasterizador->rasterizar($bytes, $anchoPx, $intensidad);

        $uuid = (string) Str::uuid7();
        $disco = (string) config('documentos.disco', 'local');
        $rutaOriginal = AlmacenDocumentos::ruta('tickets', 'recursos', $uuid, 'original.'.self::EXTENSIONES[$mime]);
        $rutaRaster = AlmacenDocumentos::ruta('tickets', 'recursos', $uuid, 'raster.pbm');

        return DB::transaction(function () use ($bytes, $nombre, $tipo, $anchoPapel, $intensidad, $usuarioId, $mime, $dim, $raster, $uuid, $disco, $rutaOriginal, $rutaRaster): RecursoTicket {
            $almacen = Storage::disk($disco);
            if (! $almacen->put($rutaOriginal, $bytes) || ! $almacen->put($rutaRaster, $raster['pbm'])) {
                $almacen->delete([$rutaOriginal, $rutaRaster]);
                throw new ErrorImpresion('almacenamiento', 'No fue posible guardar la imagen.');
            }
            DB::afterRollBack(fn () => $almacen->delete([$rutaOriginal, $rutaRaster]));

            try {
                $recurso = new RecursoTicket([
                    'nombre' => $nombre,
                    'tipo' => $tipo,
                    'ancho_papel' => $anchoPapel,
                    'disco' => $disco,
                    'ruta_original' => $rutaOriginal,
                    'ruta_raster' => $rutaRaster,
                    'mime' => $mime,
                    'tamano_bytes' => strlen($bytes),
                    'ancho_original' => $dim['ancho'],
                    'alto_original' => $dim['alto'],
                    'ancho_px' => $raster['ancho'],
                    'alto_px' => $raster['alto'],
                    'intensidad' => $intensidad,
                    'sha256_original' => hash('sha256', $bytes),
                    'sha256_raster' => hash('sha256', $raster['pbm']),
                    'subido_por' => $usuarioId,
                ]);
                $recurso->uuid = $uuid;
                $recurso->save();
            } catch (Throwable $e) {
                $almacen->delete([$rutaOriginal, $rutaRaster]);
                throw $e;
            }

            $this->auditoria->registrar('impresion.recurso.subido', $recurso, null, [
                'tipo' => $tipo->value, 'ancho_px' => $recurso->ancho_px, 'alto_px' => $recurso->alto_px,
                'intensidad' => $intensidad, 'sha256_original' => $recurso->sha256_original,
            ]);

            return $recurso;
        });
    }
}
