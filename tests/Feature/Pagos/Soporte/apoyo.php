<?php

/*
| Apoyo compartido de las pruebas de Pagos (require_once).
| Crédito base (tests/Feature/Creditos/Soporte/apoyo.php, flujo real de Originación): 10,000.00 a
| 12 % anual (1 % mensual), 12 cuotas mensuales niveladas de 888.49 los días 15 desde 2026-02-15;
| cuota 1 = interés 100.00 + capital 788.49. Prelación: moratorio → interés → capital.
| Moratorio 18 % anual / 360 sobre capital vencido.
*/

use App\Dominios\Caja\Acciones\InstalarDenominacionesBase;
use App\Dominios\Caja\Acciones\InstalarReglasContablesCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Pagos\Acciones\InstalarMediosPagoBase;
use App\Dominios\Pagos\Reportes\FuenteCorteAplicacionesPago;
use App\Dominios\Pagos\Reportes\FuenteCortePagos;
use App\Dominios\Pagos\Reportes\FuenteCorteReversosPago;
use App\Dominios\Pagos\Reportes\FuenteIngresosCobranzaLendusPagos;
use App\Dominios\Reportes\Contratos\FuenteIngresosCobranzaLendus;
use App\Dominios\Reportes\Contratos\FuenteMovimientosCorte;
use App\Models\User;
use Tests\Feature\Caja\Soporte\EscenarioCaja;
use Tests\TestCase;

require_once __DIR__.'/../../Creditos/Soporte/apoyo.php';

/**
 * Contexto de Créditos + catálogo contable, reglas/denominaciones de Caja, medios de pago y los
 * registros que el integrador agrega en AppServiceProvider (fuente Lendus y fuentes de corte).
 *
 * @return array<string, mixed>
 */
function prepararPagos(TestCase $prueba, array $denegados = []): array
{
    $c = prepararCreditos($prueba, [], $denegados);
    app(InstalarCatalogoBase::class)->ejecutar();
    app(InstalarReglasContablesCaja::class)->ejecutar();
    app(InstalarDenominacionesBase::class)->ejecutar();
    app(InstalarMediosPagoBase::class)->ejecutar();
    app()->bind(FuenteIngresosCobranzaLendus::class, FuenteIngresosCobranzaLendusPagos::class);
    app()->tag([FuenteCortePagos::class, FuenteCorteAplicacionesPago::class, FuenteCorteReversosPago::class], FuenteMovimientosCorte::ETIQUETA);

    return $c;
}

/** Caja de la sucursal del contexto con sesión abierta del cajero. @return array{0: Caja, 1: SesionCaja} */
function cajaAbiertaPagos(array $c, ?User $cajero = null): array
{
    $caja = EscenarioCaja::caja(['fondo_fijo' => '0.00'], $c['sucursal']);
    $sesion = EscenarioCaja::abrir($caja, $cajero ?? $c['usuario']);

    return [$caja, $sesion];
}

/** Usuario interno adicional con ámbito de empresa. */
function otroUsuarioPagos(array $c): User
{
    return usuarioOriginacion($c['empresa']);
}
