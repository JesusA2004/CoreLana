<?php

use App\Dominios\Pagos\Datos\DatosPagoCaja;
use App\Dominios\Pagos\Enums\EstadoLoteDocumentos;
use App\Dominios\Pagos\Modelos\DocumentoPago;
use App\Dominios\Pagos\Modelos\Recibo;
use App\Dominios\Pagos\Modelos\ReimpresionRecibo;
use App\Dominios\Pagos\Servicios\ServicioDocumentosPago;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Dominios\Pagos\Servicios\ServicioRecibos;
use App\Nucleo\Documentos\ErrorGeneracionPdf;
use App\Nucleo\Documentos\GeneradorPdfBrowsershot;
use App\Nucleo\Documentos\OpcionesPdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararPagos($this);
    $this->credito = creditoActivo($this->c, '2026-01-15');
    Carbon::setTestNow('2026-02-15 10:00:00');
    cajaAbiertaPagos($this->c);
    $this->pago = app(ServicioPagos::class)->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, '1234.56', $this->c['usuario']))->pago;
    $this->recibo = Recibo::query()->where('pago_id', $this->pago->id)->sole();
});

it('recibo oficial: PDF generado una vez con importe con letra, QR y reimpresión con marca de agua', function () {
    $recibos = app(ServicioRecibos::class);
    $pdf = $recibos->pdf($this->recibo); // la cola es sync: ya se generó al aplicar
    $recibo = $this->recibo->fresh();
    expect($pdf)->toStartWith('%PDF')
        ->and($recibo->pdf_sha256)->toBe(hash('sha256', $pdf))
        ->and(Storage::disk($recibo->pdf_disco)->exists($recibo->pdf_ruta))->toBeTrue()
        ->and($recibo->pdf_ruta)->toStartWith('empresas/'.$this->c['empresa']->uuid.'/pagos/recibos/');

    $html = collect($this->c['pdf']->llamadas)->firstWhere('vista', 'pdf.pagos.recibo')['html'];
    expect($html)->toContain('MIL DOSCIENTOS TREINTA Y CUATRO PESOS 56/100 M.N.')
        ->toContain($recibo->folio)->toContain('<svg')->toContain($this->credito->numero_contrato)
        ->not->toContain('REIMPRESIÓN');

    $r1 = $recibos->reimprimir($recibo, $this->c['usuario'], 'pdf', 'Cliente lo extravió');
    $r2 = $recibos->reimprimir($recibo, $this->c['usuario'], 'ticket');
    expect($r1['numero'])->toBe(1)->and($r2['numero'])->toBe(2)->and($r2['pdf'])->toBeNull()
        ->and($r2['comprobante']->aArreglo()['reimpresion']['numero'])->toBe(2)
        ->and(ReimpresionRecibo::query()->count())->toBe(2);
    expect($this->c['pdf']->ultimaLlamada()['html'])->toContain('REIMPRESIÓN 1');
    // El PDF original no cambia (inmutable).
    expect($recibo->fresh()->pdf_sha256)->toBe($recibo->pdf_sha256);
});

it('estado de cuenta e historial: datos del libro, caché por contenido y lote ZIP', function () {
    $docs = app(ServicioDocumentosPago::class);
    $datos = $docs->datosEstadoCuenta($this->credito, '2026-01-01', '2026-02-28');
    expect($datos['cuotas'])->toHaveCount(12)
        ->and($datos['cuotas'][0]['pagado'])->toBe('888.49')
        ->and($datos['cuotas'][1]['pagado'])->toBe('346.07') // 1,234.56 − 888.49 = 346.07 adelantado a la cuota 2
        ->and(end($datos['movimientos'])['abono'])->toBe('1234.56')
        ->and($datos['deposito'])->toHaveKeys(['referencia', 'banco', 'clabe_enmascarada'])
        ->and($datos['leyendas'])->not->toBeEmpty();

    $primero = $docs->pdf('estado_cuenta', $this->credito, '2026-01-01', '2026-02-28', $this->c['usuario']);
    $segundo = $docs->pdf('estado_cuenta', $this->credito, '2026-01-01', '2026-02-28', $this->c['usuario']);
    expect($primero['cache'])->toBeFalse()->and($segundo['cache'])->toBeTrue()->and($segundo['sha256'])->toBe($primero['sha256'])
        ->and(DocumentoPago::query()->count())->toBe(1);

    $historial = $docs->datosHistorial($this->credito);
    expect($historial['pagos'])->toHaveCount(1)->and($historial['total_pagado'])->toBe('1234.56');
    $docs->pdf('historial', $this->credito, null, null, $this->c['usuario']);
    $html = $this->c['pdf']->ultimaLlamada()['html'];
    expect($html)->toContain($this->pago->folio)->toContain('Historial de pagos');

    $lote = $docs->solicitarLote('estado_cuenta', [$this->credito->uuid], '2026-01-01', '2026-02-28', $this->c['usuario']);
    $lote->refresh();
    expect($lote->estado)->toBe(EstadoLoteDocumentos::Terminado)->and($lote->procesados)->toBe(1)
        ->and(Storage::disk($lote->disco)->exists($lote->ruta_zip))->toBeTrue();
});

it('genera un recibo PDF real con Chrome headless', function () {
    $datos = app(ServicioRecibos::class)->datosVista($this->recibo, null);
    try {
        $pdf = app(GeneradorPdfBrowsershot::class)->renderizar('pdf.pagos.recibo', $datos, OpcionesPdf::carta());
    } catch (ErrorGeneracionPdf $e) {
        $this->markTestSkipped('Chrome headless no disponible: '.mb_substr($e->getMessage(), 0, 200));
    }
    expect(substr($pdf, 0, 4))->toBe('%PDF')->and(strlen($pdf))->toBeGreaterThan(3000);
})->group('pdf-real');
