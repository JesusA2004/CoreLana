<?php

/*
| Apoyo compartido de las pruebas de Desembolsos (require_once).
| Créditos por el flujo REAL de Originación (captura → aprobación → contrato → firma → lista para
| desembolso) y solicitud de desembolso creada por el escucha del evento de Originación.
|
| Producto base (Originación): 12 % anual, sin IVA, cuota nivelada mensual, monto 1,000–20,000, más
|   APERTURA: comisión 2 % del monto, descontada al desembolso (sin IVA)
|   SEGVIDA:  seguro de monto fijo 150.00, descontado al desembolso (sin IVA)
| Cálculo a mano para el monto de 10,000.00:
|   apertura = 10,000.00 × 0.02 = 200.00;  seguro = 150.00;  descuentos = 350.00;  neto = 9,650.00.
*/

use App\Dominios\Caja\Acciones\InstalarDenominacionesBase;
use App\Dominios\Caja\Acciones\InstalarReglasContablesCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\ProveedorCreditos;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Desembolsos\Acciones\InstalarReglasContablesDesembolsos;
use App\Dominios\Desembolsos\Escuchas\CrearSolicitudDesdeOriginacion;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\ProveedorDesembolsos;
use App\Dominios\Desembolsos\Servicios\ServicioSolicitudesDesembolso;
use App\Dominios\Originacion\Acciones\GenerarContrato;
use App\Dominios\Originacion\Acciones\MarcarListaParaDesembolso;
use App\Dominios\Originacion\Acciones\RegistrarFirma;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Productos\Acciones\ActualizarVersionBorrador;
use App\Dominios\Productos\Acciones\GuardarConceptoProducto;
use App\Dominios\Productos\Modelos\CargoProducto;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\SeguroProducto;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Riesgos\Servicios\ServicioPoliticasRiesgo;
use App\Dominios\Tesoreria\Modelos\Banco;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Dominios\Tesoreria\Servicios\ServicioCuentasBancarias;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\EscenarioCaja;
use Tests\TestCase;

require_once __DIR__.'/../../Creditos/Soporte/apoyo.php';

/** CLABE válida (dígito de control 3-7-1) de banco 012. */
const CLABE_PRUEBA = '012180001234567899';

/**
 * Contexto: el de Créditos + producto con descuentos, catálogo contable, reglas de desembolso, usuarios
 * distintos para autorizar y entregar, y una caja abierta con 20,000.00 en la sucursal.
 *
 * @param  list<string>  $denegados
 * @return array<string, mixed>
 */
function prepararDesembolsos(TestCase $prueba, array $denegados = [], string $fondoCaja = '20000.00'): array
{
    $c = prepararOriginacion($prueba, $denegados);
    app()->register(ProveedorCreditos::class, true);
    app()->register(ProveedorDesembolsos::class, true);
    // Originación evalúa con el motor de Riesgos: política mínima publicada (persona fuera de listas).
    $politicas = app(ServicioPoliticasRiesgo::class);
    $politicas->publicar($politicas->crear(['clave' => 'general', 'nombre' => 'Política general', 'reglas' => [
        ['clave' => 'lista', 'variable' => 'en_lista_control', 'operador' => '=', 'valor' => '0', 'resultado_incumplimiento' => 'rechazar', 'explicacion' => 'Persona en lista de control.'],
    ]], $c['usuario']->id), $c['usuario']->id);
    [$producto, $version] = productoDesembolsos($c['usuario']);
    $c['producto'] = $producto;
    $c['version'] = $version;

    app(InstalarCatalogoBase::class)->ejecutar();
    app(InstalarReglasContablesCaja::class)->ejecutar();
    app(InstalarDenominacionesBase::class)->ejecutar();
    app(InstalarReglasContablesDesembolsos::class)->ejecutar();

    $c['autorizador_usuario'] = usuarioOriginacion($c['empresa']);
    $c['cajero'] = usuarioOriginacion($c['empresa']);
    $c['caja'] = Caja::factory()->enSucursal($c['sucursal'])->create(['fondo_fijo' => $fondoCaja === '0.00' ? '0.00' : $fondoCaja, 'limite_efectivo' => '100000.00', 'permite_desembolsos' => true]);
    $c['sesion'] = EscenarioCaja::abrir($c['caja'], $c['cajero'], $fondoCaja);

    return $c;
}

/**
 * @return array{0: ProductoCrediticio, 1: VersionProducto}
 */
function productoDesembolsos(User $usuario): array
{
    [$p, $v] = productoConBorrador([
        'iva_tasa' => '0',
        'iva_sobre_interes' => false,
        'iva_sobre_moratorios' => false,
        'iva_sobre_comisiones' => false,
        'orden_prelacion' => ['interes_moratorio', 'interes_ordinario', 'capital', 'comision', 'seguro'],
        'tasa_base_anual' => '0.12',
    ]);
    $guardar = app(GuardarConceptoProducto::class);
    $guardar->ejecutar($v, new CargoProducto, [
        'clave' => 'APERTURA', 'nombre' => 'Comisión por apertura', 'tipo_concepto' => 'comision', 'momento' => 'al_inicio',
        'forma_cobro' => 'descontado_desembolso', 'tipo_calculo' => 'porcentaje_monto', 'tasa' => '0.02', 'aplica_iva' => false, 'cuenta_contable_concepto' => 'ING.COM',
    ]);
    $guardar->ejecutar($v, new SeguroProducto, [
        'clave' => 'SEGVIDA', 'nombre' => 'Seguro de vida', 'aseguradora' => 'Aseguradora Prueba', 'momento' => 'al_inicio',
        'forma_cobro' => 'descontado_desembolso', 'tipo_calculo' => 'monto_fijo', 'monto' => '150.00', 'aplica_iva' => false, 'cuenta_contable_concepto' => 'PAS.SEG',
    ]);
    app(ActualizarVersionBorrador::class)->ejecutar($v->fresh() ?? $v, ['politicas' => [
        'reestructura_permitida' => true, 'reestructura_maximo' => 2, 'reestructura_requiere_comite' => false,
        'renovacion_permitida' => true, 'renovacion_cuotas_pagadas_minimas' => 0,
    ], 'niveles_autorizacion' => [
        ['nivel' => 1, 'monto_desde' => '0.00', 'monto_hasta' => null, 'instancia' => 'gerente_sucursal', 'aprobaciones_requeridas' => 1],
    ]]);
    publicarVersion($v->fresh() ?? $v, $usuario);

    return [$p->fresh(), $v->fresh()];
}

/**
 * Solicitud de desembolso creada por el escucha del evento originacion.solicitud_lista_para_desembolso.
 *
 * @param  array<string, mixed>  $c
 * @param  array<string, mixed>  $captura
 */
function solicitudDesembolso(array $c, array $captura = [], ?Cliente $cliente = null): SolicitudDesembolso
{
    $credito = desCreditoPendiente($c, $cliente ?? clienteOriginacion($c['sucursal']), $captura);
    /** @var SolicitudCredito $sc */
    $sc = SolicitudCredito::query()->findOrFail($credito->solicitud_credito_id);
    $evento = DB::table('eventos_outbox')->where('tipo', 'originacion.solicitud_lista_para_desembolso')
        ->where('agregado_id', $sc->id)->orderByDesc('id')->first();
    $carga = $evento !== null ? json_decode((string) $evento->carga, true) : ['solicitud_uuid' => $sc->uuid];
    app(CrearSolicitudDesdeOriginacion::class)->handle(new EventoOutbox($evento->uuid ?? (string) Str::uuid7(), $c['empresa']->id, 'originacion.solicitud_lista_para_desembolso', 'solicitud_credito', $sc->id, $carga, null));

    return SolicitudDesembolso::query()->where('credito_id', $credito->id)->firstOrFail();
}

/**
 * Crédito pendiente de desembolso por el flujo real de Originación para un cliente dado.
 *
 * @param  array<string, mixed>  $c
 * @param  array<string, mixed>  $captura
 */
function desCreditoPendiente(array $c, Cliente $cliente, array $captura = []): Credito
{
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

/** @param  array<string, mixed>  $c */
function autorizada(array $c, array $captura = []): SolicitudDesembolso
{
    $s = solicitudDesembolso($c, $captura);

    return app(ServicioSolicitudesDesembolso::class)->autorizar($s, $c['autorizador_usuario']);
}

function cuentaBancariaDesembolsos(): CuentaBancaria
{
    $banco = Banco::query()->firstOrCreate(['clave_banxico' => '012'], ['nombre' => 'BBVA', 'codigo_spei' => '40012']);

    return app(ServicioCuentasBancarias::class)->crear([
        'banco' => $banco->uuid,
        'alias' => 'Dispersión '.Str::random(5),
        'titular' => 'Financiera Ejemplo SA de CV',
        'numero_cuenta' => (string) random_int(10000000, 99999999),
        'tipo' => 'operativa',
    ]);
}

/**
 * Solicitud SPEI autorizada (CLABE de prueba, cuenta de dispersión).
 *
 * @param  array<string, mixed>  $c
 */
function autorizadaSpei(array $c, array $captura = [], ?CuentaBancaria $cuenta = null): SolicitudDesembolso
{
    $s = solicitudDesembolso($c, $captura);
    $cuenta ??= cuentaBancariaDesembolsos();
    app(ServicioSolicitudesDesembolso::class)->actualizarEntrega($s, ['metodo' => 'transferencia_spei', 'clabe' => CLABE_PRUEBA, 'cuenta_bancaria' => $cuenta->uuid], $c['usuario']);

    return app(ServicioSolicitudesDesembolso::class)->autorizar($s->refresh(), $c['autorizador_usuario']);
}

/**
 * Partidas de la póliza del evento: [codigo => ['cargo' => x, 'abono' => y]].
 *
 * @return array<string, array{cargo: string, abono: string}>
 */
function partidasPoliza(string $evento, string $uuid): array
{
    $poliza = Poliza::query()->where('evento_tipo', $evento)->where('evento_uuid', strtolower($uuid))->firstOrFail();
    $r = [];
    foreach (DB::select('SELECT c.codigo, SUM(p.cargo)::text AS cargo, SUM(p.abono)::text AS abono FROM partidas_contables p JOIN cuentas_contables c ON c.id = p.cuenta_id WHERE p.poliza_id = ? GROUP BY c.codigo ORDER BY c.codigo', [$poliza->id]) as $f) {
        $r[(string) $f->codigo] = ['cargo' => (string) $f->cargo, 'abono' => (string) $f->abono];
    }

    return $r;
}

/**
 * Corte abierto real (las tablas de movimientos tienen FK a cortes). Uno por tipo y empresa.
 */
function corteAbiertoPrueba(int $empresaId, string $tipo = 'cartera', string $fecha = '2026-01-31'): int
{
    return (int) DB::table('cortes')->insertGetId([
        'empresa_id' => $empresaId,
        'uuid' => (string) Str::uuid7(),
        'tipo' => $tipo,
        'secuencia' => 1,
        'fecha_corte' => $fecha,
        'estado' => 'abierto',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function claveIdempotencia(): string
{
    return (string) Str::uuid7();
}

/** @return array<string, string> */
function encabezadoIdem(?string $clave = null): array
{
    return ['Idempotency-Key' => $clave ?? claveIdempotencia()];
}

function creditoDe(SolicitudDesembolso $s): Credito
{
    return Credito::query()->findOrFail($s->credito_id);
}

function sesionDe(array $c): SesionCaja
{
    return $c['sesion'];
}
