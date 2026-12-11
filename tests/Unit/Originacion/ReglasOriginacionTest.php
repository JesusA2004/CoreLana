<?php

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\OperadorRegla;
use App\Dominios\Originacion\Servicios\AgendaComite;
use App\Dominios\Originacion\Servicios\EvaluadorCapacidadPago;
use App\Nucleo\Documentos\FormatoDocumento;
use App\Nucleo\Documentos\OpcionesPdf;
use Brick\Math\BigDecimal;

it('la tabla de transiciones incluye mesa de control, devolución y estados finales cerrados', function () {
    $t = EstadoSolicitud::tablaTransiciones();
    expect($t['captura'])->toBe(['en_mesa_control', 'cancelada', 'expirada'])
        ->and($t['en_mesa_control'])->toContain('en_investigacion', 'rechazada', 'devuelta_a_promotor')
        ->and($t['devuelta_a_promotor'])->toBe(['en_mesa_control', 'cancelada', 'expirada'])
        ->and($t['dictaminada'])->toContain('en_comite', 'aprobada', 'contrapropuesta', 'devuelta_a_promotor')
        ->and($t['aprobada'])->toBe(['contrato_generado', 'cancelada', 'expirada']);
    foreach (['rechazada', 'rechazada_por_cliente', 'cancelada', 'expirada', 'lista_para_desembolso'] as $final) {
        expect($t[$final])->toBe([]);
    }
    expect(EstadoSolicitud::Aprobada->evento())->toBe('originacion.aprobada');
});

it('decide el comité por quórum y mayoría absoluta de los convocados', function (int $n, int $q, int $f, int $c, int $a, ?string $esperado) {
    expect(AgendaComite::decision($n, $q, $f, $c, $a))->toBe($esperado);
})->with([
    'sin quórum' => [3, 2, 1, 0, 0, null],
    'mayoría absoluta' => [3, 2, 2, 0, 0, 'aprobada'],
    'empate posible' => [4, 2, 1, 1, 0, null],
    'mitad exacta no aprueba' => [4, 4, 2, 2, 0, 'rechazada'],
    'abstenciones cuentan para quórum' => [4, 3, 0, 2, 1, 'rechazada'],
    'aún puede aprobarse' => [5, 3, 2, 1, 0, null],
]);

it('evalúa operadores de reglas con decimales exactos', function () {
    $v = BigDecimal::of('0.20');
    expect(OperadorRegla::MenorOIgual->evaluar(BigDecimal::of('0.2000'), $v))->toBeTrue()
        ->and(OperadorRegla::Menor->evaluar(BigDecimal::of('0.20'), $v))->toBeFalse()
        ->and(OperadorRegla::Mayor->evaluar(BigDecimal::of('0.2000000001'), $v))->toBeTrue()
        ->and(OperadorRegla::Distinto->evaluar(BigDecimal::of('0.21'), $v))->toBeTrue();
});

it('calcula la capacidad de pago con la fórmula documentada (verificable a mano)', function () {
    $d = fn (string $x) => BigDecimal::of($x);
    $r = (new EvaluadorCapacidadPago)->evaluar([
        'ingreso_principal' => $d('12000.00'), 'otros_ingresos' => $d('0.00'), 'gastos_familiares' => $d('4000.00'),
        'renta_vivienda' => $d('0.00'), 'pagos_deudas' => $d('1000.00'), 'otros_egresos' => $d('0.00'),
    ], $d('400.00'), Frecuencia::Semanal, $d('0.30'), true);
    // cuota mensual = 400 × 52 / 12 = 1733.33; capacidad = 7000 × 0.30 = 2100.00
    expect((string) $r->cuotaMensual)->toBe('1733.33')
        ->and((string) $r->capacidadPago)->toBe('2100.00')
        ->and((string) $r->ingresoDisponible)->toBe('7000.00')
        ->and($r->cumple)->toBeTrue()
        ->and((string) $r->ratioCuotaIngreso)->toBe('0.247618571429');

    $sinDeudas = (new EvaluadorCapacidadPago)->evaluar([
        'ingreso_principal' => $d('3000.00'), 'otros_ingresos' => $d('0.00'), 'gastos_familiares' => $d('3500.00'),
        'renta_vivienda' => $d('0.00'), 'pagos_deudas' => $d('0.00'), 'otros_egresos' => $d('0.00'),
    ], $d('100.00'), Frecuencia::Mensual, $d('0.40'), false);
    expect($sinDeudas->cumple)->toBeFalse()->and($sinDeudas->ratioCuotaIngreso)->toBeNull()->and((string) $sinDeudas->capacidadPago)->toBe('0.00');
});

it('formatea cifras para PDF sin pasar por float', function () {
    expect(FormatoDocumento::moneda('1234567.895'))->toBe('$1,234,567.90')
        ->and(FormatoDocumento::numero('-1000'))->toBe('-1,000.00')
        ->and(FormatoDocumento::numero('999.994'))->toBe('999.99')
        ->and(FormatoDocumento::porcentaje('0.12'))->toBe('12.00 %')
        ->and(FormatoDocumento::moneda(null))->toBe('—');
});

it('el pie de página del PDF lleva la leyenda de plantilla de ejemplo y la numeración', function () {
    $o = OpcionesPdf::carta('Plantilla de ejemplo — requiere revisión legal');
    expect($o->pieEfectivo())->toContain('Plantilla de ejemplo')->toContain('pageNumber')->toContain('totalPages')
        ->and(OpcionesPdf::desdeArreglo($o->aArreglo()))->toEqual($o);
});
