<?php

/*
| Apoyo de las pruebas de Reestructuras (require_once). Reutiliza el flujo REAL de Originación →
| Créditos (tests/Feature/Creditos/Soporte/apoyo.php): crédito base 10,000 @ 12 % anual, 12 pagos
| mensuales, sin IVA, convención periódica (1 % por periodo), cuota nivelada 888.49, desembolso
| 2026-01-15 (vencimientos los días 15), moratorio 18 % anual.
*/

use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Originacion\Acciones\GenerarContrato;
use App\Dominios\Originacion\Acciones\MarcarListaParaDesembolso;
use App\Dominios\Originacion\Acciones\RegistrarFirma;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Reestructuras\Acciones\AutorizarReestructura;
use App\Dominios\Reestructuras\Acciones\ConfigurarPoliticaReestructura;
use App\Dominios\Reestructuras\Acciones\CrearSolicitudReestructura;
use App\Dominios\Reestructuras\Acciones\EnviarAAutorizacion;
use App\Dominios\Reestructuras\Acciones\SimularReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__.'/../../Creditos/Soporte/apoyo.php';

/**
 * Contexto con producto que permite reestructuras (sin comité) y renovaciones, y política de empresa
 * sin evaluación de riesgos (cada prueba que la necesita la activa).
 *
 * @param  array<string, mixed>  $politicasProducto
 * @param  array<string, mixed>  $politicaEmpresa
 * @param  list<string>  $denegados
 * @return array<string, mixed>
 */
function prepararReestructuras(TestCase $prueba, array $politicasProducto = [], array $politicaEmpresa = [], array $denegados = []): array
{
    $c = prepararCreditos($prueba, ['politicas' => array_merge([
        'reestructura_permitida' => true,
        'reestructura_maximo' => 2,
        'reestructura_requiere_comite' => false,
        'renovacion_permitida' => true,
        'renovacion_cuotas_pagadas_minimas' => 0,
    ], $politicasProducto)], $denegados);
    app(ConfigurarPoliticaReestructura::class)->ejecutar(array_merge([
        'requiere_evaluacion_riesgo' => false,
        'limite_dual_condonacion' => '1000.00',
        'limite_dual_castigo' => '0.00',
    ], $politicaEmpresa), $c['usuario']);

    return $c;
}

/**
 * Crédito pendiente de desembolso para un cliente EXISTENTE (renovación / unificación).
 *
 * @param  array<string, mixed>  $c
 * @param  array<string, mixed>  $captura
 */
function creditoPendienteDe(array $c, Cliente $cliente, array $captura = []): Credito
{
    $captura += ['fecha_desembolso_estimada' => max('2026-01-15', now()->toDateString())];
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
 * @param  array<string, mixed>  $c
 * @param  list<Credito>|Credito  $creditos
 * @param  array<string, mixed>  $extra
 */
function solicitudR(array $c, string $tipo, array|Credito $creditos, array $extra = [], ?User $solicitante = null): SolicitudReestructura
{
    $lista = $creditos instanceof Credito ? [$creditos] : $creditos;

    return app(CrearSolicitudReestructura::class)->ejecutar(array_merge([
        'tipo' => $tipo,
        'creditos' => array_map(fn (Credito $x) => $x->uuid, $lista),
        'motivo' => 'Baja temporal de ingresos del negocio',
        'fecha_efectiva' => '2026-03-01',
    ], $extra), $solicitante ?? $c['usuario']);
}

/**
 * Simula, envía y autoriza con $votos usuarios nuevos. Devuelve la solicitud autorizada.
 *
 * @param  array<string, mixed>  $c
 * @param  array<string, mixed>  $simulacion
 */
function hastaAutorizada(array $c, SolicitudReestructura $s, int $votos = 1, array $simulacion = []): SolicitudReestructura
{
    app(SimularReestructura::class)->ejecutar($s, $simulacion, $c['usuario']);
    app(EnviarAAutorizacion::class)->ejecutar($s->refresh(), $c['usuario']);
    for ($i = 0; $i < $votos; $i++) {
        app(AutorizarReestructura::class)->autorizar($s->refresh(), usuarioOriginacion($c['empresa']), 'Procede');
    }

    return $s->refresh();
}

function reestPolizasCuadradas(): bool
{
    return DB::table('partidas_contables')->selectRaw('poliza_id')->groupBy('poliza_id')
        ->havingRaw('SUM(cargo) <> SUM(abono)')->count() === 0;
}
