<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\ConsultaBuro;
use App\Nucleo\Documentos\AlmacenDocumentos;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Respuesta cruda del buró cifrada en reposo (Crypt / APP_KEY, AES-256-CBC + MAC) en
 * empresas/{uuid}/buro/{AAAA}/{MM}/{consulta_uuid}.enc. Se registra el SHA-256 del contenido EN
 * CLARO para verificar integridad al descifrar. Si la transacción revierte, el archivo se borra.
 */
final class AlmacenReporteBuro
{
    /**
     * @return array{disco: string, ruta: string, sha256: string, bytes: int}
     */
    public function guardar(string $consultaUuid, string $contenido): array
    {
        $disco = ParametrosRiesgos::disco();
        $ruta = AlmacenDocumentos::ruta('buro', now()->format('Y'), now()->format('m'), $consultaUuid.'.enc');
        if (! Storage::disk($disco)->put($ruta, Crypt::encryptString($contenido))) {
            throw new RuntimeException('No fue posible guardar el reporte de buró.');
        }
        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(fn () => Storage::disk($disco)->delete($ruta));
        }

        return ['disco' => $disco, 'ruta' => $ruta, 'sha256' => hash('sha256', $contenido), 'bytes' => strlen($contenido)];
    }

    /** Descifra y verifica el hash; falla si el archivo falta, fue alterado o no descifra. */
    public function leer(ConsultaBuro $consulta): string
    {
        if ($consulta->reporte_ruta === null || $consulta->reporte_disco === null || $consulta->reporte_sha256 === null) {
            throw ErrorRiesgos::noEncontrado('reporte');
        }
        $cifrado = Storage::disk($consulta->reporte_disco)->get($consulta->reporte_ruta);
        if ($cifrado === null) {
            throw new ErrorRiesgos('reporte_no_disponible', 'El archivo del reporte no está disponible.', null, 409);
        }
        try {
            $contenido = Crypt::decryptString($cifrado);
        } catch (DecryptException) {
            throw new ErrorRiesgos('reporte_corrupto', 'El reporte no supera la verificación de integridad.', null, 409);
        }
        if (! hash_equals($consulta->reporte_sha256, hash('sha256', $contenido))) {
            throw new ErrorRiesgos('reporte_corrupto', 'El reporte no supera la verificación de integridad.', null, 409);
        }

        return $contenido;
    }
}
