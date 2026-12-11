<?php

use App\Dominios\Personas\Http\Controladores\BloqueosControlador;
use App\Dominios\Personas\Http\Controladores\ClientesControlador;
use App\Dominios\Personas\Http\Controladores\ColaboradoresControlador;
use App\Dominios\Personas\Http\Controladores\DatosPersonaControlador;
use App\Dominios\Personas\Http\Controladores\DocumentosControlador;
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
    Route::get('personas/{persona}', [PersonasControlador::class, 'show'])->name('personas.show');
    Route::patch('personas/{persona}', [PersonasControlador::class, 'update'])->name('personas.update');
    Route::get('personas/{persona}/duplicados', [PersonasControlador::class, 'duplicados'])->name('personas.duplicados');
    Route::post('personas/{persona}/fusiones', [PersonasControlador::class, 'solicitarFusion'])->name('personas.fusiones.solicitar');
    Route::post('fusiones/{solicitud}/aplicar', [PersonasControlador::class, 'aplicarFusion'])->name('fusiones.aplicar');

    // Datos de la persona
    Route::get('personas/{persona}/{tipo}', [DatosPersonaControlador::class, 'index'])
        ->whereIn('tipo', ['domicilios', 'contactos', 'identificaciones', 'referencias', 'relaciones', 'consentimientos'])
        ->name('personas.datos.index');
    Route::post('personas/{persona}/domicilios', [DatosPersonaControlador::class, 'guardarDomicilio'])->name('domicilios.store');
    Route::post('personas/{persona}/contactos', [DatosPersonaControlador::class, 'guardarContacto'])->name('contactos.store');
    Route::post('personas/{persona}/identificaciones', [DatosPersonaControlador::class, 'guardarIdentificacion'])->name('identificaciones.store');
    Route::post('personas/{persona}/referencias', [DatosPersonaControlador::class, 'guardarReferencia'])->name('referencias.store');
    Route::post('personas/{persona}/relaciones', [DatosPersonaControlador::class, 'guardarRelacion'])->name('relaciones.store');
    Route::post('relaciones/{relacion}/cerrar', [DatosPersonaControlador::class, 'cerrarRelacion'])->name('relaciones.cerrar');
    Route::post('personas/{persona}/consentimientos', [DatosPersonaControlador::class, 'registrarConsentimiento'])->name('consentimientos.store');
    Route::post('consentimientos/{consentimiento}/revocar', [DatosPersonaControlador::class, 'revocarConsentimiento'])->name('consentimientos.revocar');

    // Documentos
    Route::get('personas/{persona}/documentos', [DocumentosControlador::class, 'index'])->name('documentos.index');
    Route::post('personas/{persona}/documentos', [DocumentosControlador::class, 'store'])->name('documentos.store');
    Route::get('documentos/{documento}/descarga', [DocumentosControlador::class, 'descargar'])->name('documentos.descargar');
    Route::post('documentos/{documento}/validacion', [DocumentosControlador::class, 'validar'])->name('documentos.validar');

    // Bloqueos
    Route::get('personas/{persona}/bloqueos', [BloqueosControlador::class, 'index'])->name('bloqueos.index');
    Route::post('personas/{persona}/bloqueos', [BloqueosControlador::class, 'store'])->name('bloqueos.store');
    Route::get('personas/{persona}/bloqueos/verificacion', [BloqueosControlador::class, 'verificar'])->name('bloqueos.verificar');
    Route::post('bloqueos/{bloqueo}/levantar', [BloqueosControlador::class, 'levantar'])->name('bloqueos.levantar');

    // Clientes
    Route::get('clientes', [ClientesControlador::class, 'index'])->name('clientes.index');
    Route::post('clientes', [ClientesControlador::class, 'store'])->name('clientes.store');
    Route::get('clientes/{cliente}', [ClientesControlador::class, 'show'])->name('clientes.show');
    Route::patch('clientes/{cliente}', [ClientesControlador::class, 'update'])->name('clientes.update');
    Route::post('clientes/{cliente}/estado', [ClientesControlador::class, 'cambiarEstado'])->name('clientes.estado');
    Route::get('clientes/{cliente}/vista-integral', [ClientesControlador::class, 'vistaIntegral'])->name('clientes.vista_integral');
    Route::get('clientes/{cliente}/invitaciones', [ClientesControlador::class, 'invitaciones'])->name('invitaciones.index');
    Route::post('clientes/{cliente}/invitaciones', [ClientesControlador::class, 'emitirInvitacion'])->name('invitaciones.emitir');
    Route::post('invitaciones/{invitacion}/revocar', [ClientesControlador::class, 'revocarInvitacion'])->name('invitaciones.revocar');

    // Colaboradores y puestos
    Route::get('colaboradores', [ColaboradoresControlador::class, 'index'])->name('colaboradores.index');
    Route::post('colaboradores', [ColaboradoresControlador::class, 'store'])->name('colaboradores.store');
    Route::post('colaboradores/sincronizacion-people', [ColaboradoresControlador::class, 'sincronizarPeople'])->name('colaboradores.sincronizar_people');
    Route::get('colaboradores/{colaborador}', [ColaboradoresControlador::class, 'show'])->name('colaboradores.show');
    Route::patch('colaboradores/{colaborador}', [ColaboradoresControlador::class, 'update'])->name('colaboradores.update');
    Route::post('colaboradores/{colaborador}/baja', [ColaboradoresControlador::class, 'baja'])->name('colaboradores.baja');
    Route::post('colaboradores/{colaborador}/reactivar', [ColaboradoresControlador::class, 'reactivar'])->name('colaboradores.reactivar');
    Route::get('puestos', [ColaboradoresControlador::class, 'puestos'])->name('puestos.index');
    Route::post('puestos', [ColaboradoresControlador::class, 'crearPuesto'])->name('puestos.store');
    Route::patch('puestos/{puesto}', [ColaboradoresControlador::class, 'editarPuesto'])->name('puestos.update');
});
