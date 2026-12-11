<?php

use App\Dominios\Gastos\Servicios\ConsultasGastos;
use App\Dominios\Reportes\Enums\EstadoSolicitudReporte as E;
use App\Dominios\Reportes\Enums\FormatoReporte as F;
use App\Dominios\Reportes\Excepciones\ErrorReportes;
use App\Dominios\Reportes\Modelos\SolicitudReporte;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\ServicioSolicitudesReporte;
use App\Models\User;
use App\Nucleo\Documentos\GeneradorPdf;
use App\Nucleo\Documentos\GeneradorPdfFalso;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Reportes\Soporte\DefinicionPrueba;
use Tests\Feature\Reportes\Soporte\EscenarioReportes as R;

beforeEach(function () {
    $this->empresa = R::empresa(['nombre_comercial' => 'Financiera Ejemplo']);
    R::compartirConexionReportes();
    R::registrarDefinicion(DefinicionPrueba::class);
    config(['filesystems.default' => 'local']);
    Storage::fake('local');
    $this->usuario = usuarioConPermisos($this->empresa, [Permisos::REPORTE_GASTOS_DETALLADO, Permisos::REPORTE_GASTOS_LENDUS, Permisos::SOLICITUD_VER_PROPIAS]);
});

/**
 * @param  array<string, mixed>  $parametros
 * @param  array<string, mixed>|null  $diseno
 */
function generarReporte(User $usuario, array $parametros, F $formato = F::Xlsx, ?array $diseno = null, string $tipo = 'prueba_series'): SolicitudReporte
{
    // Cola sync: el trabajo corre al confirmar la transacción de solicitar().
    return app(ServicioSolicitudesReporte::class)->solicitar($usuario, $tipo, $parametros, $formato, null, $diseno)->fresh();
}

it('genera un XLSX de 5,000 filas en streaming con memoria acotada, números tipados y ruta por empresa', function () {
    gc_collect_cycles();
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $s = generarReporte($this->usuario, ['filas' => 5000]);
    $pico = memory_get_peak_usage() - $base;

    expect($s->estado)->toBe(E::Completado)
        ->and($s->procesados)->toBe(5000)
        ->and($s->total)->toBe(5000)
        ->and($s->archivo_ruta)->toStartWith('empresas/'.$this->empresa->uuid.'/reportes/')
        ->and($s->archivo_ruta)->toEndWith($s->uuid.'.xlsx')
        ->and($pico)->toBeLessThan(48 * 1024 * 1024);

    $contenido = Storage::disk('local')->get($s->archivo_ruta);
    expect(hash('sha256', $contenido))->toBe($s->archivo_sha256);
    $hojas = R::leerXlsx($contenido);
    $filas = $hojas['Prueba series'] ?? array_values($hojas)[0];
    $encabezado = array_search(['Número', 'Sucursal', 'Caja', 'Concepto', 'Monto', 'Fecha'], $filas, true);
    expect($encabezado)->not->toBeFalse();
    $datos = array_values(array_filter(array_slice($filas, $encabezado + 1), fn ($f) => is_int($f[0] ?? null)));
    expect($datos)->toHaveCount(5000)
        ->and($datos[1][4])->toBe(2.2)               // 2 × 1.10 como número, no texto
        ->and($datos[4999][4])->toEqual(5500)
        ->and(array_keys($hojas))->toContain('Filtros');
});

it('actualiza el progreso cada N filas', function () {
    config(['corelana.reportes.progreso_cada' => 1000]);
    $actualizaciones = 0;
    DB::listen(function (QueryExecuted $q) use (&$actualizaciones) {
        if (str_starts_with($q->sql, 'update "solicitudes_reporte" set "procesados"')) {
            $actualizaciones++;
        }
    });
    $s = generarReporte($this->usuario, ['filas' => 5000]);

    expect($actualizaciones)->toBe(6) // 1000, 2000, 3000, 4000, 5000 + final
        ->and($s->porcentaje())->toBe(100.0);
});

it('escapa la inyección de fórmulas en XLSX y CSV', function () {
    $x = generarReporte($this->usuario, ['filas' => 3]);
    $filas = array_values(R::leerXlsx(Storage::disk('local')->get($x->archivo_ruta)))[0];
    $fila1 = collect($filas)->first(fn ($f) => ($f[0] ?? null) === 1);
    expect($fila1[3])->toBe("'=HYPERLINK(\"http://x\")");

    $c = generarReporte($this->usuario, ['filas' => 3], F::Csv);
    expect(Storage::disk('local')->get($c->archivo_ruta))->toContain("'=HYPERLINK")
        ->not->toMatch('/[,;]=HYPERLINK/');
});

it('lee los datos solo de la conexión de reportes (réplica)', function () {
    $conexiones = [];
    DB::listen(function (QueryExecuted $q) use (&$conexiones) {
        if (str_contains($q->sql, 'FETCH') || str_contains($q->sql, 'generate_series')) {
            $conexiones[] = $q->connectionName;
        }
    });
    generarReporte($this->usuario, ['filas' => 2500]);

    expect($conexiones)->not->toBeEmpty()
        ->and(array_unique($conexiones))->toBe(['reportes']);
});

/*
| Diseño: columnas [sucursal, monto renombrado «Importe», n], agrupado por sucursal (a mano, n = 1..6, monto = n × 1.10):
|  S0: n 3, 6 → 3.30 + 6.60 = 9.90   S1: n 1, 4 → 1.10 + 4.40 = 5.50   S2: n 2, 5 → 2.20 + 5.50 = 7.70   Total 23.10
*/
it('aplica el diseño personalizado: subconjunto, orden, renombre, agrupación con subtotales y total', function () {
    $diseno = ['columnas' => ['sucursal', ['clave' => 'monto', 'titulo' => 'Importe'], 'n'], 'agrupar' => ['sucursal'], 'orden' => [['n', 'asc']]];
    $s = generarReporte($this->usuario, ['filas' => 6], F::Xlsx, $diseno);
    $filas = array_values(R::leerXlsx(Storage::disk('local')->get($s->archivo_ruta)))[0];

    expect($filas)->toContain(['Sucursal', 'Importe', 'Número']);
    $texto = array_map(fn ($f) => implode('|', array_map(fn ($v) => is_float($v) ? number_format($v, 2, '.', '') : (string) $v, $f)), $filas);
    $desde = array_search('Sucursal|Importe|Número', $texto, true);
    $cuerpo = array_values(array_filter(array_slice($texto, $desde + 1), fn ($t) => trim($t, '|') !== ''));
    $cuerpo = array_map(fn ($t) => rtrim($t, '|'), $cuerpo);

    expect($cuerpo)->toBe([
        'Sucursal: S0', 'S0|3.30|3', 'S0|6.60|6', 'Subtotal Sucursal: S0 (2)|9.90',
        'Sucursal: S1', 'S1|1.10|1', 'S1|4.40|4', 'Subtotal Sucursal: S1 (2)|5.50',
        'Sucursal: S2', 'S2|2.20|2', 'S2|5.50|5', 'Subtotal Sucursal: S2 (2)|7.70',
        'Total general (6)|23.10',
    ]);
});

it('genera PDF con Browsershot (fake) usando la plantilla, marca, subtotales y límite de filas', function () {
    $pdf = new GeneradorPdfFalso;
    app()->instance(GeneradorPdf::class, $pdf);
    $diseno = ['columnas' => ['sucursal', 'monto'], 'agrupar' => ['sucursal'], 'pdf' => ['titulo' => 'Mi reporte', 'orientacion' => 'vertical', 'papel' => 'A4']];
    $s = generarReporte($this->usuario, ['filas' => 6], F::Pdf, $diseno);

    expect($s->estado)->toBe(E::Completado)
        ->and(Storage::disk('local')->get($s->archivo_ruta))->toStartWith('%PDF')
        ->and($pdf->ultimaLlamada()['vista'])->toBe('pdf.reportes.tabla')
        ->and($pdf->ultimaLlamada()['opciones']->formato)->toBe('A4')
        ->and($pdf->ultimaLlamada()['opciones']->horizontal)->toBeFalse()
        ->and($pdf->ultimaLlamada()['html'])->toContain('Mi reporte', 'Financiera Ejemplo', 'Subtotal Sucursal: S0', '9.90', 'Total general', '23.10');

    config(['corelana.reportes.limite_filas_pdf' => 10]);
    $grande = generarReporte($this->usuario, ['filas' => 20], F::Pdf);
    expect($grande->estado)->toBe(E::Fallido)
        ->and($grande->error)->toContain('Excel');
});

it('la exportación Gastos compatible Lendus conserva los encabezados exactos y en orden', function () {
    $s = generarReporte($this->usuario, ['desde' => '2026-12-01', 'hasta' => '2026-12-31'], F::Xlsx, null, 'gastos_lendus');
    expect($s->error)->toBeNull();
    expect($s->estado)->toBe(E::Completado);
    $hojas = R::leerXlsx(Storage::disk('local')->get($s->archivo_ruta));
    expect(array_keys($hojas))->toBe(['Gastos']);
    $encabezado = collect($hojas['Gastos'])->first(fn ($f) => ($f[0] ?? null) === 'Empleado');
    expect(array_slice($encabezado, 0, 13))->toBe(ConsultasGastos::ENCABEZADOS_LENDUS);

    // El layout Lendus es fijo: no admite diseños.
    expect(fn () => generarReporte($this->usuario, ['desde' => '2026-12-01', 'hasta' => '2026-12-31'], F::Xlsx, ['columnas' => ['Empleado']], 'gastos_lendus'))
        ->toThrow(ErrorReportes::class);
});
