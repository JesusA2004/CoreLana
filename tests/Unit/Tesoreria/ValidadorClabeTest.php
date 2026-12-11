<?php

use App\Dominios\Tesoreria\Servicios\ValidadorClabe;

/*
| Dígito de control CLABE calculado A MANO (pesos 3,7,1 repetidos; producto mod 10; suma;
| dígito = (10 − suma mod 10) mod 10).
|
| 032180000118359719 (ejemplo publicado por Banxico, IXE):
|   dígitos : 0 3 2 1 8 0 0 0 0 1 1 8 3 5 9 7 1
|   pesos   : 3 7 1 3 7 1 3 7 1 3 7 1 3 7 1 3 7
|   prod%10 : 0 1 2 3 6 0 0 0 0 3 7 8 9 5 9 1 7  -> suma 61 -> 61 mod 10 = 1 -> (10−1) mod 10 = 9
|
| 012180001234567899 (BBVA):
|   dígitos : 0 1 2 1 8 0 0 0 1 2 3 4 5 6 7 8 9
|   prod%10 : 0 7 2 3 6 0 0 0 1 6 1 4 5 2 7 4 3  -> suma 51 -> 1 -> 9
|
| 002180000000000009 (Banamex):
|   dígitos : 0 0 2 1 8 0 0 0 0 0 0 0 0 0 0 0 0
|   prod%10 : 0 0 2 3 6 0 …                     -> suma 11 -> 1 -> 9
*/

it('calcula el dígito de control oficial de la CLABE', function (string $primeros17, int $esperado) {
    expect(ValidadorClabe::digitoControl($primeros17))->toBe($esperado);
})->with([
    ['03218000011835971', 9],
    ['01218000123456789', 9],
    ['00218000000000000', 9],
]);

it('acepta CLABE válidas (con espacios o guiones de captura)', function (string $clabe) {
    expect(ValidadorClabe::esValida($clabe))->toBeTrue();
})->with(['032180000118359719', '012180001234567899', '002180000000000009', '032 180 00011835971 9', '032-180-00011835971-9']);

it('rechaza CLABE con dígito de control incorrecto, longitud o caracteres inválidos', function (string $clabe) {
    expect(ValidadorClabe::esValida($clabe))->toBeFalse();
})->with([
    'dígito incorrecto' => '032180000118359718',
    'transposición' => '032180000118357919',
    '17 dígitos' => '03218000011835971',
    '19 dígitos' => '0321800001183597190',
    'letras' => '03218000011835971A',
    'vacía' => '',
]);

it('extrae la clave del banco de los primeros 3 dígitos', function () {
    expect(ValidadorClabe::claveBanco('012180001234567899'))->toBe('012');
});
