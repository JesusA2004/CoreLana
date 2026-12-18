<?php

use App\Dominios\Originacion\Http\Controladores\ComitesControlador;
use App\Dominios\Originacion\Http\Controladores\ConfiguracionControlador;
use App\Dominios\Originacion\Http\Controladores\ContratosControlador;
use App\Dominios\Originacion\Http\Controladores\InvestigacionControlador;
use App\Dominios\Originacion\Http\Controladores\MetricasControlador;
use App\Dominios\Originacion\Http\Controladores\ProspectosControlador;
use App\Dominios\Originacion\Http\Controladores\SolicitudesControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Originación (prefijo /api/v1/originacion, nombre api.v1.originacion.*).
| UUID públicos; decimales como cadena; paginación por cursor (?cursor=, ?por_pagina=).
| Idempotency-Key obligatoria en altas y decisiones (POST marcados con [idem]).
*/

Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])->prefix('originacion')->name('originacion.')->group(function () {
    // Prospectos
    Route::get('prospectos', [ProspectosControlador::class, 'index'])->name('prospectos.index');
    Route::post('prospectos', [ProspectosControlador::class, 'store'])->name('prospectos.store'); // [idem]
    Route::get('prospectos/{prospecto}', [ProspectosControlador::class, 'show'])->name('prospectos.show');
    Route::patch('prospectos/{prospecto}', [ProspectosControlador::class, 'update'])->name('prospectos.update');
    Route::post('prospectos/{prospecto}/convertir', [ProspectosControlador::class, 'convertir'])->name('prospectos.convertir');
    Route::post('prospectos/{prospecto}/descartar', [ProspectosControlador::class, 'descartar'])->name('prospectos.descartar');

    // Simulación previa (sin persistir)
    Route::post('simulaciones', [SolicitudesControlador::class, 'simular'])->name('simulaciones.simular');

    // Solicitudes
    Route::get('solicitudes', [SolicitudesControlador::class, 'index'])->name('solicitudes.index');
    Route::post('solicitudes', [SolicitudesControlador::class, 'store'])->name('solicitudes.store'); // [idem]
    Route::get('solicitudes/{solicitud}', [SolicitudesControlador::class, 'show'])->name('solicitudes.show');
    Route::patch('solicitudes/{solicitud}', [SolicitudesControlador::class, 'update'])->name('solicitudes.update');
    Route::get('solicitudes/{solicitud}/historial', [SolicitudesControlador::class, 'historial'])->name('solicitudes.historial');
    Route::get('solicitudes/{solicitud}/verificaciones', [SolicitudesControlador::class, 'verificaciones'])->name('solicitudes.verificaciones');
    Route::get('solicitudes/{solicitud}/fuentes-fondeo', [SolicitudesControlador::class, 'fuentesFondeo'])->name('solicitudes.fuentes_fondeo');
    Route::post('solicitudes/{solicitud}/etiquetas', [SolicitudesControlador::class, 'etiquetas'])->name('solicitudes.etiquetas');
    Route::post('solicitudes/{solicitud}/subestatus', [SolicitudesControlador::class, 'subestatus'])->name('solicitudes.subestatus');

    // Acciones de la máquina de estados
    Route::post('solicitudes/{solicitud}/enviar_a_revision', [SolicitudesControlador::class, 'enviarARevision'])->name('solicitudes.enviar_a_revision');
    Route::post('solicitudes/{solicitud}/validar_mesa', [SolicitudesControlador::class, 'validarMesa'])->name('solicitudes.validar_mesa');
    Route::post('solicitudes/{solicitud}/registrar_investigacion', [SolicitudesControlador::class, 'registrarInvestigacion'])->name('solicitudes.registrar_investigacion');
    Route::post('solicitudes/{solicitud}/evaluar', [SolicitudesControlador::class, 'evaluar'])->name('solicitudes.evaluar');
    Route::post('solicitudes/{solicitud}/dictaminar', [SolicitudesControlador::class, 'dictaminar'])->name('solicitudes.dictaminar');
    Route::post('solicitudes/{solicitud}/enviar_a_comite', [SolicitudesControlador::class, 'enviarAComite'])->name('solicitudes.enviar_a_comite');
    Route::post('solicitudes/{solicitud}/votar', [SolicitudesControlador::class, 'votar'])->name('solicitudes.votar'); // [idem]
    Route::post('solicitudes/{solicitud}/excepciones', [SolicitudesControlador::class, 'excepcion'])->name('solicitudes.excepciones');
    Route::post('solicitudes/{solicitud}/aprobar', [SolicitudesControlador::class, 'aprobar'])->name('solicitudes.aprobar'); // [idem]
    Route::post('solicitudes/{solicitud}/devolver', [SolicitudesControlador::class, 'devolver'])->name('solicitudes.devolver');
    Route::post('solicitudes/{solicitud}/rechazar', [SolicitudesControlador::class, 'rechazar'])->name('solicitudes.rechazar');
    Route::post('solicitudes/{solicitud}/contraproponer', [SolicitudesControlador::class, 'contraproponer'])->name('solicitudes.contraproponer'); // [idem]
    Route::post('solicitudes/{solicitud}/aceptar_contrapropuesta', [SolicitudesControlador::class, 'aceptarContrapropuesta'])->name('solicitudes.aceptar_contrapropuesta');
    Route::post('solicitudes/{solicitud}/rechazar_contrapropuesta', [SolicitudesControlador::class, 'rechazarContrapropuesta'])->name('solicitudes.rechazar_contrapropuesta');
    Route::post('solicitudes/{solicitud}/cancelar', [SolicitudesControlador::class, 'cancelar'])->name('solicitudes.cancelar');
    Route::post('solicitudes/{solicitud}/generar_contrato', [SolicitudesControlador::class, 'generarContrato'])->name('solicitudes.generar_contrato'); // [idem]
    Route::post('solicitudes/{solicitud}/registrar_firma', [SolicitudesControlador::class, 'registrarFirma'])->name('solicitudes.registrar_firma'); // [idem]
    Route::post('solicitudes/{solicitud}/marcar_lista', [SolicitudesControlador::class, 'marcarLista'])->name('solicitudes.marcar_lista');

    // Investigación: estudio, visitas, avales y garantías
    Route::put('solicitudes/{solicitud}/estudio', [InvestigacionControlador::class, 'estudio'])->name('estudio.guardar');
    Route::post('solicitudes/{solicitud}/visitas', [InvestigacionControlador::class, 'programarVisita'])->name('visitas.programar');
    Route::post('visitas/{visita}/resultado', [InvestigacionControlador::class, 'registrarVisita'])->name('visitas.resultado');
    Route::post('visitas/{visita}/cancelar', [InvestigacionControlador::class, 'cancelarVisita'])->name('visitas.cancelar');
    Route::post('solicitudes/{solicitud}/avales', [InvestigacionControlador::class, 'agregarAval'])->name('avales.agregar');
    Route::delete('avales/{aval}', [InvestigacionControlador::class, 'retirarAval'])->name('avales.retirar');
    Route::post('solicitudes/{solicitud}/garantias', [InvestigacionControlador::class, 'agregarGarantia'])->name('garantias.agregar');
    Route::delete('garantias/{garantia}', [InvestigacionControlador::class, 'retirarGarantia'])->name('garantias.retirar');

    // Comités
    Route::get('comites', [ComitesControlador::class, 'index'])->name('comites.index');
    Route::post('comites', [ComitesControlador::class, 'store'])->name('comites.store');
    Route::post('comites/{comite}/miembros', [ComitesControlador::class, 'agregarMiembro'])->name('comites.miembros.agregar');
    Route::delete('miembros-comite/{miembro}', [ComitesControlador::class, 'retirarMiembro'])->name('comites.miembros.retirar');
    Route::post('comites/{comite}/sesiones', [ComitesControlador::class, 'abrirSesion'])->name('sesiones.abrir');
    Route::get('sesiones-comite', [ComitesControlador::class, 'sesiones'])->name('sesiones.index');
    Route::get('sesiones-comite/{sesion}', [ComitesControlador::class, 'showSesion'])->name('sesiones.show');
    Route::post('sesiones-comite/{sesion}/cerrar', [ComitesControlador::class, 'cerrarSesion'])->name('sesiones.cerrar');

    // Contratos
    Route::get('contratos', [ContratosControlador::class, 'index'])->name('contratos.index');
    Route::get('contratos/{contrato}', [ContratosControlador::class, 'show'])->name('contratos.show');
    Route::get('contratos/{contrato}/descargar', [ContratosControlador::class, 'descargar'])->name('contratos.descargar');

    // Configuración
    Route::get('reglas-evaluacion', [ConfiguracionControlador::class, 'reglas'])->name('reglas.index');
    Route::post('reglas-evaluacion', [ConfiguracionControlador::class, 'publicarRegla'])->name('reglas.publicar');
    Route::post('reglas-evaluacion/{regla}/retirar', [ConfiguracionControlador::class, 'retirarRegla'])->name('reglas.retirar');
    Route::put('parametros-evaluacion', [ConfiguracionControlador::class, 'guardarParametros'])->name('parametros.guardar');
    Route::get('plantillas-contrato', [ConfiguracionControlador::class, 'plantillas'])->name('plantillas.index');
    Route::post('plantillas-contrato', [ConfiguracionControlador::class, 'registrarPlantilla'])->name('plantillas.registrar');

    // Mesa de control: motivos de rechazo e historial de rechazos por persona
    Route::get('motivos-rechazo', [ConfiguracionControlador::class, 'motivosRechazo'])->name('motivos_rechazo.index');
    Route::post('motivos-rechazo', [ConfiguracionControlador::class, 'crearMotivoRechazo'])->name('motivos_rechazo.store');
    Route::patch('motivos-rechazo/{motivo}', [ConfiguracionControlador::class, 'actualizarMotivoRechazo'])->name('motivos_rechazo.update');
    Route::get('personas/{persona}/rechazos', [SolicitudesControlador::class, 'rechazosPersona'])->name('personas.rechazos');

    // Métricas
    Route::get('metricas/tiempos-por-estado', [MetricasControlador::class, 'tiemposPorEstado'])->name('metricas.tiempos');
});
