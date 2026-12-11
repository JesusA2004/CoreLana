<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Enums;

/** Tipo de comprobante adjunto a un gasto. Solo cfdi_xml se analiza (CFDI 4.0 / 3.3). */
enum TipoComprobanteGasto: string
{
    case CfdiXml = 'cfdi_xml';
    case CfdiPdf = 'cfdi_pdf';
    case Ticket = 'ticket';
    case Foto = 'foto';
    case Otro = 'otro';

    /** @return list<string> */
    public function extensionesPermitidas(): array
    {
        return match ($this) {
            self::CfdiXml => ['xml'],
            self::CfdiPdf => ['pdf'],
            self::Ticket, self::Foto => ['jpg', 'jpeg', 'png', 'webp', 'pdf'],
            self::Otro => ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'xml'],
        };
    }
}
