<?php

/*
| Apoyo compartido de las pruebas de Créditos (require_once).
| Crea créditos por el flujo REAL de Originación (captura → aprobación → contrato → firma → lista
| para desembolso) y luego ServicioCredito::crearDesdeSolicitud / activar.
| Producto base: 12 % anual, sin IVA, cuota nivelada, convención periódica, prelación
| [interes_moratorio, interes_ordinario, capital], moratorio = 1.5 × ordinaria (18 % anual).
*/

use App\Dominios\Creditos\Datos\DatosAplicacionPago;
use App\Dominios\Creditos\Datos\ResultadoAplicacion;
use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\ProveedorCreditos;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Originacion\Acciones\GenerarContrato;
use App\Dominios\Originacion\Acciones\MarcarListaParaDesembolso;
use App\Dominios\Originacion\Acciones\RegistrarFirma;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

require_once __DIR__.'/../../Originacion/Soporte/apoyo.php';

/**
 * @param  array<string, mixed>  $configProducto
 * @return array<string, mixed> contexto de prepararOriginacion + producto, version
 */
function prepararCreditos(TestCase $prueba, array $configProducto = [], array $denegados = [], ?Empresa $empresa = null): array
{
    $c = prepararOriginacion($prueba, $denegados, $empresa);
    app()->register(ProveedorCreditos::class, true);
    [$producto, $version] = productoOriginacion($c['usuario'], $configProducto);
    $c['producto'] = $producto;
    $c['version'] = $version;

    return $c;
}

/**
 * Crédito pendiente de desembolso por el flujo real.
 *
 * @param  array<string, mixed>  $c
 * @param  array<string, mixed>  $captura
 */
function creditoPendiente(array $c, array $captura = []): Credito
{
    $cliente = clienteOriginacion($c['sucursal']);
    $s = capturar($cliente, $c['producto'], $c['sucursal'], $c['usuario'], $captura);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    aprobarConNuevo($s, $c['empresa']);
    $s->refresh();
    app(GenerarContrato::class)->ejecutar($s, $c['usuario']);
    $firmas = app(RegistrarFirma::class);
    $firmas->ejecutar($s, ['rol' => 'titular', 'persona_id' => $s->persona_id, 'metodo' => 'autografa'], $c['usuario']);
    $firmas->ejecutar($s, ['rol' => 'empresa', 'metodo' => 'autografa'], $c['usuario']);
    app(MarcarListaParaDesembolso::class)->ejecutar($s, $c['usuario']);

    return app(ServicioCredito::class)->crearDesdeSolicitud($s->uuid, $c['usuario']->id);
}

/**
 * Crédito activo (desembolsado en $fecha).
 *
 * @param  array<string, mixed>  $c
 * @param  array<string, mixed>  $captura
 */
function creditoActivo(array $c, string $fecha = '2026-01-15', array $captura = []): Credito
{
    $credito = creditoPendiente($c, $captura);

    return app(ServicioCredito::class)->activar($credito->uuid, $fecha, (string) Str::uuid7(), $c['usuario']);
}

function pagar(Credito $credito, string $monto, string $fecha, ?User $operador = null, EstrategiaExcedente $estrategia = EstrategiaExcedente::PagoAdelantado, ?string $origen = null): ResultadoAplicacion
{
    return app(ServicioCredito::class)->aplicarPago(new DatosAplicacionPago(
        creditoUuid: $credito->uuid,
        monto: $monto,
        fechaValor: $fecha,
        origenUuid: $origen ?? (string) Str::uuid7(),
        operador: $operador,
        estrategiaExcedente: $estrategia,
    ));
}

/** @return array<int, array<string, string>> cuota => categoria => saldo */
function saldosCuotas(Credito $credito): array
{
    $r = [];
    foreach (DB::table('conceptos_cuota as cc')->join('cuotas as cu', 'cu.id', '=', 'cc.cuota_id')
        ->where('cc.credito_id', $credito->id)->where('cu.vigente', true)->orderBy('cu.numero')->get(['cu.numero', 'cc.categoria', 'cc.saldo']) as $f) {
        $r[(int) $f->numero][(string) $f->categoria] = (string) $f->saldo;
    }
    foreach ($r as &$fila) {
        ksort($fila);
    }

    return $r;
}

/**
 * Ids de $n créditos REALES (pendientes de desembolso, flujo completo) en una empresa ya existente,
 * para pruebas de otros dominios que referencian `creditos` por FK (Fondeo, Grupos). Restaura el
 * reloj real al terminar (prepararOriginacion lo fija).
 *
 * @return list<int>
 */
function creditosRealesEn(TestCase $prueba, Empresa $empresa, int $n): array
{
    $c = prepararCreditos($prueba, [], [], $empresa);
    $ids = [];
    for ($i = 0; $i < $n; $i++) {
        $ids[] = creditoPendiente($c)->id;
    }
    Carbon::setTestNow();

    return $ids;
}
