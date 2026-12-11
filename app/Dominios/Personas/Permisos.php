<?php

namespace App\Dominios\Personas;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Personas. Toda acción (incluidas consultas y
 * exportaciones) tiene permiso. Lo sincroniza Seguridad (corelana:seguridad:sincronizar-permisos).
 */
final class Permisos implements CatalogoPermisos
{
    public static function definiciones(): array
    {
        return [
            // Personas
            'personas.persona.ver' => ['descripcion' => 'Consultar personas'],
            'personas.persona.buscar' => ['descripcion' => 'Buscar personas y probables duplicados'],
            'personas.persona.crear' => ['descripcion' => 'Registrar personas'],
            'personas.persona.editar' => ['descripcion' => 'Editar datos de personas'],
            'personas.persona.ver_datos_sensibles' => ['descripcion' => 'Ver CURP, RFC, identificaciones y contactos sin enmascarar', 'sensible' => true],
            'personas.persona.fusionar' => ['descripcion' => 'Solicitar la fusión de personas duplicadas', 'sensible' => true],
            'personas.persona.autorizar_fusion' => ['descripcion' => 'Autorizar y aplicar fusiones (autorización dual)', 'sensible' => true, 'dual' => true],
            'personas.persona.exportar' => ['descripcion' => 'Exportar personas', 'sensible' => true],

            // Datos de la persona
            'personas.domicilio.ver' => ['descripcion' => 'Consultar domicilios'],
            'personas.domicilio.gestionar' => ['descripcion' => 'Registrar y editar domicilios (incl. geolocalización con consentimiento)'],
            'personas.contacto.ver' => ['descripcion' => 'Consultar contactos'],
            'personas.contacto.gestionar' => ['descripcion' => 'Registrar y editar contactos'],
            'personas.identificacion.ver' => ['descripcion' => 'Consultar identificaciones'],
            'personas.identificacion.gestionar' => ['descripcion' => 'Registrar identificaciones', 'sensible' => true],
            'personas.referencia.ver' => ['descripcion' => 'Consultar referencias'],
            'personas.referencia.gestionar' => ['descripcion' => 'Registrar y verificar referencias'],
            'personas.relacion.ver' => ['descripcion' => 'Consultar relaciones (avales, representantes, cónyuge...)'],
            'personas.relacion.gestionar' => ['descripcion' => 'Registrar y cerrar relaciones entre personas'],
            'personas.documento.ver' => ['descripcion' => 'Consultar y descargar documentos (URL temporal)'],
            'personas.documento.subir' => ['descripcion' => 'Subir documentos'],
            'personas.documento.validar' => ['descripcion' => 'Validar o rechazar documentos', 'sensible' => true],
            'personas.consentimiento.ver' => ['descripcion' => 'Consultar consentimientos'],
            'personas.consentimiento.registrar' => ['descripcion' => 'Registrar consentimientos'],
            'personas.consentimiento.revocar' => ['descripcion' => 'Registrar revocación de consentimientos', 'sensible' => true],

            // Clientes
            'personas.cliente.ver' => ['descripcion' => 'Consultar clientes'],
            'personas.cliente.buscar' => ['descripcion' => 'Buscar clientes'],
            'personas.cliente.crear' => ['descripcion' => 'Dar de alta el rol cliente'],
            'personas.cliente.editar' => ['descripcion' => 'Editar cliente (sucursal, gestor, segmento)'],
            'personas.cliente.cambiar_estado' => ['descripcion' => 'Cambiar estado del cliente', 'sensible' => true],
            'personas.cliente.vista_integral' => ['descripcion' => 'Consultar la vista integral del cliente'],
            'personas.cliente.exportar' => ['descripcion' => 'Exportar clientes', 'sensible' => true],

            // Colaboradores y puestos
            'personas.colaborador.ver' => ['descripcion' => 'Consultar colaboradores'],
            'personas.colaborador.crear' => ['descripcion' => 'Dar de alta colaboradores'],
            'personas.colaborador.editar' => ['descripcion' => 'Editar colaboradores'],
            'personas.colaborador.dar_baja' => ['descripcion' => 'Dar de baja colaboradores (revoca accesos)', 'sensible' => true],
            'personas.colaborador.reactivar' => ['descripcion' => 'Reactivar colaboradores', 'sensible' => true],
            'personas.colaborador.exportar' => ['descripcion' => 'Exportar colaboradores', 'sensible' => true],
            'personas.colaborador.sincronizar_people' => ['descripcion' => 'Ejecutar sincronización con People', 'sensible' => true],
            'personas.puesto.ver' => ['descripcion' => 'Consultar catálogo de puestos'],
            'personas.puesto.gestionar' => ['descripcion' => 'Administrar catálogo de puestos'],

            // Bloqueos
            'personas.bloqueo.ver' => ['descripcion' => 'Consultar bloqueos de personas'],
            'personas.bloqueo.crear' => ['descripcion' => 'Bloquear personas', 'sensible' => true],
            'personas.bloqueo.levantar' => ['descripcion' => 'Levantar bloqueos de personas', 'sensible' => true],

            // Invitaciones QR
            'personas.invitacion.ver' => ['descripcion' => 'Consultar invitaciones de registro'],
            'personas.invitacion.emitir' => ['descripcion' => 'Emitir invitación QR de registro en app', 'sensible' => true],
            'personas.invitacion.revocar' => ['descripcion' => 'Revocar invitaciones de registro', 'sensible' => true],
        ];
    }
}
