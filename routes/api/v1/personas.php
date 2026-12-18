<?php

use App\Dominios\Personas\Http\Controladores\BloqueosControlador;
use App\Dominios\Personas\Http\Controladores\ClientesControlador;
use App\Dominios\Personas\Http\Controladores\ColaboradoresControlador;
use App\Dominios\Personas\Http\Controladores\DatosPersonaControlador;
use App\Dominios\Personas\Http\Controladores\DocumentosControlador;
use App\Dominios\Personas\Http\Controladores\IntegracionPeopleControlador;
use App\Dominios\Personas\Http\Controladores\PersonasControlador;
use App\Dominios\Personas\Http\Controladores\RegistroClienteControlador;
use App\Dominios\Personas\Http\Controladores\WebhookPeopleControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1 — dominio Personas  (/api/v1/..., nombres api.v1.personas.*)
|--------------------------------------------------------------------------
| Solo uuid en URLs. Autorización en cada acción vía App\Nucleo\Seguridad\Autorizador.
| La empresa en contexto la fija EstablecerContextoEmpresa (Seguridad) tras auth:sanctum.
*/

// ---- Públicas: registro de cliente por QR (sin auto-registro abierto) -----------------
Route::prefix('registro-cliente')->name('personas.registro_cliente.')->middleware('throttle:10,1')->group(function () {
    Route::post('validar', [RegistroClienteControlador::class, 'validar'])->name('validar');
    Route::post('completar', [RegistroClienteControlador::class, 'completar'])->name('completar');
});

// ---- Webhook de People (firma HMAC, idempotente por id_evento) ----------------------
Route::post('integraciones/people/webhook/{empresa}', WebhookPeopleControlador::class)
    ->middleware('throttle:120,1')
    ->name('personas.people.webhook');

// ---- Autenticadas ------------------------------------------------------------------
Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])->name('personas.')->group(function () {
    Route::get('personas', [PersonasControlador::class, 'index'])->name('personas.index');
    Route::post('personas', [PersonasControlador::class, 'store'])->name('personas.store');
    Route::get('personas/{persona}', [PersonasControlador::class, 'show'])->whereUuid('persona')->name('personas.show');
    Route::patch('personas/{persona}', [PersonasControlador::class, 'update'])->whereUuid('persona')->name('personas.update');
    Route::get('personas/{persona}/duplicados', [PersonasControlador::class, 'duplicados'])->whereUuid('persona')->name('personas.duplicados');
    Route::post('personas/{persona}/fusiones', [PersonasControlador::class, 'solicitarFusion'])->whereUuid('persona')->name('personas.fusiones.solicitar');
    Route::post('fusiones/{solicitud}/aplicar', [PersonasControlador::class, 'aplicarFusion'])->whereUuid('solicitud')->name('fusiones.aplicar');

    // Datos de la persona
    Route::get('personas/{persona}/{tipo}', [DatosPersonaControlador::class, 'index'])
        ->whereUuid('persona')
        ->whereIn('tipo', ['domicilios', 'contactos', 'identificaciones', 'referencias', 'relaciones', 'consentimientos'])
        ->name('personas.datos.index');
    Route::post('personas/{persona}/domicilios', [DatosPersonaControlador::class, 'guardarDomicilio'])->whereUuid('persona')->name('domicilios.store');
    Route::post('personas/{persona}/contactos', [DatosPersonaControlador::class, 'guardarContacto'])->whereUuid('persona')->name('contactos.store');
    Route::post('personas/{persona}/identificaciones', [DatosPersonaControlador::class, 'guardarIdentificacion'])->whereUuid('persona')->name('identificaciones.store');
    Route::post('personas/{persona}/referencias', [DatosPersonaControlador::class, 'guardarReferencia'])->whereUuid('persona')->name('referencias.store');
    Route::post('personas/{persona}/relaciones', [DatosPersonaControlador::class, 'guardarRelacion'])->whereUuid('persona')->name('relaciones.store');
    Route::post('relaciones/{relacion}/cerrar', [DatosPersonaControlador::class, 'cerrarRelacion'])->whereUuid('relacion')->name('relaciones.cerrar');
    Route::post('personas/{persona}/consentimientos', [DatosPersonaControlador::class, 'registrarConsentimiento'])->whereUuid('persona')->name('consentimientos.store');
    Route::post('consentimientos/{consentimiento}/revocar', [DatosPersonaControlador::class, 'revocarConsentimiento'])->whereUuid('consentimiento')->name('consentimientos.revocar');

    // Documentos
    Route::get('personas/{persona}/documentos', [DocumentosControlador::class, 'index'])->whereUuid('persona')->name('documentos.index');
    Route::post('personas/{persona}/documentos', [DocumentosControlador::class, 'store'])->whereUuid('persona')->name('documentos.store');
    Route::get('documentos/{documento}/descarga', [DocumentosControlador::class, 'descargar'])->whereUuid('documento')->name('documentos.descargar');
    Route::post('documentos/{documento}/validacion', [DocumentosControlador::class, 'validar'])->whereUuid('documento')->name('documentos.validar');

    // Bloqueos
    Route::get('personas/{persona}/bloqueos', [BloqueosControlador::class, 'index'])->whereUuid('persona')->name('bloqueos.index');
    Route::post('personas/{persona}/bloqueos', [BloqueosControlador::class, 'store'])->whereUuid('persona')->name('bloqueos.store');
    Route::get('personas/{persona}/bloqueos/verificacion', [BloqueosControlador::class, 'verificar'])->whereUuid('persona')->name('bloqueos.verificar');
    Route::post('bloqueos/{bloqueo}/levantar', [BloqueosControlador::class, 'levantar'])->whereUuid('bloqueo')->name('bloqueos.levantar');

    // Clientes
    Route::get('clientes', [ClientesControlador::class, 'index'])->name('clientes.index');
    Route::post('clientes', [ClientesControlador::class, 'store'])->name('clientes.store');
    Route::get('clientes/{cliente}', [ClientesControlador::class, 'show'])->whereUuid('cliente')->name('clientes.show');
    Route::patch('clientes/{cliente}', [ClientesControlador::class, 'update'])->whereUuid('cliente')->name('clientes.update');
    Route::post('clientes/{cliente}/estado', [ClientesControlador::class, 'cambiarEstado'])->whereUuid('cliente')->name('clientes.estado');
    Route::get('clientes/{cliente}/vista-integral', [ClientesControlador::class, 'vistaIntegral'])->whereUuid('cliente')->name('clientes.vista_integral');
    Route::get('clientes/{cliente}/invitaciones', [ClientesControlador::class, 'invitaciones'])->whereUuid('cliente')->name('invitaciones.index');
    Route::post('clientes/{cliente}/invitaciones', [ClientesControlador::class, 'emitirInvitacion'])->whereUuid('cliente')->name('invitaciones.emitir');
    Route::post('invitaciones/{invitacion}/revocar', [ClientesControlador::class, 'revocarInvitacion'])->whereUuid('invitacion')->name('invitaciones.revocar');

    // Colaboradores y puestos
    Route::get('colaboradores', [ColaboradoresControlador::class, 'index'])->name('colaboradores.index');
    Route::post('colaboradores', [ColaboradoresControlador::class, 'store'])->name('colaboradores.store');
    Route::post('colaboradores/sincronizacion-people', [ColaboradoresControlador::class, 'sincronizarPeople'])->name('colaboradores.sincronizar_people');
    Route::get('integraciones/people/sucursales', [IntegracionPeopleControlador::class, 'sucursales'])->name('people.sucursales');
    Route::put('integraciones/people/sucursales/{peopleSucursal}', [IntegracionPeopleControlador::class, 'mapearSucursal'])->whereNumber('peopleSucursal')->name('people.sucursales.mapear');
    Route::get('colaboradores/{colaborador}', [ColaboradoresControlador::class, 'show'])->whereUuid('colaborador')->name('colaboradores.show');
    Route::patch('colaboradores/{colaborador}', [ColaboradoresControlador::class, 'update'])->whereUuid('colaborador')->name('colaboradores.update');
    Route::post('colaboradores/{colaborador}/baja', [ColaboradoresControlador::class, 'baja'])->whereUuid('colaborador')->name('colaboradores.baja');
    Route::post('colaboradores/{colaborador}/reactivar', [ColaboradoresControlador::class, 'reactivar'])->whereUuid('colaborador')->name('colaboradores.reactivar');
    Route::get('puestos', [ColaboradoresControlador::class, 'puestos'])->name('puestos.index');
    Route::post('puestos', [ColaboradoresControlador::class, 'crearPuesto'])->name('puestos.store');
    Route::patch('puestos/{puesto}', [ColaboradoresControlador::class, 'editarPuesto'])->whereUuid('puesto')->name('puestos.update');
});
