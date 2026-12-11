<?php

use App\Dominios\Tesoreria\Modelos\EstadoCuentaBancario;
use App\Dominios\Tesoreria\Modelos\LayoutEstadoCuenta;
use App\Dominios\Tesoreria\Modelos\MovimientoBancario;
use App\Dominios\Tesoreria\Servicios\ImportadorEstadoCuenta;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    Storage::fake();
    [$this->empresa, $this->usuario, $this->autorizador] = prepararTesoreria($this);
    $this->cuenta = cuentaPrueba();
    $this->layout = layoutCsv();
    $this->importador = app(ImportadorEstadoCuenta::class);
});

/*
| Estado de cuenta de marzo (cálculo a mano):
|   saldo inicial 10,000.00 (deducido: 11,500.50 − 1,500.50)
|   abonos 1,500.50 + 200.00 + 200.00 = 1,900.50 ; cargos 15.00
|   saldo final 10,000.00 + 1,900.50 − 15.00 = 11,885.50 (= saldo de la última línea)
*/
function filasMarzo(): array
{
    return [
        ['01/03/2026', 'DEPOSITO SPEI', 'REF123', '', '1,500.50', '11,500.50'],
        ['02/03/2026', 'COMISION', '', '15.00', '', '11,485.50'],
        ['02/03/2026', 'DEPOSITO EFECTIVO', '', '', '200.00', '11,685.50'],
        ['02/03/2026', 'DEPOSITO EFECTIVO', '', '', '200.00', '11,885.50'],
    ];
}

it('importa un CSV verificando saldos y totales', function () {
    $r = $this->importador->importar($this->cuenta, $this->layout, csvTemporal(filasMarzo()), 'marzo.csv', null, null, $this->usuario->id);
    $estado = $r['estado_cuenta'];

    expect($r['repetido'])->toBeFalse()
        ->and($estado->estado)->toBe('importado')
        ->and($estado->lineas_importadas)->toBe(4)
        ->and((string) $estado->saldo_inicial)->toBe('10000.00')
        ->and((string) $estado->saldo_final)->toBe('11885.50')
        ->and((string) $estado->total_abonos)->toBe('1900.50')
        ->and((string) $estado->total_cargos)->toBe('15.00')
        ->and($estado->reporte['saldos']['cuadra'])->toBeTrue()
        ->and(MovimientoBancario::query()->count())->toBe(4)
        ->and(MovimientoBancario::query()->where('referencia_normalizada', 'REF123')->value('abono')?->__toString())->toBe('1500.50');
    Storage::assertExists($estado->archivo_ruta);
    expect($estado->archivo_ruta)->toStartWith("empresas/{$this->empresa->uuid}/tesoreria/estados-cuenta/");
});

it('es idempotente: el mismo archivo no duplica y las líneas ya importadas se omiten', function () {
    $ruta = csvTemporal(filasMarzo());
    $primera = $this->importador->importar($this->cuenta, $this->layout, $ruta, 'marzo.csv');
    $segunda = $this->importador->importar($this->cuenta, $this->layout, $ruta, 'marzo-copia.csv');

    expect($segunda['repetido'])->toBeTrue()
        ->and($segunda['estado_cuenta']->id)->toBe($primera['estado_cuenta']->id)
        ->and(MovimientoBancario::query()->count())->toBe(4)
        ->and(EstadoCuentaBancario::query()->count())->toBe(1);

    // Archivo distinto que traslapa dos líneas ya importadas + una nueva.
    // Saldos: inicial 11,685.50 − 200 = 11,485.50; +200 +200 +100 = 11,985.50.
    $traslape = csvTemporal([
        ['02/03/2026', 'DEPOSITO EFECTIVO', '', '', '200.00', '11,685.50'],
        ['02/03/2026', 'DEPOSITO EFECTIVO', '', '', '200.00', '11,885.50'],
        ['03/03/2026', 'DEPOSITO', 'R-77', '', '100.00', '11,985.50'],
    ]);
    $tercera = $this->importador->importar($this->cuenta, $this->layout, $traslape, 'marzo-2.csv')['estado_cuenta'];

    expect($tercera->lineas_importadas)->toBe(1)
        ->and($tercera->lineas_duplicadas)->toBe(2)
        ->and(MovimientoBancario::query()->count())->toBe(5);
});

it('conserva movimientos idénticos legítimos dentro del mismo archivo', function () {
    $layout = layoutCsv(['mapeo' => ['fecha_operacion' => 0, 'concepto' => 1, 'referencia' => 2, 'cargo' => 3, 'abono' => 4]]);
    $ruta = csvTemporal([
        ['05/03/2026', 'DEPOSITO EFECTIVO', '', '', '50.00', ''],
        ['05/03/2026', 'DEPOSITO EFECTIVO', '', '', '50.00', ''],
    ]);

    $r = $this->importador->importar($this->cuenta, $layout, $ruta, 'x.csv')['estado_cuenta'];

    expect($r->lineas_importadas)->toBe(2)
        ->and($r->reporte['advertencias'])->not->toBeEmpty();
});

it('rechaza el archivo completo con líneas inválidas o saldos que no cuadran', function () {
    $invalido = csvTemporal([
        ['01/03/2026', 'DEPOSITO', '', '', '100.00', '100.00'],
        ['31/02/2026', 'MALA FECHA', '', '', '5.00', '105.00'],
        ['02/03/2026', 'AMBOS', '', '5.00', '5.00', '105.00'],
    ]);
    $r = $this->importador->importar($this->cuenta, $this->layout, $invalido, 'malo.csv')['estado_cuenta'];

    expect($r->estado)->toBe('rechazado')
        ->and($r->lineas_invalidas)->toBe(2)
        ->and(collect($r->reporte['errores'])->pluck('linea')->all())->toBe([3, 4])
        ->and(MovimientoBancario::query()->count())->toBe(0);

    $descuadre = $this->importador->importar($this->cuenta, $this->layout, csvTemporal(filasMarzo()), 'marzo.csv', null, '99999.99')['estado_cuenta'];
    expect($descuadre->estado)->toBe('rechazado')
        ->and($descuadre->reporte['saldos']['cuadra'])->toBeFalse()
        ->and(MovimientoBancario::query()->count())->toBe(0);

    // Un archivo rechazado puede reintentarse (p. ej. con los saldos correctos).
    $ok = $this->importador->importar($this->cuenta, $this->layout, csvTemporal(filasMarzo()), 'marzo.csv')['estado_cuenta'];
    expect($ok->estado)->toBe('importado');
});

it('importa XLSX (fechas nativas, monto con signo) de forma idempotente', function () {
    $layout = LayoutEstadoCuenta::query()->create([
        'nombre' => 'XLSX banco', 'formato' => 'xlsx', 'filas_encabezado' => 1, 'formato_fecha' => 'Y-m-d',
        'separador_decimal' => '.', 'separador_miles' => ',',
        'mapeo' => ['fecha_operacion' => 0, 'concepto' => 1, 'referencia' => 2, 'monto' => 3],
    ]);
    $ruta = tempnam(sys_get_temp_dir(), 'edo').'.xlsx';
    $w = new Writer;
    $w->openToFile($ruta);
    $w->addRow(Row::fromValues(['Fecha', 'Concepto', 'Referencia', 'Importe']));
    $w->addRow(Row::fromValues([new DateTimeImmutable('2026-03-05'), 'DEPOSITO CLIENTE', 'R-9', 2500.75]));
    $w->addRow(Row::fromValues(['2026-03-06', 'PAGO PROVEEDOR', '', -300.25]));
    $w->addRow(Row::fromValues(['2026-03-06', 'INTERESES', '', 12]));
    $w->close();

    $primera = $this->importador->importar($this->cuenta, $layout, $ruta, 'marzo.xlsx', '0.00', '2212.50')['estado_cuenta'];
    $segunda = $this->importador->importar($this->cuenta, $layout, $ruta, 'marzo.xlsx', '0.00', '2212.50');

    $movs = MovimientoBancario::query()->orderBy('numero_linea')->get();
    expect($primera->estado)->toBe('importado')
        ->and($segunda['repetido'])->toBeTrue()
        ->and($movs)->toHaveCount(3)
        ->and((string) $movs[0]->abono)->toBe('2500.75')
        ->and($movs[0]->fecha_operacion->toDateString())->toBe('2026-03-05')
        ->and((string) $movs[1]->cargo)->toBe('300.25')
        ->and((string) $movs[2]->abono)->toBe('12.00');
});

it('importa por API con Idempotency-Key y repite la respuesta original', function () {
    $ruta = csvTemporal(filasMarzo());
    $archivo = fn () => new UploadedFile($ruta, 'marzo.csv', 'text/csv', null, true);
    $cuerpo = fn () => ['archivo' => $archivo(), 'cuenta' => $this->cuenta->uuid, 'layout' => $this->layout->uuid];

    $this->post('/api/v1/tesoreria/estados-cuenta', $cuerpo(), ['Accept' => 'application/json'])->assertStatus(428);

    $primera = $this->post('/api/v1/tesoreria/estados-cuenta', $cuerpo(), ['Accept' => 'application/json', 'Idempotency-Key' => 'imp-1'])
        ->assertCreated()->assertJsonPath('data.lineas_importadas', 4)->assertJsonPath('repetido', false);
    $segunda = $this->post('/api/v1/tesoreria/estados-cuenta', $cuerpo(), ['Accept' => 'application/json', 'Idempotency-Key' => 'imp-1'])
        ->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    expect($segunda->json('data.uuid'))->toBe($primera->json('data.uuid'))
        ->and(MovimientoBancario::query()->count())->toBe(4);

    // Otra clave, mismo archivo: deduplicado por hash de archivo.
    $this->post('/api/v1/tesoreria/estados-cuenta', $cuerpo(), ['Accept' => 'application/json', 'Idempotency-Key' => 'imp-2'])
        ->assertCreated()->assertJsonPath('repetido', true);
    expect(MovimientoBancario::query()->count())->toBe(4)
        ->and(DB::table('estados_cuenta_bancarios')->count())->toBe(1);
});
