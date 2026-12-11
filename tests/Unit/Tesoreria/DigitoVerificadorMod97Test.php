<?php

use App\Dominios\Tesoreria\Servicios\DigitoVerificadorMod97;

/*
| ISO 7064 MOD 97-10 calculado a mano para la base 000100000001 (prefijo 0001 + secuencia 00000001):
|   N = 100000001; N×100 = 10000000100 = 10^10 + 100
|   10^2 mod 97 = 3; 10^4 = 9; 10^8 = 81; 10^10 = 81·3 = 243 mod 97 = 49
|   (49 + 100 mod 97 = 3) = 52  ->  DD = 98 − 52 = 46  ->  referencia 00010000000146
|   validación: 10000000146 mod 97 = 49 + (146 mod 97 = 49) = 98 mod 97 = 1 ✓
|
| Base 12345678: 1234567800 mod 97: 1234567800 = 97·12727503 + 9 -> DD = 98 − 9 = 89
*/

it('calcula los dígitos verificadores MOD 97-10', function (string $base, string $dd) {
    expect(DigitoVerificadorMod97::calcular($base))->toBe($dd)
        ->and(DigitoVerificadorMod97::esValido($base.$dd))->toBeTrue();
})->with([
    ['000100000001', '46'],
    ['12345678', '89'],
]);

it('detecta un dígito cambiado y la transposición de dígitos adyacentes', function () {
    expect(DigitoVerificadorMod97::esValido('00010000000146'))->toBeTrue()
        ->and(DigitoVerificadorMod97::esValido('00010000000246'))->toBeFalse()
        ->and(DigitoVerificadorMod97::esValido('00010000001046'))->toBeFalse()
        ->and(DigitoVerificadorMod97::esValido('00010000000164'))->toBeFalse();
});

it('calcula el módulo de números largos por bloques', function () {
    // 10^30 mod 97: 10^10 ≡ 49, 10^20 ≡ 49² = 2401 ≡ 2401 − 24·97 = 73, 10^30 ≡ 73·49 = 3577 ≡ 3577 − 36·97 = 85
    expect(DigitoVerificadorMod97::modulo('1'.str_repeat('0', 30)))->toBe(85);
});

it('rechaza entradas no numéricas', function () {
    expect(DigitoVerificadorMod97::esValido('0001ABC0146'))->toBeFalse();
    DigitoVerificadorMod97::calcular('12a');
})->throws(InvalidArgumentException::class);
