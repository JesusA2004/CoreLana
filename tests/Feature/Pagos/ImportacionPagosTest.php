<?php

use App\Dominios\Pagos\Enums\EstadoImportacionPago;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Modelos\FilaImportacionPago;
use App\Dominios\Pagos\Modelos\ImportacionPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Servicios\ServicioImportacionPagos;
use Carbon\Carbon;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararPagos($this);
    $this->credito = creditoActivo($this->c, '2026-01-15');
    Carbon::setTestNow('2026-02-16 10:00:00');
});

/** @param list<list<string>> $filas */
function csvNomina(array $filas): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'nomina').'.csv';
    $f = fopen($ruta, 'wb');
    fputcsv($f, ['numero_contrato', 'monto', 'fecha'], ',', '"', '');
    foreach ($filas as $fila) {
        fputcsv($f, $fila, ',', '"', '');
    }
    fclose($f);

    return $ruta;
}

it('importación de nómina: vista previa con errores, lotes con progreso, filas sin contrato a revisión e idempotencia al re-subir', function () {
    $contrato = $this->credito->numero_contrato;
    $ruta = csvNomina([
        [$contrato, '888.49', '2026-02-15'],     // válida: cuota 1 exacta
        ['NO-EXISTE-77', '300.00', '15/02/2026'], // contrato desconocido → pago en revisión
        [$contrato, '12.345', '2026-02-15'],     // 3 decimales → error, sin pago
        [$contrato, '100.00', '31/02/2026'],     // fecha imposible → error, sin pago
    ]);
    $servicio = app(ServicioImportacionPagos::class);

    $importacion = $servicio->previsualizar($ruta, 'nomina_febrero.csv', $this->c['usuario']);
    expect($importacion->estado)->toBe(EstadoImportacionPago::Validada)
        ->and($importacion->total_filas)->toBe(4)
        ->and($importacion->filas_validas)->toBe(1)
        ->and($importacion->filas_invalidas)->toBe(3)
        ->and((string) $importacion->monto_total)->toBe('1288.49') // 888.49 + 300.00 + 100.00 (la de 3 decimales no suma)
        ->and(Pago::query()->count())->toBe(0);
    expect(FilaImportacionPago::query()->where('importacion_id', $importacion->id)->orderBy('numero_fila')->pluck('errores')->all())
        ->toBe([null, ['contrato_no_encontrado'], ['monto_mas_de_dos_decimales'], ['fecha_invalida']]);

    // Re-subir el mismo archivo devuelve la misma importación.
    expect($servicio->previsualizar($ruta, 'copia.csv', $this->c['usuario'])->id)->toBe($importacion->id);

    $confirmada = $servicio->confirmar($importacion->uuid, $this->c['usuario']); // cola sync en pruebas
    expect($confirmada->estado)->toBe(EstadoImportacionPago::Terminada)
        ->and($confirmada->procesadas)->toBe(4)
        ->and($confirmada->aplicadas)->toBe(1)
        ->and($confirmada->en_revision)->toBe(1)
        ->and($confirmada->progreso())->toBe(100);

    $pagos = Pago::query()->orderBy('fila_importacion')->get();
    expect($pagos)->toHaveCount(2)
        ->and($pagos[0]->estado)->toBe(EstadoPago::Aplicado)
        ->and($pagos[0]->canal->value)->toBe('nomina')
        ->and((string) $pagos[0]->monto_aplicado)->toBe('888.49')
        ->and($pagos[1]->estado)->toBe(EstadoPago::EnRevision)
        ->and($pagos[1]->numero_contrato_capturado)->toBe('NO-EXISTE-77');

    // Confirmar otra vez o reprocesar un lote no duplica pagos (único por importación + fila).
    $servicio->confirmar($importacion->uuid, $this->c['usuario']);
    $servicio->procesarLote($importacion->id, FilaImportacionPago::query()->where('importacion_id', $importacion->id)->pluck('id')->map(fn ($v) => (int) $v)->all(), $this->c['usuario']);
    expect(Pago::query()->count())->toBe(2)->and(ImportacionPago::query()->sole()->procesadas)->toBe(4);
});

it('lee XLSX con montos numéricos sin perder centavos', function () {
    $ruta = tempnam(sys_get_temp_dir(), 'nomina').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($ruta);
    $writer->addRow(Row::fromValues(['numero_contrato', 'monto', 'fecha']));
    $writer->addRow(Row::fromValues([$this->credito->numero_contrato, 888.49, '2026-02-15']));
    $writer->close();

    $importacion = app(ServicioImportacionPagos::class)->previsualizar($ruta, 'nomina.xlsx', $this->c['usuario']);
    expect($importacion->filas_validas)->toBe(1)->and((string) $importacion->monto_total)->toBe('888.49')->and($importacion->formato)->toBe('xlsx');
});
