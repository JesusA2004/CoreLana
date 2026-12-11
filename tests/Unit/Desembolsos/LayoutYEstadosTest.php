<?php

use App\Dominios\Desembolsos\Datos\DatosDescuentoManual;
use App\Dominios\Desembolsos\Enums\EstadoSolicitudDesembolso as E;
use App\Dominios\Desembolsos\Enums\MetodoDesembolso;
use App\Dominios\Desembolsos\Enums\TipoDescuento;
use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Dominios\Desembolsos\Servicios\LayoutBancario;

it('genera el layout CSV y TXT con nombres limpios para SPEI', function () {
    $fila = ['referencia' => 'SD0001-1', 'clabe_beneficiario' => '012180001234567899', 'nombre_beneficiario' => 'José Núñez, "El Güero"', 'monto' => '9650.00', 'concepto' => 'Desembolso crédito', 'referencia_numerica' => '1'];
    $l = new LayoutBancario;

    expect($l->generar([$fila]))->toBe("referencia,clabe_beneficiario,nombre_beneficiario,monto,concepto,referencia_numerica\r\nSD0001-1,012180001234567899,\"JOSE NUNEZ, EL GUERO\",9650.00,DESEMBOLSO CREDITO,1\r\n")
        ->and($l->generar([$fila], 'txt'))->toBe("SD0001-1|012180001234567899|JOSE NUNEZ, EL GUERO|9650.00|DESEMBOLSO CREDITO|1\r\n");
    expect(fn () => $l->generar([$fila], 'xlsx'))->toThrow(ErrorDesembolso::class);
});

it('lee la confirmación del banco (CSV con encabezado y BOM, o TXT) y rechaza estados o fechas inválidas', function () {
    $l = new LayoutBancario;
    $filas = $l->leerConfirmacion("\xEF\xBB\xBFreferencia,estado,clave_rastreo,fecha,motivo\r\nSD1-1,LIQUIDADA,BNK1,2026-01-10,\r\nSD2-1,devuelta,,2026-01-10,Cuenta cancelada\r\n\r\n");
    expect($filas)->toBe([
        ['linea' => 2, 'referencia' => 'SD1-1', 'estado' => 'exitoso', 'clave_rastreo' => 'BNK1', 'fecha' => '2026-01-10', 'motivo' => null],
        ['linea' => 3, 'referencia' => 'SD2-1', 'estado' => 'rechazado', 'clave_rastreo' => null, 'fecha' => '2026-01-10', 'motivo' => 'Cuenta cancelada'],
    ]);
    expect(fn () => $l->leerConfirmacion('SD1-1|quiza|X|2026-01-10|'))->toThrow(ErrorDesembolso::class, 'no reconocido')
        ->and(fn () => $l->leerConfirmacion('SD1-1|liquidada|X|10/01/2026|'))->toThrow(ErrorDesembolso::class, 'fecha');
});

it('declara transiciones explícitas de la solicitud', function () {
    expect(E::Pendiente->siguientes())->toBe([E::Autorizada, E::Cancelada])
        ->and(E::Pendiente->puedeIrA(E::Ejecutada))->toBeFalse()
        ->and(E::EnProceso->puedeIrA(E::Ejecutada))->toBeTrue()
        ->and(E::Fallida->puedeIrA(E::Reintentada))->toBeTrue()
        ->and(E::Ejecutada->esFinal())->toBeTrue()->and(E::Cancelada->esFinal())->toBeTrue()
        ->and(array_values(array_filter(E::cases(), fn (E $e) => $e->ejecutable())))->toBe([E::Autorizada, E::EnProceso, E::Reintentada]);
});

it('mapea métodos y descuentos a las categorías Lendus', function () {
    expect(MetodoDesembolso::TransferenciaSpei->usaBanco())->toBeTrue()->and(MetodoDesembolso::EfectivoCaja->usaBanco())->toBeFalse()
        ->and(TipoDescuento::LiquidacionCredito->categoriaLendus())->toBe('refinanciamiento');
});

it('rechaza montos float en descuentos manuales', function () {
    expect(fn () => new DatosDescuentoManual(TipoDescuento::GarantiaLiquida, monto: 500.5))->toThrow(ErrorDesembolso::class, 'float');
});
