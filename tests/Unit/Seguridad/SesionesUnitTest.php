<?php

use App\Dominios\Seguridad\Datos\AgenteUsuario;
use App\Dominios\Seguridad\Datos\DireccionIp;
use App\Dominios\Seguridad\Enums\EstadoSesion;

it('analiza navegador y sistema operativo de user-agents comunes', function (string $ua, string $navegador, string $so) {
    $a = AgenteUsuario::analizar($ua);

    expect($a->navegador)->toBe($navegador)->and($a->sistemaOperativo)->toBe($so);
})->with([
    'chrome windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36', 'Chrome 131', 'Windows 10/11'],
    'edge' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 Edg/130.0.2849.68', 'Edge 130', 'Windows 10/11'],
    'firefox linux' => ['Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0', 'Firefox 133', 'Linux'],
    'safari ios' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'Safari 17', 'iOS 17'],
    'safari mac' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'Safari 18', 'macOS 10.15'],
    'chrome android' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36', 'Chrome 131', 'Android 14'],
    'app corelana' => ['CoreLana/2.3.1 (Android 13; SM-A145M)', 'CoreLana 2', 'Android 13'],
    'okhttp' => ['okhttp/4.12.0', 'okhttp 4', 'Desconocido'],
]);

it('un user-agent vacío no produce datos', function () {
    $a = AgenteUsuario::analizar(null);

    expect($a->navegador)->toBeNull()->and($a->sistemaOperativo)->toBeNull();
});

it('minimiza IPs para persistir (IPv4 /24, IPv6 /48) y las enmascara para mostrar', function () {
    expect(DireccionIp::minimizar('189.203.45.17'))->toBe('189.203.45.0')
        ->and(DireccionIp::minimizar('2806:10ae:7:1a2b::5'))->toBe('2806:10ae:7::')
        ->and(DireccionIp::minimizar('no-es-ip'))->toBeNull()
        ->and(DireccionIp::minimizar(null))->toBeNull()
        ->and(DireccionIp::enmascarar('189.203.45.17'))->toBe('189.203.*.*')
        ->and(DireccionIp::enmascarar('2806:10ae:7:1a2b::5'))->toBe('2806:10ae:*')
        ->and(DireccionIp::enmascarar(''))->toBeNull();
});

it('las sesiones cerradas son terminales', function () {
    expect(EstadoSesion::Activa->puedeCambiarA(EstadoSesion::Revocada))->toBeTrue()
        ->and(EstadoSesion::Cerrada->puedeCambiarA(EstadoSesion::Activa))->toBeFalse()
        ->and(EstadoSesion::Revocada->transicionesPermitidas())->toBe([])
        ->and(EstadoSesion::Activa->puedeCambiarA(EstadoSesion::Activa))->toBeFalse();
});
