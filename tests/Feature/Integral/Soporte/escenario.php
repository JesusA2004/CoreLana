<?php

/*
| Escenario integral compartido: una empresa configurada SOLO por la API pública.
|
|   - Sucursal "Oriente" con prefijo de contrato ORI.
|   - Usuarios con los roles BASE del catálogo (CatalogoRolesBase) asignados por POST /seguridad/asignaciones.
|   - Producto individual semanal publicado (12 % anual, sin IVA, cuota nivelada, convención periódica) con
|     APERTURA 2 % y SEGVIDA 150.00 descontados al desembolso.
|   - Política de riesgo general publicada.
*/

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

require_once __DIR__.'/ClienteApi.php';

/**
 * Asigna por la API un rol base a un usuario (nivel empresa o sucursal).
 */
function asignarRolApi(ClienteApiIntegral $api, User $admin, Empresa $empresa, User $usuario, string $rol, ?string $sucursalUuid = null): void
{
    $r = $api->como($admin, $empresa)->postSin('seguridad/asignaciones', array_filter([
        'usuario' => $usuario->uuid,
        'nivel' => $sucursalUuid === null ? 'empresa' : 'sucursal',
        'unidad' => $sucursalUuid,
        'rol' => $rol,
    ]));
    if ($r->status() !== 201) {
        throw new RuntimeException("Asignación {$rol}: ".$r->getContent());
    }
}

/** Límite de autorización por monto para un rol (POST /seguridad/limites). */
function limiteRolApi(ClienteApiIntegral $api, User $admin, Empresa $empresa, string $permiso, string $rol, string $monto = '1000000.00'): void
{
    $r = $api->como($admin, $empresa)->postSin('seguridad/limites', ['permiso' => $permiso, 'rol' => $rol, 'monto_maximo' => $monto]);
    if ($r->status() !== 201) {
        throw new RuntimeException("Límite {$permiso}/{$rol}: ".$r->getContent());
    }
}

function limitesBaseApi(ClienteApiIntegral $api, User $admin, Empresa $empresa): void
{
    $permisos = exigir($api->como($admin, $empresa)->get('seguridad/permisos'), 200, 'permisos');
    $porMonto = collect($permisos)->filter(fn ($p) => (bool) ($p['por_monto'] ?? false))->pluck('nombre')->filter()->values()->all();
    if ($porMonto === []) {
        $porMonto = collect($permisos)->filter(fn ($p) => (bool) ($p['por_monto'] ?? false))->pluck('name')->filter()->values()->all();
    }
    $roles = ['director', 'gerente_regional', 'gerente_sucursal', 'supervisor', 'analista_credito', 'comite', 'ejecutivo',
        'cajero', 'coordinador_caja', 'gestor', 'gestor_volante', 'mesa_control', 'tesorero', 'contador'];
    foreach ($roles as $rol) {
        $detalle = exigir($api->get('seguridad/roles/'.$rol), 200, 'rol '.$rol);
        $suyos = $detalle['permisos'] ?? [];
        foreach (array_intersect($porMonto, $suyos) as $permiso) {
            limiteRolApi($api, $admin, $empresa, $permiso, $rol);
        }
    }
}

/**
 * Exige un estado HTTP y devuelve el JSON. Falla con el cuerpo completo para diagnosticar.
 *
 * @return array<string, mixed>
 */
function exigir(TestResponse $r, int|array $estado, string $paso): array
{
    $estados = (array) $estado;
    if (! in_array($r->status(), $estados, true)) {
        throw new RuntimeException("[{$paso}] se esperaba HTTP ".implode('|', $estados)." y llegó {$r->status()}: ".mb_substr((string) $r->getContent(), 0, 3000));
    }

    $j = (array) $r->json();

    // Sobre uniforme {data: ...} (docs/api.md); se tolera el objeto sin envolver en endpoints de listas planas.
    return array_key_exists('data', $j) && is_array($j['data']) ? $j['data'] : $j;
}

/**
 * Empresa configurada por API hasta tener producto publicado y política de riesgo.
 *
 * @return array<string, mixed>
 */
function escenarioEmpresa(TestCase $prueba, ClienteApiIntegral $api, string $nombre = 'Financiera Integral', string $prefijo = 'ORI'): array
{
    ['empresa' => $empresa, 'admin' => $admin] = plataformaEmpresa($nombre);
    $e = ['empresa' => $empresa, 'admin' => $admin];

    // 1. Estructura: región → sucursal ORI.
    $region = exigir($api->como($admin, $empresa)->postSin('organizacion/regiones', ['clave' => 'R-'.$prefijo, 'nombre' => 'Región '.$prefijo]), 201, 'región');
    $suc = exigir($api->postSin('organizacion/sucursales', [
        'codigo' => 'SUC-'.$prefijo, 'nombre' => 'Sucursal '.$prefijo, 'prefijo_contrato' => $prefijo,
        'region' => $region['uuid'], 'zona_horaria' => 'America/Mexico_City',
    ]), 201, 'sucursal');
    $e['sucursal_uuid'] = $suc['uuid'];

    // 2. Personal con roles base.
    foreach ([
        'ejecutivo' => 'ejecutivo', 'analista' => 'analista_credito', 'comite1' => 'comite', 'gerente' => 'gerente_sucursal',
        'tesorero' => 'tesorero', 'cajero' => 'cajero', 'coordinadora' => 'coordinador_caja', 'gestor' => 'gestor',
        'volante' => 'gestor_volante', 'contador' => 'contador', 'supervisor' => 'supervisor',
    ] as $clave => $rol) {
        $e[$clave] = cuentaUsuario(ucfirst($clave).' '.$prefijo);
        // Tesorería y contabilidad son de empresa; el resto opera en su sucursal (G1 corregido: originación
        // autoriza con el ámbito de la sucursal del prospecto/comité/solicitud).
        asignarRolApi($api, $admin, $empresa, $e[$clave], $rol, in_array($clave, ['tesorero', 'contador'], true) ? null : $e['sucursal_uuid']);
    }

    // Segundo administrador (segregación: quien solicita publicar no publica; quien captura no aprueba).
    $e['admin2'] = cuentaUsuario('Admin2 '.$prefijo);
    asignarRolApi($api, $admin, $empresa, $e['admin2'], 'administrador_empresa');

    // Límites por monto (permisos `por_monto` sin límite se niegan): 1,000,000.00 para cada rol base que los otorga.
    // El catálogo se lee de GET /seguridad/permisos y los roles de GET /seguridad/roles/{rol}.
    limitesBaseApi($api, $admin, $empresa);

    // 3. Catálogos base instalables por API (contabilidad, reglas contables, denominaciones, bancos).
    $api->como($admin, $empresa);
    exigir($api->postSin('contabilidad/catalogo/instalar-base'), [200, 201], 'catálogo contable');
    exigir($api->postSin('desembolsos/reglas-contables/instalar'), [200, 201], 'reglas contables desembolsos');
    exigir($api->postSin('caja/denominaciones/instalar-base'), [200, 201], 'denominaciones');
    exigir($api->postSin('tesoreria/bancos/instalar-catalogo'), [200, 201], 'catálogo de bancos');
    exigir($api->postSin('caja/reglas-contables/instalar'), [200, 201], 'reglas contables caja');

    // 4. Producto semanal publicado (lo arma el admin; lo publica el gerente: segregación).
    $p = exigir($api->postSin('productos', ['clave' => 'IND-SEM', 'nombre' => 'Individual semanal', 'tipo' => 'individual']), 201, 'producto');
    $v = exigir($api->postSin('productos/'.$p['uuid'].'/versiones'), 201, 'versión');
    $vu = $v['uuid'];
    exigir($api->patch('versiones-producto/'.$vu, [
        'monto_minimo' => '1000.00', 'monto_maximo' => '50000.00', 'plazo_minimo' => 4, 'plazo_maximo' => 52,
        'frecuencias' => ['semanal'], 'metodo_amortizacion' => 'cuota_nivelada', 'convencion_dias' => 'periodica',
        'tasa_base_anual' => '0.12', 'tipo_moratorio' => 'factor_ordinaria', 'factor_moratorio' => '1.5',
        'iva_tasa' => '0', 'iva_sobre_interes' => false, 'iva_sobre_moratorios' => false, 'iva_sobre_comisiones' => false,
        'orden_prelacion' => ['interes_moratorio', 'interes_ordinario', 'capital', 'comision', 'seguro'],
        'estrategia_prelacion' => 'por_cuota',
        'politicas' => ['renovacion_permitida' => true, 'renovacion_cuotas_pagadas_minimas' => 0, 'renovacion_liquidar_con_nuevo' => true,
            'reestructura_permitida' => true, 'reestructura_maximo' => 2, 'reestructura_requiere_comite' => false],
        'niveles_autorizacion' => [['nivel' => 1, 'monto_desde' => '0.00', 'monto_hasta' => null, 'instancia' => 'comite', 'aprobaciones_requeridas' => 1]],
    ]), 200, 'configurar versión');
    exigir($api->postSin("versiones-producto/{$vu}/cargos", [
        'clave' => 'APERTURA', 'nombre' => 'Comisión por apertura', 'tipo_concepto' => 'comision', 'momento' => 'al_inicio',
        'forma_cobro' => 'descontado_desembolso', 'tipo_calculo' => 'porcentaje_monto', 'tasa' => '0.02', 'aplica_iva' => false, 'cuenta_contable_concepto' => 'ING.COM',
    ]), 201, 'cargo apertura');
    exigir($api->postSin("versiones-producto/{$vu}/seguros", [
        'clave' => 'SEGVIDA', 'nombre' => 'Seguro de vida', 'aseguradora' => 'Aseguradora Prueba', 'momento' => 'al_inicio',
        'forma_cobro' => 'descontado_desembolso', 'tipo_calculo' => 'monto_fijo', 'monto' => '150.00', 'aplica_iva' => false, 'cuenta_contable_concepto' => 'PAS.SEG',
    ]), 201, 'seguro de vida');
    exigir($api->postSin("versiones-producto/{$vu}/solicitar-publicacion"), [200, 201], 'solicitar publicación');
    exigir($api->como($e['admin2'], $empresa)->postSin("versiones-producto/{$vu}/publicar"), [200, 201], 'publicar versión');
    $e['producto_uuid'] = $p['uuid'];
    $e['version_uuid'] = $vu;

    // 5. Política de riesgo general publicada (persona fuera de listas de control ⇒ aprobar).
    $pol = exigir($api->como($admin, $empresa)->postSin('riesgos/politicas', ['clave' => 'general', 'nombre' => 'Política general', 'reglas' => [
        ['clave' => 'lista', 'variable' => 'en_lista_control', 'operador' => '=', 'valor' => '0', 'resultado_incumplimiento' => 'rechazar', 'explicacion' => 'Persona en lista de control.'],
    ]]), 201, 'política de riesgo');
    exigir($api->postSin('riesgos/politicas/'.$pol['uuid'].'/publicar'), [200, 201], 'publicar política');

    return $e;
}

/**
 * Comité de crédito de la sucursal con una sesión abierta (quórum 1, integrante con rol base `comite`).
 */
function sesionComiteApi(ClienteApiIntegral $api, array &$e): string
{
    if (isset($e['sesion_comite_uuid'])) {
        return $e['sesion_comite_uuid'];
    }
    $c = exigir($api->como($e['admin'], $e['empresa'])->postSin('originacion/comites', [
        'nombre' => 'Comité sucursal', 'quorum' => 1, 'sucursal' => $e['sucursal_uuid'],
        'miembros' => [['usuario' => $e['comite1']->uuid, 'rol' => 'presidente']],
    ]), 201, 'comité');
    $s = exigir($api->postSin('originacion/comites/'.$c['uuid'].'/sesiones', []), [200, 201], 'sesión de comité');

    return $e['sesion_comite_uuid'] = $s['uuid'];
}

/**
 * Prospecto → cliente → solicitud → mesa → investigación → evaluación → dictamen → comité → aprobación →
 * contrato → firmas → lista para desembolso. Todo por API con el usuario del rol correspondiente.
 *
 * @param  array<string, mixed>  $solicitud  campos extra/sobrescritos del alta
 * @return array{solicitud: string, prospecto: ?string, cliente: string, persona: string, detalle: array<string, mixed>}
 */
function originarApi(ClienteApiIntegral $api, array &$e, string $nombre, array $solicitud = [], ?string $clienteUuid = null, ?string $personaUuid = null): array
{
    $emp = $e['empresa'];
    $prospectoUuid = null;
    if ($clienteUuid === null) {
        $api->como($e['ejecutivo'], $emp);
        $pr = exigir($api->post('originacion/prospectos', ['nombre_completo' => $nombre, 'origen' => 'sucursal', 'sucursal' => $e['sucursal_uuid'], 'telefono' => '5512345678']), 201, 'prospecto');
        [$nombres, $apellido1, $apellido2] = array_pad(explode(' ', $nombre, 3), 3, null);
        $prospectoUuid = (string) $pr['uuid'];
        $conv = exigir($api->post('originacion/prospectos/'.$pr['uuid'].'/convertir', [
            'datos_persona' => ['tipo' => 'fisica', 'nombres' => $nombres, 'primer_apellido' => $apellido1, 'segundo_apellido' => $apellido2, 'fecha_nacimiento' => '1985-05-10'],
            'segmento' => 'A',
        ]), 200, 'convertir prospecto');
        $clienteUuid = (string) $conv['cliente'];
        $personaUuid = (string) $conv['persona'];
    }

    $api->como($e['ejecutivo'], $emp);
    $s = exigir($api->post('originacion/solicitudes', array_merge([
        'cliente' => $clienteUuid, 'producto' => $e['producto_uuid'], 'sucursal' => $e['sucursal_uuid'], 'gestor' => $e['gestor']->uuid,
        'monto' => '10000.00', 'plazo' => 4, 'frecuencia' => 'semanal', 'destino' => 'capital_trabajo', 'canal' => 'sucursal',
        'fecha_desembolso_estimada' => now()->toDateString(), 'fecha_primer_pago_estimada' => now()->addWeek()->toDateString(),
    ], $solicitud)), 201, 'alta de solicitud');
    $su = $s['uuid'];

    // El ejecutivo envía a revisión; mesa de control e investigación las hace el analista de crédito.
    exigir($api->post("originacion/solicitudes/{$su}/enviar_a_revision"), 200, 'enviar a revisión');
    $api->como($e['analista'], $emp);
    exigir($api->post("originacion/solicitudes/{$su}/validar_mesa"), 200, 'validar mesa');
    exigir($api->put("originacion/solicitudes/{$su}/estudio", [
        'ingreso_principal_mensual' => '35000.00', 'otros_ingresos_mensuales' => '0.00', 'gastos_familiares_mensuales' => '5000.00',
        'renta_vivienda_mensual' => '0.00', 'pagos_deudas_mensuales' => '0.00', 'otros_egresos_mensuales' => '0.00', 'fuente_ingresos' => 'negocio_propio',
    ]), [200, 201], 'estudio socioeconómico');
    $vis = exigir($api->post("originacion/solicitudes/{$su}/visitas", ['tipo' => 'domicilio', 'programada_para' => now()->addHour()->toIso8601String(), 'investigador' => $e['analista']->uuid]), 201, 'programar visita');
    exigir($api->post('originacion/visitas/'.$vis['uuid'].'/resultado', ['resultado' => 'positiva']), [200, 201], 'resultado de visita');
    exigir($api->post("originacion/solicitudes/{$su}/registrar_investigacion"), 200, 'concluir investigación');
    exigir($api->post("originacion/solicitudes/{$su}/evaluar"), [200, 201], 'evaluar');
    exigir($api->post("originacion/solicitudes/{$su}/dictaminar", ['recomendacion' => 'aprobar', 'justificacion' => 'Capacidad de pago suficiente y visita positiva.']), [200, 201], 'dictaminar');

    // Comité (instancia del producto para cualquier monto).
    $sesion = sesionComiteApi($api, $e);
    exigir($api->como($e['analista'], $emp)->post("originacion/solicitudes/{$su}/enviar_a_comite", ['sesion' => $sesion]), 200, 'enviar a comité');
    exigir($api->como($e['comite1'], $emp)->post("originacion/solicitudes/{$su}/votar", ['voto' => 'a_favor', 'comentario' => 'Procede']), [200, 201], 'voto de comité');

    // Formalización (analista).
    $api->como($e['analista'], $emp);
    exigir($api->post("originacion/solicitudes/{$su}/generar_contrato"), [200, 201], 'generar contrato');
    exigir($api->post("originacion/solicitudes/{$su}/registrar_firma", ['rol' => 'titular', 'persona' => $personaUuid, 'metodo' => 'autografa']), [200, 201], 'firma titular');
    exigir($api->post("originacion/solicitudes/{$su}/registrar_firma", ['rol' => 'empresa', 'metodo' => 'autografa']), [200, 201], 'firma empresa');
    $lista = exigir($api->post("originacion/solicitudes/{$su}/marcar_lista"), 200, 'lista para desembolso');

    $detalle = exigir($api->get("originacion/solicitudes/{$su}"), 200, 'detalle de solicitud');

    return ['solicitud' => $su, 'prospecto' => $prospectoUuid, 'cliente' => $clienteUuid, 'persona' => (string) $personaUuid, 'detalle' => $detalle];
}

/**
 * Cuenta bancaria operativa (Bancos 1.1.02), bóveda de la coordinadora y caja de sucursal del cajero,
 * con la sesión del cajero abierta y fondeada por Tesorería (fondeo cuenta → caja).
 */
function prepararCajaApi(ClienteApiIntegral $api, array &$e, string $fondeo = '20000.00'): void
{
    $emp = $e['empresa'];
    $api->como($e['admin'], $emp);
    $bancos = exigir($api->get('tesoreria/bancos'), 200, 'bancos');
    $banco = collect($bancos)->firstWhere('clave_banxico', '012') ?? $bancos[0];
    $cuentas = exigir($api->get('contabilidad/cuentas?por_pagina=100'), 200, 'cuentas contables');
    $bancosContable = collect($cuentas)->firstWhere('codigo', '1.1.02');
    $cb = exigir($api->postSin('tesoreria/cuentas-bancarias', array_filter([
        'banco' => $banco['uuid'], 'alias' => 'Operativa', 'titular' => 'Financiera Integral SA de CV', 'numero_cuenta' => '0123456789',
        'clabe' => '012180001234567899', 'tipo' => 'operativa', 'saldo_apertura' => '500000.00', 'fecha_apertura' => '2026-01-01',
        'cuenta_contable' => $bancosContable['uuid'] ?? null,
    ])), 201, 'cuenta bancaria');
    $e['cuenta_bancaria_uuid'] = $cb['uuid'];

    $boveda = exigir($api->post('caja/cajas', [
        'codigo' => 'BOV-'.substr($e['sucursal_uuid'], -4), 'nombre' => 'Bóveda sucursal', 'tipo' => 'boveda', 'sucursal_uuid' => $e['sucursal_uuid'],
        'limite_efectivo' => '500000.00', 'requiere_ciclo_diario' => false, 'encargado_uuid' => $e['coordinadora']->uuid,
    ]), 201, 'bóveda');
    $e['boveda_uuid'] = $boveda['uuid'];
    $caja = exigir($api->post('caja/cajas', [
        'codigo' => 'CAJ-'.substr($e['sucursal_uuid'], -4), 'nombre' => 'Caja 1', 'tipo' => 'sucursal', 'sucursal_uuid' => $e['sucursal_uuid'],
        'limite_efectivo' => '100000.00', 'fondo_fijo' => '0.00', 'permite_pagos' => true, 'permite_desembolsos' => true,
        'requiere_ciclo_diario' => false, 'encargado_uuid' => $e['cajero']->uuid,
    ]), 201, 'caja del cajero');
    $e['caja_uuid'] = $caja['uuid'];

    // La coordinadora abre su bóveda (recibe entregas); el cajero abre su caja.
    $e['sesion_boveda_uuid'] = exigir($api->como($e['coordinadora'], $emp)->post('caja/cajas/'.$e['boveda_uuid'].'/sesiones', ['conteo' => [], 'observaciones' => 'Apertura bóveda']), 201, 'apertura bóveda')['uuid'];
    $e['sesion_caja_uuid'] = exigir($api->como($e['cajero'], $emp)->post('caja/cajas/'.$e['caja_uuid'].'/sesiones', ['conteo' => [], 'observaciones' => 'Apertura']), 201, 'apertura caja')['uuid'];

    // Fondeo de Tesorería a la caja: solicita tesorero → autoriza admin2 → envía tesorero → el cajero confirma
    // la recepción y el efectivo entra a su sesión (movimiento fondeo_entrada; la póliza es de Tesorería).
    $f = exigir($api->como($e['tesorero'], $emp)->post('tesoreria/fondeos', [
        'cuenta_origen' => $e['cuenta_bancaria_uuid'], 'destino_tipo' => 'caja', 'sucursal' => $e['sucursal_uuid'], 'caja_uuid' => $e['caja_uuid'],
        'monto' => $fondeo, 'medio' => 'efectivo', 'concepto' => 'Fondeo para desembolsos',
    ]), 201, 'solicitar fondeo');
    exigir($api->como($e['admin2'], $emp)->post('tesoreria/fondeos/'.$f['uuid'].'/autorizar'), [200, 201], 'autorizar fondeo');
    exigir($api->como($e['tesorero'], $emp)->post('tesoreria/fondeos/'.$f['uuid'].'/enviar'), [200, 201], 'enviar fondeo');
    exigir($api->como($e['cajero'], $emp)->post('tesoreria/fondeos/'.$f['uuid'].'/confirmar-recepcion'), [200, 201], 'recibir fondeo');
}

/**
 * Desembolso en efectivo de una solicitud lista: relevo del outbox (Créditos + Desembolsos crean crédito y
 * solicitud de desembolso), autoriza el gerente, ejecuta el cajero en su caja.
 *
 * @return array{solicitud_desembolso: array<string, mixed>, desembolso: array<string, mixed>}
 */
function desembolsarEfectivoApi(ClienteApiIntegral $api, array &$e, string $numeroContrato): array
{
    $emp = $e['empresa'];
    relevarOutbox();
    $lista = exigir($api->como($e['tesorero'], $emp)->get('desembolsos/solicitudes?estado=pendiente'), 200, 'solicitudes de desembolso');
    $sd = collect($lista)->first(fn ($s) => ($s['credito']['numero_contrato'] ?? null) === $numeroContrato);
    if (! is_array($sd)) {
        throw new RuntimeException('No se creó la solicitud de desembolso: '.json_encode($lista));
    }
    exigir($api->como($e['tesorero'], $emp)->post('desembolsos/solicitudes/'.$sd['uuid'].'/autorizar', ['comentario' => 'Autorizado']), [200, 201], 'autorizar desembolso');
    $d = exigir($api->como($e['cajero'], $emp)->post('desembolsos/solicitudes/'.$sd['uuid'].'/ejecutar-efectivo', ['caja' => $e['caja_uuid']]), [200, 201], 'ejecutar desembolso');

    return ['solicitud_desembolso' => $sd, 'desembolso' => $d];
}

/**
 * Conteo por denominaciones (MXN) de un monto, de mayor a menor (algoritmo voraz).
 *
 * @return list<array{tipo: string, valor: string, cantidad: int}>
 */
function conteo(string $monto): array
{
    // Sin floats: el monto llega como cadena decimal con 2 decimales.
    [$enteros, $fraccion] = array_pad(explode('.', $monto, 2), 2, '0');
    $centavos = (int) $enteros * 100 + (int) str_pad(substr($fraccion, 0, 2), 2, '0');
    $r = [];
    foreach ([['billete', 100000], ['billete', 50000], ['billete', 20000], ['billete', 10000], ['billete', 5000], ['billete', 2000],
        ['moneda', 1000], ['moneda', 500], ['moneda', 200], ['moneda', 100], ['moneda', 50], ['moneda', 20], ['moneda', 10]] as [$tipo, $valor]) {
        $n = intdiv($centavos, $valor);
        if ($n > 0) {
            $r[] = ['tipo' => $tipo, 'valor' => number_format($valor / 100, 2, '.', ''), 'cantidad' => $n];
            $centavos -= $n * $valor;
        }
    }
    if ($centavos !== 0) {
        throw new LogicException("Monto {$monto} no representable en denominaciones.");
    }

    return $r;
}

/**
 * Campo: caja propia (tipo gestor, móvil) del gestor titular y del gestor volante, y la ruta R1 de la sucursal
 * con su caja (`rutas.caja_id`) y el gestor titular. Ambos abren su sesión.
 */
function prepararCampoApi(ClienteApiIntegral $api, array &$e): void
{
    $emp = $e['empresa'];
    foreach (['gestor' => 'GES', 'volante' => 'VOL'] as $quien => $cod) {
        $c = exigir($api->como($e['admin'], $emp)->post('caja/cajas', [
            'codigo' => $cod.'-'.substr($e['sucursal_uuid'], -4), 'nombre' => 'Caja '.$quien, 'tipo' => 'gestor', 'modalidad' => 'movil',
            'sucursal_uuid' => $e['sucursal_uuid'], 'limite_efectivo' => '50000.00', 'permite_pagos' => true, 'permite_desembolsos' => false,
            'requiere_ciclo_diario' => false, 'encargado_uuid' => $e[$quien]->uuid,
        ]), 201, 'caja '.$quien);
        $e['caja_'.$quien.'_uuid'] = $c['uuid'];
        $e['sesion_'.$quien.'_uuid'] = exigir($api->como($e[$quien], $emp)->post('caja/cajas/'.$c['uuid'].'/sesiones', ['conteo' => []]), 201, 'apertura caja '.$quien)['uuid'];
    }
    $r = exigir($api->como($e['admin'], $emp)->postSin('rutas', [
        'clave' => 'R1', 'nombre' => 'Ruta Centro', 'sucursal_uuid' => $e['sucursal_uuid'], 'gestor_titular_uuid' => $e['gestor']->uuid,
        'dias_operacion' => [1, 2, 3, 4, 5, 6], 'caja_uuid' => $e['caja_gestor_uuid'],
    ]), 201, 'ruta R1');
    $e['ruta_uuid'] = $r['uuid'];
}

function idem(): string
{
    return (string) Str::uuid7();
}
