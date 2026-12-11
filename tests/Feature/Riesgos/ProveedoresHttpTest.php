<?php

use App\Dominios\Riesgos\Datos\SolicitudConsultaBuro;
use App\Dominios\Riesgos\Enums\AmbienteBuro;
use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use App\Dominios\Riesgos\Modelos\CatalogoProveedorBuro;
use App\Dominios\Riesgos\Modelos\ConfiguracionBuroEmpresa;
use App\Dominios\Riesgos\Servicios\Proveedores\FabricaProveedoresBuro;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

require_once __DIR__.'/Soporte/ayudantes.php';

/*
 * Adaptadores HTTP de Buró de Crédito y Círculo de Crédito SOLO contra Http::fake (nunca reales).
 */
beforeEach(function () {
    riesgosEmpresa();
    Sleep::fake();
    config()->set('riesgos.buro.espera_reintento_ms', 0);
    Http::preventStrayRequests();
});

function configHttp(string $clave, string $endpoint): ConfiguracionBuroEmpresa
{
    $proveedor = CatalogoProveedorBuro::query()->where('clave', $clave)->firstOrFail();
    $config = new ConfiguracionBuroEmpresa([
        'proveedor_buro_id' => $proveedor->id,
        'ambiente' => AmbienteBuro::Sandbox,
        'endpoint_base' => $endpoint,
        'credenciales_cifradas' => ['api_key' => 'clave-api-secreta-123', 'usuario' => 'otorgante01', 'contrasena' => 'Contrasena-Secreta!', 'clave_otorgante' => '0001'],
        'limite_consultas_dia' => 10,
        'costo_consulta' => '10.00',
        'ventana_reutilizacion_dias' => 30,
    ]);
    $config->setRelation('proveedor', $proveedor);

    return $config;
}

function solicitudPrueba(TipoConsultaBuro $tipo = TipoConsultaBuro::InformeCompleto): SolicitudConsultaBuro
{
    return new SolicitudConsultaBuro($tipo, 'BUR00000001', 'fisica', 'Juan', 'Pérez', 'López', '1990-01-01', 'PELJ900101HDFRPN09', 'PELJ900101AB1',
        ['calle' => 'Reforma', 'numero_exterior' => '10', 'colonia' => 'Centro', 'municipio' => 'Cuauhtémoc', 'estado' => 'CDMX', 'codigo_postal' => '06000']);
}

it('Buró de Crédito: envía la forma esperada y normaliza la respuesta', function () {
    Http::fake(['apigateway.burodecredito.com.mx/*' => Http::response(['respuesta' => ['persona' => [
        'encabezado' => ['numeroControlConsulta' => 'BC-777'],
        'scoreBuroCredito' => [['valorScore' => '645']],
        'cuentas' => [
            ['formaPagoActual' => '01', 'saldoActual' => '1500.50'],
            ['formaPagoActual' => '03', 'saldoActual' => '2000'],
            ['formaPagoActual' => '05', 'saldoActual' => '999', 'fechaCierreCuenta' => '01012024'],
        ],
        'resumenReporte' => [['numeroSolicitudesUltimos6Meses' => '4']],
    ]]])]);

    $r = app(FabricaProveedoresBuro::class)->para(configHttp('buro_de_credito', 'https://apigateway.burodecredito.com.mx'))->consultar(solicitudPrueba());

    Http::assertSent(function (Request $req) {
        return $req->url() === 'https://apigateway.burodecredito.com.mx/v1/reporte-de-credito'
            && $req->hasHeader('x-api-key', 'clave-api-secreta-123')
            && $req['consulta']['persona']['nombre']['apellidoPaterno'] === 'Pérez'
            && $req['consulta']['persona']['nombre']['fechaNacimiento'] === '01011990'
            && $req['consulta']['persona']['encabezado']['numeroReferenciaOperador'] === 'BUR00000001';
    });
    // Esperado a mano: abiertas = 2 (la 3a está cerrada), saldo 1500.50 + 2000 = 3500.50, MOP máx 05 → 119 días.
    expect($r->estado->value)->toBe('exitosa')
        ->and($r->score)->toBe(645)
        ->and($r->numCuentasAbiertas)->toBe(2)
        ->and((string) $r->saldoTotal)->toBe('3500.50')
        ->and($r->mopMaximo)->toBe('05')
        ->and($r->peorAtrasoDias)->toBe(119)
        ->and($r->consultas6m)->toBe(4)
        ->and($r->folioProveedor)->toBe('BC-777');
});

it('Círculo de Crédito: 404 se interpreta como sin hit', function () {
    Http::fake(['services.circulodecredito.com.mx/*' => Http::response(['codigo' => '404.1', 'mensaje' => 'No encontrado'], 404)]);

    $r = app(FabricaProveedoresBuro::class)->para(configHttp('circulo_de_credito', 'https://services.circulodecredito.com.mx/sandbox'))->consultar(solicitudPrueba());

    Http::assertSent(fn (Request $req) => $req->url() === 'https://services.circulodecredito.com.mx/sandbox/v2/rcc'
        && $req->hasHeader('x-api-key', 'clave-api-secreta-123') && $req['CURP'] === 'PELJ900101HDFRPN09');
    expect($r->estado->value)->toBe('sin_hit');
});

it('Círculo de Crédito: mapea créditos, peor atraso y consultas de los últimos 6 meses', function () {
    Http::fake(['services.circulodecredito.com.mx/*' => Http::response([
        'folioConsulta' => 'CC-1',
        'scores' => [['valor' => 701]],
        'creditos' => [['saldoActual' => 100.25, 'peorAtraso' => 15, 'pagoActual' => '02'], ['saldoActual' => 50, 'peorAtraso' => 45, 'pagoActual' => '03']],
        'consultas' => [['fechaConsulta' => now()->subMonths(2)->toDateString()], ['fechaConsulta' => now()->subMonths(8)->toDateString()]],
    ])]);

    $r = app(FabricaProveedoresBuro::class)->para(configHttp('circulo_de_credito', 'https://services.circulodecredito.com.mx/sandbox'))->consultar(solicitudPrueba());

    expect($r->score)->toBe(701)->and((string) $r->saldoTotal)->toBe('150.25')->and($r->peorAtrasoDias)->toBe(45)
        ->and($r->mopMaximo)->toBe('03')->and($r->consultas6m)->toBe(1)->and($r->folioProveedor)->toBe('CC-1');
});

it('timeout del proveedor ⇒ fallida tras reintentar', function () {
    $intentos = 0;
    Http::fake(function () use (&$intentos) {
        $intentos++;
        throw new ConnectionException('cURL error 28: Operation timed out');
    });

    $r = app(FabricaProveedoresBuro::class)->para(configHttp('buro_de_credito', 'https://apigateway.burodecredito.com.mx'))->consultar(solicitudPrueba());

    expect($r->estado->value)->toBe('fallida')->and($r->codigoError)->toBe('timeout')->and($intentos)->toBe(3);
});

it('reintenta ante 503 y concluye con la respuesta exitosa', function () {
    Http::fakeSequence()->push('caído', 503)->push(['respuesta' => ['persona' => ['scoreBuroCredito' => [['valorScore' => 610]], 'cuentas' => []]]]);

    $r = app(FabricaProveedoresBuro::class)->para(configHttp('buro_de_credito', 'https://apigateway.burodecredito.com.mx'))->consultar(solicitudPrueba(TipoConsultaBuro::Score));

    Http::assertSentCount(2);
    expect($r->estado->value)->toBe('exitosa')->and($r->score)->toBe(610);
});

it('un 400 del proveedor queda como fallida sin reintentos', function () {
    Http::fake(['*' => Http::response(['error' => 'datos inválidos'], 400)]);

    $r = app(FabricaProveedoresBuro::class)->para(configHttp('buro_de_credito', 'https://apigateway.burodecredito.com.mx'))->consultar(solicitudPrueba());

    Http::assertSentCount(1);
    expect($r->estado->value)->toBe('fallida')->and($r->codigoError)->toBe('http_400');
});

it('no llama a un endpoint fuera de la allowlist aunque esté guardado (defensa en profundidad)', function () {
    Http::fake();

    $r = app(FabricaProveedoresBuro::class)->para(configHttp('buro_de_credito', 'https://169.254.169.254/latest'))->consultar(solicitudPrueba());

    Http::assertNothingSent();
    expect($r->estado->value)->toBe('fallida')->and($r->codigoError)->toBe('configuracion_invalida');
});
