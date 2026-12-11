<?php

use App\Dominios\Originacion\Catalogos;
use App\Nucleo\Documentos\EncabezadoDocumento;
use App\Nucleo\Documentos\ErrorGeneracionPdf;
use App\Nucleo\Documentos\GeneradorPdfBrowsershot;
use App\Nucleo\Documentos\OpcionesPdf;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Integración REAL con Chrome headless (Browsershot). Se omite si no hay Chrome/Node:
|   npx puppeteer browsers install chrome-headless-shell
| Ejecutar solo este grupo: php artisan test --group=pdf-real
*/
it('genera un PDF real del contrato de ejemplo con Chrome headless', function () {
    prepararOriginacion($this);
    $leyenda = Catalogos::LEYENDA_PLANTILLA_EJEMPLO;
    $cuota = fn (int $n) => ['numero' => $n, 'fecha_vencimiento' => '2026-0'.min(9, $n + 1).'-15', 'capital' => '800.00', 'interes' => '88.49', 'iva_interes' => '0.00', 'conceptos' => '0.00', 'total' => '888.49', 'saldo_final' => '0.00'];
    $datos = EncabezadoDocumento::datos('Contrato de crédito', 'CT00000001', null, $leyenda) + [
        'contrato' => ['solicitud_folio' => 'S00000001', 'producto' => 'Crédito simple', 'sucursal' => 'Centro', 'numero_reca' => null],
        'titular' => ['nombre' => 'Titular de prueba'],
        'avales' => [],
        'condiciones' => [
            'monto' => '10000.00', 'desembolso_neto' => '10000.00', 'plazo' => 12, 'frecuencia' => 'mensual', 'tasa_anual' => '0.12',
            'tasa_moratoria_anual' => '0.18', 'cuota_nivelada' => '888.49', 'total_pagos' => '10661.86', 'cat_porcentaje' => '12.7',
            'fecha_desembolso_estimada' => '2026-01-15', 'nota_cat' => null, 'conceptos' => [],
            'total_capital' => '10000.00', 'total_interes' => '661.86', 'total_iva' => '0.00', 'total_conceptos' => '0.00',
            'tabla_preliminar' => array_map($cuota, range(1, 12)),
        ],
    ];

    try {
        $pdf = app(GeneradorPdfBrowsershot::class)->renderizar('pdf.contratos.ejemplo', $datos, OpcionesPdf::carta($leyenda));
    } catch (ErrorGeneracionPdf $e) {
        $this->markTestSkipped('Chrome headless no disponible: '.mb_substr($e->getMessage(), 0, 200));
    }

    expect(substr($pdf, 0, 4))->toBe('%PDF')->and(strlen($pdf))->toBeGreaterThan(5000);
})->group('pdf-real');
