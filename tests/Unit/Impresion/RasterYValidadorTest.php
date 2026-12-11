<?php

use App\Dominios\Impresion\Enums\EstadoPlantilla;
use App\Dominios\Impresion\Excepciones\DisenoInvalido;
use App\Dominios\Impresion\Servicios\CatalogoVariablesTicket;
use App\Dominios\Impresion\Servicios\RasterizadorImagen;
use App\Dominios\Impresion\Servicios\ValidadorDiseno;
use Tests\TestCase;

// Sin base de datos: TestCase solo para base_path() (catálogo de variables compartido con TS).
uses(TestCase::class);

describe('Floyd–Steinberg entero', function () {
    it('gris 127 en una fila alterna negro/blanco (cálculo a mano)', function () {
        // ×16: 2032 <2048 → negro, error 2032 → +889 → 2921 blanco, error −1159 → −507 → 1525 negro,
        // error 1525 → +667 → 2699 blanco.
        expect((new RasterizadorImagen)->floydSteinberg([127, 127, 127, 127], 4, 1))->toBe([1, 0, 1, 0]);
    });

    it('blanco y negro puros no se difuminan', function () {
        $r = new RasterizadorImagen;
        expect($r->floydSteinberg(array_fill(0, 6, 255), 3, 2))->toBe(array_fill(0, 6, 0))
            ->and($r->floydSteinberg(array_fill(0, 6, 0), 3, 2))->toBe(array_fill(0, 6, 1));
    });

    it('reparte el error hacia abajo (columna)', function () {
        // 1×2 gris 100: 1600 negro, error 1600 → abajo +5/16 = 500 → 2100 ≥ 2048 → blanco.
        expect((new RasterizadorImagen)->floydSteinberg([100, 100], 1, 2))->toBe([1, 0]);
    });
});

describe('PBM P4', function () {
    it('empaqueta filas con bit 7 a la izquierda y relleno al byte', function () {
        $bits = [1, 0, 0, 0, 0, 0, 0, 1, 1, 1,   0, 0, 0, 0, 0, 0, 0, 0, 0, 1];
        expect(RasterizadorImagen::pbm($bits, 10, 2))->toBe("P4\n10 2\n".chr(0x81).chr(0xC0).chr(0x00).chr(0x40));
    });
});

describe('validador', function () {
    it('acepta un diseño completo con todos los bloques', function () {
        $diseno = [
            'version' => 1, 'ancho_papel' => 80, 'margen' => ['izquierdo' => 8, 'derecho' => 8],
            'bloques' => [
                ['id' => 't', 'tipo' => 'texto', 'contenido' => "{{empresa.nombre}}\nRFC {{ empresa.rfc }}", 'estilo' => ['alineacion' => 'centro', 'tamano' => 'doble', 'negrita' => true, 'invertido' => false, 'margen_superior' => 4, 'margen_inferior' => 4]],
                ['id' => 'c', 'tipo' => 'campo', 'etiqueta' => 'Saldo', 'valor' => '{{saldo.despues}}', 'valor_negrita' => true, 'visible_si' => ['op' => 'y', 'condiciones' => [['op' => 'existe', 'var' => 'saldo.despues'], ['op' => 'no', 'condicion' => ['op' => 'verdadero', 'var' => 'saldo.provisional']]]]],
                ['id' => 'e', 'tipo' => 'campo', 'etiqueta' => 'Excedente', 'valor' => '{{pago.excedente}}', 'visible_si' => ['op' => 'mayor_que', 'var' => 'pago.excedente', 'valor' => '0.00']],
                ['id' => 's', 'tipo' => 'separador', 'linea' => 'doble'],
                ['id' => 'd', 'tipo' => 'tabla', 'origen' => 'desglose', 'encabezado' => true, 'columnas' => [['campo' => 'concepto', 'titulo' => 'Concepto', 'peso' => 3], ['campo' => 'monto', 'titulo' => 'Monto', 'peso' => 2, 'alineacion' => 'derecha']], 'visible_si' => ['op' => 'existe', 'var' => 'desglose']],
                ['id' => 'q', 'tipo' => 'qr', 'contenido' => '{{qr.url_validacion}}', 'modulo' => 4],
                ['id' => 'b', 'tipo' => 'codigo_barras', 'contenido' => '{{referencia_pago}}', 'alto' => 60, 'modulo' => 2, 'mostrar_texto' => true],
                ['id' => 'r', 'tipo' => 'texto', 'contenido' => 'REIMPRESIÓN {{reimpresion.numero}}', 'visible_si' => ['op' => 'es_reimpresion']],
                ['id' => 'x', 'tipo' => 'espacio', 'alto' => 20],
                ['id' => 'l', 'tipo' => 'legal', 'contenido' => 'Comprobante provisional, sujeto a aplicación.'],
                ['id' => 'f', 'tipo' => 'firma', 'leyenda' => 'Firma de {{gestor.nombre}}'],
                ['id' => 'i', 'tipo' => 'campo', 'etiqueta' => '', 'valor' => '{{folio}}', 'visible_si' => ['op' => 'igual', 'var' => 'saldo.provisional', 'valor' => true]],
            ],
        ];

        expect((new ValidadorDiseno)->validar($diseno, 80))->toBe($diseno)
            ->and(ValidadorDiseno::variablesReferenciadas($diseno))->toContain('empresa.rfc', 'saldo.despues', 'qr.url_validacion')
            ->and(ValidadorDiseno::recursosReferenciados($diseno))->toBe([]);
    });

    it('rechaza diseños que no son objeto o exceden el tamaño máximo', function () {
        expect(fn () => (new ValidadorDiseno)->validar([1, 2]))->toThrow(DisenoInvalido::class);
        expect(fn () => (new ValidadorDiseno)->validar('x'))->toThrow(DisenoInvalido::class);
        $enorme = ['version' => 1, 'ancho_papel' => 58, 'bloques' => array_map(fn ($i) => ['id' => "b$i", 'tipo' => 'legal', 'contenido' => str_repeat('a', 2000)], range(1, 40))];
        expect(fn () => (new ValidadorDiseno)->validar($enorme))->toThrow(fn (DisenoInvalido $e) => expect($e->errores[0]['mensaje'])->toContain('bytes'));
    });

    it('rechaza caracteres de control y textos vacíos', function () {
        $v = new ValidadorDiseno;
        expect(fn () => $v->validar(['version' => 1, 'ancho_papel' => 58, 'bloques' => [['id' => 'a', 'tipo' => 'texto', 'contenido' => "x\x1B@"]]]))->toThrow(DisenoInvalido::class);
        expect(fn () => $v->validar(['version' => 1, 'ancho_papel' => 58, 'bloques' => [['id' => 'a', 'tipo' => 'texto', 'contenido' => '   ']]]))->toThrow(DisenoInvalido::class);
        expect(fn () => $v->validar(['version' => 1, 'ancho_papel' => 58, 'bloques' => [['id' => 'a', 'tipo' => 'codigo_barras', 'contenido' => 'ñandú']]]))->toThrow(DisenoInvalido::class);
    });

    it('el hash es canónico (independiente del orden de claves)', function () {
        $a = ['version' => 1, 'ancho_papel' => 58, 'bloques' => [['id' => 'x', 'tipo' => 'espacio', 'alto' => 4]]];
        $b = ['bloques' => [['alto' => 4, 'tipo' => 'espacio', 'id' => 'x']], 'ancho_papel' => 58, 'version' => 1];
        expect(ValidadorDiseno::hash($a))->toBe(ValidadorDiseno::hash($b));
    });
});

describe('catálogo compartido con el motor TS', function () {
    it('declara tipos válidos y no incluye PII completa', function () {
        $catalogo = CatalogoVariablesTicket::catalogo();
        foreach ($catalogo['variables'] as $nombre => $def) {
            expect($nombre)->toMatch('/^[a-z_]+(\.[a-z_]+)*$/')
                ->and($def['tipo'])->toBeIn(['texto', 'dinero', 'fecha', 'fecha_hora', 'entero', 'booleano']);
        }
        expect(array_keys($catalogo['variables']))->not->toContain('cliente.curp', 'cliente.rfc', 'cliente.nombre', 'cliente.clabe');
        $datos = CatalogoVariablesTicket::datosEjemplo('pago_con_excedente');
        expect($datos['pago']['excedente'])->toBe('250.00')->and($datos['pago']['monto'])->toBe('1500.00')->and($datos['saldo']['antes'])->toBe('8750.00');
    });
});

it('máquina de estados de la plantilla', function () {
    expect(EstadoPlantilla::Borrador->puedePasarA(EstadoPlantilla::Publicada))->toBeTrue()
        ->and(EstadoPlantilla::Archivada->puedePasarA(EstadoPlantilla::Borrador))->toBeFalse()
        ->and(EstadoPlantilla::Archivada->puedePasarA(EstadoPlantilla::Publicada))->toBeTrue()
        ->and(EstadoPlantilla::Archivada->editable())->toBeFalse();
});
