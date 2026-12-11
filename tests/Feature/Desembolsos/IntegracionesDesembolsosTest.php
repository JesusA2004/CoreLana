<?php

use App\Dominios\Desembolsos\Escuchas\RegistrarConciliacionDesembolsos;
use App\Dominios\Desembolsos\Modelos\ConciliacionDesembolso;
use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Reportes\FuenteCorteDesembolsos;
use App\Dominios\Desembolsos\Servicios\FuenteColocacionDesembolsos;
use App\Dominios\Desembolsos\Servicios\FuenteDesembolsosConciliables;
use App\Dominios\Desembolsos\Servicios\GeneradorDocumentosDesembolso;
use App\Dominios\Desembolsos\Servicios\ServicioDesembolsos;
use App\Dominios\Desembolsos\Servicios\ServicioDispersion;
use App\Dominios\Reportes\Contratos\FuenteColocacionLendus;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Lendus\LayoutsLendus;
use App\Dominios\Tesoreria\Contratos\FuenteOperacionesConciliables;
use App\Nucleo\Documentos\DocumentoGenerado;
use App\Nucleo\Outbox\EventoOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararDesembolsos($this);
});

function contextoColocacion(array $c, bool $pii = true, array $parametros = ['desde' => '2026-01-01', 'hasta' => '2026-01-31']): ContextoReporte
{
    return new ContextoReporte($c['empresa']->id, $c['usuario']->id, $parametros, (string) config('database.default'), null, [], $pii, 'America/Mexico_City');
}

it('produce la fila de Colocación compatible Lendus con las 73 columnas + extras', function () {
    $s = autorizada($this->c);
    $r = app(ServicioDesembolsos::class)->ejecutarEfectivo($s, $this->c['cajero'], claveIdempotencia(), $this->c['caja']->uuid);

    $fuente = app(FuenteColocacionLendus::class);
    expect($fuente)->toBeInstanceOf(FuenteColocacionDesembolsos::class);
    $filas = iterator_to_array($fuente->filas(contextoColocacion($this->c)), false);
    expect($filas)->toHaveCount(1)->and($fuente->contar(contextoColocacion($this->c)))->toBe(1);
    $f = $filas[0];

    expect(array_keys($f))->toBe(array_map(fn ($col) => $col->clave, LayoutsLendus::colocacion()));
    $credito = creditoDe($s)->refresh();
    expect($f['Contrato'])->toBe($credito->numero_contrato)
        ->and($f['Monto desembolsado'])->toBe('10000.00')
        ->and($f['$ Desembolsado'])->toBe('9650.00')
        ->and($f['Apertura'])->toBe('200.00')
        ->and($f['Seguro'])->toBe('150.00')
        ->and($f['Garantia'])->toBe('0.00')
        ->and($f['Descuentos por refinanciamiento'])->toBe('0.00')
        ->and($f['Origen crédito'])->toBe('DESEMBOLSO')
        ->and($f['Periodicidad'])->toBe('MENSUAL')
        ->and($f['No. Pagos'])->toBe(12)
        ->and($f['Cuota'])->toBe('888.49')
        // Interés del plan: 12 × 888.49 = 10,661.88 menos ajuste de la última cuota; se compara contra Σ conceptos.
        ->and($f['Adeudo Total'])->toBe(bcadd('10000.00', $f['Interés'], 2))
        ->and($f['Fecha desembolso'])->toBe('2026-01-10')
        ->and($f['Fecha primer pago'])->toBe('2026-02-10')
        ->and($f['Método de desembolso'])->toBe('EFECTIVO')
        ->and($f['Dispersado'])->toBe('SI')
        ->and($f['Nombre del cliente'])->toBe(DB::table('personas')->where('id', $s->persona_id)->value('nombre_completo'))
        ->and($f['UUID crédito'])->toBe($credito->uuid)
        ->and($f['Fecha valor'])->toBe('2026-01-10')
        ->and($f['Extemporáneo'])->toBe('NO');

    // Pago por cada mil = cuota total ÷ monto × 1000 = 888.49 / 10,000 × 1000 = 88.849
    expect($f['Pago por cada mil'])->toBe('88.8490');

    // Sin permiso de PII: nombres enmascarados.
    $sinPii = iterator_to_array($fuente->filas(contextoColocacion($this->c, false)), false)[0];
    expect($sinPii['Nombre del cliente'])->toStartWith('****')->and($sinPii['Teléfono'])->toBeNull();

    // Fuera de rango no hay filas.
    expect(iterator_to_array($fuente->filas(contextoColocacion($this->c, true, ['desde' => '2026-02-01', 'hasta' => '2026-02-28'])), false))->toBe([]);
});

it('expone los desembolsos bancarios a la conciliación de Tesorería y registra la conciliación', function () {
    $cuenta = cuentaBancariaDesembolsos();
    $s = autorizadaSpei($this->c, [], $cuenta);
    $r = app(ServicioDispersion::class)->ejecutarSpei($s, $this->c['cajero'], claveIdempotencia());

    $fuentes = collect(app()->tagged(FuenteOperacionesConciliables::ETIQUETA))->filter(fn ($f) => $f instanceof FuenteDesembolsosConciliables);
    expect($fuentes)->toHaveCount(1);
    $fuente = $fuentes->first();
    $candidatas = iterator_to_array($fuente->candidatas($cuenta->id, CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-01-31')), false);
    expect($candidatas)->toHaveCount(1)
        ->and((string) $candidatas[0]->monto)->toBe('9650.00')
        ->and($candidatas[0]->uuid)->toBe($r->desembolsoUuid)
        ->and($candidatas[0]->referencia)->toBe($r->claveRastreo)
        ->and($fuente->buscar('desembolso', $r->desembolsoUuid)?->uuid)->toBe($r->desembolsoUuid);

    $conciliacion = (string) Str::uuid7();
    DB::table('conciliaciones_bancarias')->insert(['uuid' => $conciliacion, 'empresa_id' => $this->c['empresa']->id, 'cuenta_bancaria_id' => $cuenta->id, 'estado' => 'conciliado', 'metodo' => 'manual', 'total_movimientos' => '9650.00', 'total_operaciones' => '9650.00', 'created_at' => now(), 'updated_at' => now()]);
    $escucha = app(RegistrarConciliacionDesembolsos::class);
    $evento = new EventoOutbox((string) Str::uuid7(), $this->c['empresa']->id, 'tesoreria.movimiento_conciliado', 'conciliacion_bancaria', 1, [
        'conciliacion_uuid' => $conciliacion, 'metodo' => 'manual', 'movimientos' => [['uuid' => (string) Str::uuid7(), 'monto' => '9650.00', 'fecha_valor' => '2026-01-10']],
        'operaciones' => [['tipo' => 'desembolso', 'uuid' => $r->desembolsoUuid, 'monto' => '9650.00']],
    ], null);
    $escucha->handle($evento);
    $escucha->handle($evento);
    expect(ConciliacionDesembolso::query()->where('activa', true)->count())->toBe(1);

    $escucha->handle(new EventoOutbox((string) Str::uuid7(), $this->c['empresa']->id, 'tesoreria.conciliacion_deshecha', 'conciliacion_bancaria', 1, [
        'conciliacion_uuid' => $conciliacion, 'operaciones' => [['tipo' => 'desembolso', 'uuid' => $r->desembolsoUuid]],
    ], null));
    expect(ConciliacionDesembolso::query()->sole()->activa)->toBeFalse();
});

it('asigna los desembolsos al corte de cartera una sola vez', function () {
    $s = autorizada($this->c);
    $r = app(ServicioDesembolsos::class)->ejecutarEfectivo($s, $this->c['cajero'], claveIdempotencia(), $this->c['caja']->uuid);
    $fuente = new FuenteCorteDesembolsos;

    $corte = corteAbiertoPrueba($this->c['empresa']->id, 'cartera');
    $siguiente = corteAbiertoPrueba($this->c['empresa']->id, 'caja');

    expect($fuente->asignarCorte($this->c['empresa']->id, $corte, CarbonImmutable::now()->addMinute()))->toBe(1)
        ->and($fuente->asignarCorte($this->c['empresa']->id, $siguiente, CarbonImmutable::now()->addMinute()))->toBe(0)
        ->and(Desembolso::query()->where('uuid', $r->desembolsoUuid)->value('corte_id'))->toBe($corte);
});

it('genera el comprobante (número y letra) y la tabla de amortización definitiva, una vez cada uno', function () {
    $s = autorizada($this->c);
    $r = app(ServicioDesembolsos::class)->ejecutarEfectivo($s, $this->c['cajero'], claveIdempotencia(), $this->c['caja']->uuid);
    $d = Desembolso::query()->where('uuid', $r->desembolsoUuid)->firstOrFail();
    $g = app(GeneradorDocumentosDesembolso::class);

    $datos = $g->datosComprobante($d);
    expect($datos['neto'])->toBe('$9,650.00')
        ->and($datos['neto_letra'])->toBe('NUEVE MIL SEISCIENTOS CINCUENTA PESOS 00/100 M.N.')
        ->and($datos['monto_credito_letra'])->toBe('DIEZ MIL PESOS 00/100 M.N.')
        ->and(array_column($datos['descuentos'], 'total'))->toBe(['$200.00', '$150.00']);

    $a = $g->comprobante($d, $this->c['cajero']);
    $b = $g->comprobante($d, $this->c['cajero']);
    expect($b->id)->toBe($a->id)->and($a->tipo)->toBe('comprobante_desembolso');

    $tabla = $g->datosTabla($d);
    expect($tabla['renglones'])->toHaveCount(12)
        ->and($tabla['renglones'][0]['fecha'])->toBe('2026-02-10')
        ->and($tabla['totales']['capital'])->toBe('$10,000.00');
    $g->tablaAmortizacion($d, $this->c['cajero']);
    expect(DocumentoGenerado::query()->where('referencia_id', $d->id)->where('referencia_tipo', $d->getMorphClass())->pluck('tipo')->sort()->values()->all())->toBe(['comprobante_desembolso', 'tabla_amortizacion_definitiva']);
});
