<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Servicios;

use App\Dominios\Gastos\Enums\TipoComprobanteGasto;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Modelos\ComprobanteGasto;
use App\Dominios\Gastos\Modelos\Gasto;
use App\Dominios\Gastos\Modelos\ProveedorGasto;
use App\Dominios\Gastos\Permisos;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Servicios\HasherPii;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Documentos\AlmacenDocumentos;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Comprobantes de gasto: archivo en empresas/{uuid}/gastos/{gasto}/comprobantes/{sha256}.{ext} con su
 * SHA-256; los CFDI XML se analizan (LectorCfdi) y se cotejan con el gasto:
 *  - TipoDeComprobante I (ingreso), misma moneda y Total = total del gasto (exacto a 2 decimales);
 *  - RFC receptor = RFC de la empresa (si la empresa lo tiene registrado);
 *  - RFC emisor = RFC del proveedor del gasto (si tiene RFC), comparado por hash;
 *  - un folio fiscal (UUID) solo puede usarse una vez por empresa (índice único).
 */
final class ServicioComprobantesGasto
{
    public const TAMANO_MAXIMO = 10_485_760;

    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly LectorCfdi $lector,
        private readonly HasherPii $hasher,
        private readonly ContextoEmpresa $contexto,
    ) {}

    public function subir(Gasto $gasto, string $contenido, TipoComprobanteGasto $tipo, ?string $nombreOriginal, ?string $mime, User $actor): ComprobanteGasto
    {
        return DB::transaction(function () use ($gasto, $contenido, $tipo, $nombreOriginal, $mime, $actor) {
            $gasto = Gasto::query()->whereKey($gasto->id)->lockForUpdate()->firstOrFail();
            $this->autorizador->verificar($actor, Permisos::COMPROBANTE_SUBIR, $gasto->ambito());
            if (! $gasto->estado->admiteComprobantes()) {
                throw ErrorGasto::estadoInvalido($gasto->estado->value, 'adjuntar comprobantes a');
            }
            if ($contenido === '' || strlen($contenido) > self::TAMANO_MAXIMO) {
                throw new ErrorGasto('archivo_invalido', 'El archivo está vacío o excede 10 MB.');
            }
            $extension = strtolower(pathinfo((string) $nombreOriginal, PATHINFO_EXTENSION));
            if ($extension === '' || ! in_array($extension, $tipo->extensionesPermitidas(), true)) {
                throw new ErrorGasto('archivo_invalido', "Extensión no permitida para {$tipo->value}: ".implode(', ', $tipo->extensionesPermitidas()));
            }

            $hash = hash('sha256', $contenido);
            if (ComprobanteGasto::query()->where('gasto_id', $gasto->id)->where('hash_sha256', $hash)->exists()) {
                throw new ErrorGasto('comprobante_duplicado', 'Ese archivo ya está adjunto al gasto.', null, 409);
            }

            $atributos = [];
            if ($tipo === TipoComprobanteGasto::CfdiXml) {
                $atributos = $this->cotejarCfdi($gasto, $contenido);
            }

            $disco = (string) config('documentos.disco', 'local');
            $ruta = AlmacenDocumentos::ruta('gastos', $gasto->uuid, 'comprobantes', $hash.'.'.$extension);
            if (! Storage::disk($disco)->put($ruta, $contenido)) {
                throw new ErrorGasto('almacenamiento', 'No fue posible guardar el comprobante.');
            }
            DB::afterRollBack(fn () => Storage::disk($disco)->delete($ruta));

            try {
                $comprobante = ComprobanteGasto::query()->create($atributos + [
                    'gasto_id' => $gasto->id,
                    'tipo' => $tipo,
                    'disco' => $disco,
                    'ruta' => $ruta,
                    'nombre_original' => $nombreOriginal !== null ? mb_substr(basename($nombreOriginal), 0, 255) : null,
                    'mime' => $mime !== null ? mb_substr($mime, 0, 100) : null,
                    'tamano_bytes' => strlen($contenido),
                    'hash_sha256' => $hash,
                    'subido_por' => $actor->id,
                ]);
            } catch (Throwable $e) {
                Storage::disk($disco)->delete($ruta);
                throw $e;
            }

            $this->auditoria->registrar('gastos.comprobante.subir', $comprobante, null, [
                'gasto' => $gasto->uuid, 'tipo' => $tipo->value, 'hash' => $hash, 'uuid_fiscal' => $comprobante->uuid_fiscal,
            ]);

            return $comprobante;
        });
    }

    /**
     * @return array<string, mixed> atributos CFDI del comprobante
     */
    private function cotejarCfdi(Gasto $gasto, string $xml): array
    {
        $cfdi = $this->lector->leer($xml);
        $empresaId = $this->contexto->idRequerido();

        if ($cfdi['tipo_comprobante'] !== 'I') {
            throw new ErrorGasto('cfdi_tipo_invalido', "El CFDI debe ser de ingreso (I); se recibió {$cfdi['tipo_comprobante']}.");
        }
        if ($cfdi['moneda'] !== $gasto->moneda) {
            throw new ErrorGasto('cfdi_moneda_distinta', "El CFDI está en {$cfdi['moneda']} y el gasto en {$gasto->moneda}.");
        }
        if (! $cfdi['total']->isEqualTo($gasto->total)) {
            throw new ErrorGasto('cfdi_total_no_coincide', "El total del CFDI ({$cfdi['total']}) no coincide con el total del gasto ({$gasto->total}).", [
                'total_cfdi' => (string) $cfdi['total'], 'total_gasto' => (string) $gasto->total,
            ]);
        }
        $rfcEmpresa = Empresa::query()->whereKey($empresaId)->value('rfc');
        if (is_string($rfcEmpresa) && $rfcEmpresa !== '' && strtoupper($rfcEmpresa) !== $cfdi['rfc_receptor']) {
            throw new ErrorGasto('cfdi_receptor_distinto', 'El CFDI no está emitido a la empresa (RFC receptor distinto).');
        }
        $hashEmisor = $this->hasher->hash('rfc_proveedor', $cfdi['rfc_emisor'], $empresaId);
        if ($gasto->proveedor_id !== null) {
            $hashProveedor = ProveedorGasto::query()->whereKey($gasto->proveedor_id)->value('rfc_hash');
            if (is_string($hashProveedor) && ! hash_equals($hashProveedor, $hashEmisor)) {
                throw new ErrorGasto('cfdi_emisor_distinto', 'El RFC emisor del CFDI no corresponde al proveedor del gasto.');
            }
        }
        $usado = ComprobanteGasto::query()->where('uuid_fiscal', $cfdi['uuid'])->first();
        if ($usado !== null) {
            throw new ErrorGasto('cfdi_duplicado', 'El folio fiscal ya está registrado en otro gasto.', ['comprobante' => $usado->uuid], 409);
        }

        return [
            'uuid_fiscal' => $cfdi['uuid'],
            'version_cfdi' => $cfdi['version'],
            'rfc_emisor_cifrado' => $cfdi['rfc_emisor'],
            'rfc_emisor_hash' => $hashEmisor,
            'rfc_emisor_mascara' => ServicioCatalogosGasto::enmascararRfc($cfdi['rfc_emisor']),
            'nombre_emisor' => $cfdi['nombre_emisor'],
            'subtotal_cfdi' => $cfdi['subtotal'],
            'iva_cfdi' => $cfdi['iva'],
            'total_cfdi' => $cfdi['total'],
            'moneda_cfdi' => $cfdi['moneda'],
            'fecha_emision' => $cfdi['fecha'],
        ];
    }
}
