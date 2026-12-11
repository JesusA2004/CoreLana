<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Servicios;

use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Lectura de los campos básicos de un CFDI 4.0 (también acepta 3.3) con DOMDocument, sin red ni
 * entidades externas (se rechaza cualquier DOCTYPE). No valida el sello ni consulta al SAT: solo
 * extrae datos para cotejarlos con el gasto.
 *
 * @phpstan-type DatosCfdi array{version: string, uuid: string, rfc_emisor: string, nombre_emisor: string|null, rfc_receptor: string, subtotal: BigDecimal, iva: BigDecimal, total: BigDecimal, moneda: string, fecha: CarbonImmutable, tipo_comprobante: string}
 */
final class LectorCfdi
{
    private const NS = [
        '4.0' => 'http://www.sat.gob.mx/cfd/4',
        '3.3' => 'http://www.sat.gob.mx/cfd/3',
    ];

    private const NS_TFD = 'http://www.sat.gob.mx/TimbreFiscalDigital';

    /** Tamaño máximo aceptado de un XML de CFDI. */
    public const TAMANO_MAXIMO = 2_000_000;

    /**
     * @return DatosCfdi
     */
    public function leer(string $xml): array
    {
        if ($xml === '' || strlen($xml) > self::TAMANO_MAXIMO) {
            throw self::error('El XML del CFDI está vacío o excede el tamaño permitido.');
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw self::error('El XML del CFDI no puede declarar DOCTYPE ni entidades.');
        }

        $previo = libxml_use_internal_errors(true);
        try {
            $doc = new DOMDocument;
            $cargado = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
            libxml_clear_errors();
        } finally {
            libxml_use_internal_errors($previo);
        }
        if (! $cargado || ! $doc->documentElement instanceof DOMElement) {
            throw self::error('El archivo no es un XML válido.');
        }

        $raiz = $doc->documentElement;
        $version = $raiz->getAttribute('Version');
        $ns = self::NS[$version] ?? null;
        if ($ns === null || $raiz->namespaceURI !== $ns || $raiz->localName !== 'Comprobante') {
            throw self::error('El XML no es un CFDI 4.0/3.3 (cfdi:Comprobante).');
        }

        $xp = new DOMXPath($doc);
        $xp->registerNamespace('cfdi', $ns);
        $xp->registerNamespace('tfd', self::NS_TFD);

        $emisor = self::nodo($xp, '/cfdi:Comprobante/cfdi:Emisor');
        $receptor = self::nodo($xp, '/cfdi:Comprobante/cfdi:Receptor');
        $timbre = self::nodo($xp, '/cfdi:Comprobante/cfdi:Complemento/tfd:TimbreFiscalDigital');
        if ($emisor === null || $receptor === null) {
            throw self::error('El CFDI no tiene Emisor o Receptor.');
        }
        if ($timbre === null || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $timbre->getAttribute('UUID'))) {
            throw self::error('El CFDI no está timbrado (falta TimbreFiscalDigital con UUID).');
        }

        // IVA trasladado (Impuesto 002) del nodo Impuestos del comprobante (no de los conceptos).
        $iva = BigDecimal::zero()->toScale(2);
        foreach ($xp->query('/cfdi:Comprobante/cfdi:Impuestos/cfdi:Traslados/cfdi:Traslado') ?: [] as $traslado) {
            if ($traslado instanceof DOMElement && $traslado->getAttribute('Impuesto') === '002' && $traslado->hasAttribute('Importe')) {
                $iva = $iva->plus(self::monto($traslado->getAttribute('Importe'), 'Traslado/Importe'));
            }
        }

        $fecha = CarbonImmutable::createFromFormat('Y-m-d\TH:i:s', $raiz->getAttribute('Fecha'), 'America/Mexico_City');
        if ($fecha === null) {
            throw self::error('La fecha del CFDI no es válida.');
        }

        return [
            'version' => $version,
            'uuid' => strtolower($timbre->getAttribute('UUID')),
            'rfc_emisor' => strtoupper(trim($emisor->getAttribute('Rfc'))),
            'nombre_emisor' => $emisor->getAttribute('Nombre') !== '' ? mb_substr($emisor->getAttribute('Nombre'), 0, 300) : null,
            'rfc_receptor' => strtoupper(trim($receptor->getAttribute('Rfc'))),
            'subtotal' => self::monto($raiz->getAttribute('SubTotal'), 'SubTotal'),
            'iva' => $iva,
            'total' => self::monto($raiz->getAttribute('Total'), 'Total'),
            'moneda' => $raiz->getAttribute('Moneda') !== '' ? $raiz->getAttribute('Moneda') : 'MXN',
            'fecha' => $fecha,
            'tipo_comprobante' => $raiz->getAttribute('TipoDeComprobante'),
        ];
    }

    private static function nodo(DOMXPath $xp, string $ruta): ?DOMElement
    {
        $nodo = ($xp->query($ruta) ?: null)?->item(0);

        return $nodo instanceof DOMElement ? $nodo : null;
    }

    private static function monto(string $valor, string $campo): BigDecimal
    {
        if (! preg_match('/^\d{1,18}(\.\d{1,6})?$/', $valor)) {
            throw self::error("El importe {$campo} del CFDI no es válido.");
        }
        try {
            // El SAT admite hasta 6 decimales; se compara a 2 (moneda) con redondeo comercial.
            return Decimal::monto($valor);
        } catch (MathException) {
            throw self::error("El importe {$campo} del CFDI no es válido.");
        }
    }

    private static function error(string $mensaje): ErrorGasto
    {
        return new ErrorGasto('cfdi_invalido', $mensaje);
    }
}
