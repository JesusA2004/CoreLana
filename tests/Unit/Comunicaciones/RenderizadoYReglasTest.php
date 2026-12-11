<?php

use App\Dominios\Comunicaciones\Datos\CuotaParaRecordatorio;
use App\Dominios\Comunicaciones\Datos\FiltroAudienciaRecordatorio;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\CategoriaNotificacion;
use App\Dominios\Comunicaciones\Excepciones\PlantillaInvalida;
use App\Dominios\Comunicaciones\Servicios\FormatoMensajes;
use App\Dominios\Comunicaciones\Servicios\PlantillasPredeterminadas;
use App\Dominios\Comunicaciones\Servicios\RenderizadorPlantillas;
use App\Dominios\Comunicaciones\Servicios\ServicioPreferencias;
use Carbon\CarbonImmutable;

describe('renderizador por lista blanca', function () {
    it('sustituye solo marcadores permitidos y deja vacío el dato faltante', function () {
        $r = new RenderizadorPlantillas;

        expect($r->texto('Hola {{ cliente.nombre }}, cuota {{cuota.monto}} {{cuota.fecha}}.', ['cliente' => ['nombre' => 'Ana'], 'cuota' => ['monto' => '$10.00']]))
            ->toBe('Hola Ana, cuota $10.00 .');
    });

    it('rechaza marcadores desconocidos y sintaxis de Blade/PHP', function (string $plantilla) {
        expect(fn () => (new RenderizadorPlantillas)->validar($plantilla))->toThrow(PlantillaInvalida::class);
    })->with([
        'marcador desconocido' => ['Hola {{cliente.curp}}'],
        'Blade sin escape' => ['Hola {!! $x !!}'],
        'expresión PHP' => ['{{ $usuario->password }}'],
        'llave suelta' => ['Hola {{ cliente.nombre'],
        'etiqueta php' => ['<?php echo 1; ?>'],
    ]);

    it('no evalúa código: un dato con sintaxis de plantilla se imprime literal', function () {
        $r = new RenderizadorPlantillas;

        expect($r->texto('{{cliente.nombre}}', ['cliente' => ['nombre' => '{{ phpinfo() }} @php']]))->toBe('{{ phpinfo() }} @php');
    });

    it('en HTML escapa plantilla y datos, y convierte saltos de línea', function () {
        $html = (new RenderizadorPlantillas)->html("<b>Hola</b>\n{{cliente.nombre}}", ['cliente' => ['nombre' => '<script>alert(1)</script>']]);

        expect($html)->toBe("&lt;b&gt;Hola&lt;/b&gt;<br>\n&lt;script&gt;alert(1)&lt;/script&gt;")
            ->not->toContain('<script>');
    });

    it('las plantillas de sistema solo usan marcadores permitidos', function () {
        $r = new RenderizadorPlantillas;
        foreach (PlantillasPredeterminadas::todas() as $clave => $def) {
            foreach ($def['canales'] as $canal => $contenido) {
                expect($r->errores(($contenido['asunto'] ?? '').' '.$contenido['cuerpo']))->toBe([], "{$clave}/{$canal}");
                expect(CanalNotificacion::tryFrom($canal))->not->toBeNull();
            }
        }
    });
});

describe('reglas de categorías', function () {
    it('seguridad y transaccional son obligatorias; recordatorios exigen consentimiento de comunicaciones', function () {
        expect(CategoriaNotificacion::Seguridad->esObligatoria())->toBeTrue()
            ->and(CategoriaNotificacion::Transaccional->esObligatoria())->toBeTrue()
            ->and(CategoriaNotificacion::RecordatorioPago->esObligatoria())->toBeFalse()
            ->and(CategoriaNotificacion::RecordatorioPago->consentimientoRequerido()?->value)->toBe('comunicaciones')
            ->and(CategoriaNotificacion::Comercial->consentimientoRequerido()?->value)->toBe('comunicaciones_comerciales')
            ->and(CategoriaNotificacion::Transaccional->consentimientoRequerido())->toBeNull()
            ->and(CategoriaNotificacion::AlertaOperativa->respetaSilencio())->toBeFalse();
    });
});

describe('horario de silencio', function () {
    it('calcula el fin del silencio en ventanas normales y que cruzan medianoche', function (string $inicio, string $fin, string $local, ?string $esperado) {
        $zona = 'America/Mexico_City';
        $resultado = ServicioPreferencias::finSilencio($inicio, $fin, CarbonImmutable::parse($local, $zona));

        expect($resultado?->setTimezone($zona)->format('Y-m-d H:i'))->toBe($esperado);
    })->with([
        'antes de medianoche' => ['21:00', '08:00', '2026-12-11 22:30', '2026-12-12 08:00'],
        'después de medianoche' => ['21:00', '08:00', '2026-12-12 03:10', '2026-12-12 08:00'],
        'fuera de silencio' => ['21:00', '08:00', '2026-12-11 12:00', null],
        'justo al terminar' => ['21:00', '08:00', '2026-12-12 08:00', null],
        'ventana diurna' => ['13:00', '15:00', '2026-12-11 14:00', '2026-12-11 15:00'],
    ]);
});

describe('formato de mensajes', function () {
    it('formatea montos con agrupación sin usar float', function () {
        expect(FormatoMensajes::moneda('1250.5'))->toBe('$1,250.50')
            ->and(FormatoMensajes::moneda('1234567.005'))->toBe('$1,234,567.01')
            ->and(FormatoMensajes::moneda('99'))->toBe('$99.00')
            ->and(FormatoMensajes::fecha('2026-12-15'))->toBe('15/12/2026');
    });
});

describe('filtro de audiencia (verificación defensiva)', function () {
    $cuota = fn (string $vence, array $extra = []) => new CuotaParaRecordatorio(...$extra + [
        'cuotaUuid' => 'c', 'creditoUuid' => 'k', 'creditoFolio' => 'F', 'personaId' => 1, 'clienteNombre' => 'X',
        'monto' => '10.00', 'fechaVencimiento' => $vence, 'sucursalUuid' => 's1', 'productoUuid' => 'p1',
    ]);
    $hoy = CarbonImmutable::parse('2026-12-11');

    it('combina criterios temporales con OR y organizacionales con AND', function () use ($cuota, $hoy) {
        $f = new FiltroAudienciaRecordatorio(sucursales: ['s1'], diasAntesVencimiento: [3, 0], diasDespuesVencimiento: [2]);

        expect($f->admite($cuota('2026-12-14'), $hoy))->toBeTrue()
            ->and($f->admite($cuota('2026-12-11'), $hoy))->toBeTrue()
            ->and($f->admite($cuota('2026-12-09'), $hoy))->toBeTrue()
            ->and($f->admite($cuota('2026-12-13'), $hoy))->toBeFalse()
            ->and($f->admite($cuota('2026-12-14', ['sucursalUuid' => 's2']), $hoy))->toBeFalse();
    });

    it('filtra por rango de días de atraso', function () use ($cuota, $hoy) {
        $f = new FiltroAudienciaRecordatorio(atrasoMinimo: 5, atrasoMaximo: 30);

        expect($f->admite($cuota('2026-11-30', ['diasAtraso' => 11]), $hoy))->toBeTrue()
            ->and($f->admite($cuota('2026-12-08', ['diasAtraso' => 3]), $hoy))->toBeFalse()
            ->and($f->admite($cuota('2026-10-01', ['diasAtraso' => 71]), $hoy))->toBeFalse();
    });
});
