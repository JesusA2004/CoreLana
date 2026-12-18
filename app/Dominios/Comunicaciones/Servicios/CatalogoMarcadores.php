<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

/**
 * Lista blanca de marcadores {{grupo.campo}} permitidos en plantillas, con su descripción
 * y un valor de ejemplo para la vista previa. Agregar un marcador = agregarlo aquí.
 */
final class CatalogoMarcadores
{
    /** @var array<string, array{descripcion: string, ejemplo: string}> */
    private const MARCADORES = [
        'empresa.nombre' => ['descripcion' => 'Nombre comercial de la empresa', 'ejemplo' => 'Financiera Ejemplo'],
        'usuario.nombre' => ['descripcion' => 'Nombre del usuario destinatario', 'ejemplo' => 'Laura Gómez'],
        'cliente.nombre' => ['descripcion' => 'Nombre completo del cliente', 'ejemplo' => 'María Hernández López'],
        'credito.folio' => ['descripcion' => 'Folio del crédito', 'ejemplo' => 'CR-000123'],
        'cuota.numero' => ['descripcion' => 'Número de cuota', 'ejemplo' => '5'],
        'cuota.monto' => ['descripcion' => 'Monto exigible de la cuota', 'ejemplo' => '$1,250.00'],
        'cuota.fecha' => ['descripcion' => 'Fecha de vencimiento de la cuota', 'ejemplo' => '15/12/2026'],
        'cuota.dias_atraso' => ['descripcion' => 'Días de atraso', 'ejemplo' => '3'],
        'cuenta_deposito.clabe_enmascarada' => ['descripcion' => 'CLABE de depósito enmascarada', 'ejemplo' => '************1234'],
        'cuenta_deposito.banco' => ['descripcion' => 'Banco de la cuenta de depósito', 'ejemplo' => 'Banco Ejemplo'],
        'referencia_pago' => ['descripcion' => 'Referencia de pago del crédito', 'ejemplo' => 'REF1234567'],
        'pago.monto' => ['descripcion' => 'Monto del pago recibido', 'ejemplo' => '$1,250.00'],
        'pago.fecha' => ['descripcion' => 'Fecha del pago', 'ejemplo' => '11/12/2026'],
        'pago.folio_recibo' => ['descripcion' => 'Folio del recibo', 'ejemplo' => 'R-000987'],
        'alerta.gestor' => ['descripcion' => 'Nombre del gestor de la alerta', 'ejemplo' => 'Pedro Ruiz'],
        'alerta.descripcion' => ['descripcion' => 'Descripción de la alerta', 'ejemplo' => 'Fuera de la geocerca asignada'],
        'alerta.hora' => ['descripcion' => 'Hora local de la alerta', 'ejemplo' => '10:42'],
        'ruta.clave' => ['descripcion' => 'Clave de la ruta asignada o cubierta', 'ejemplo' => 'ORI-R05'],
        'ruta.rol' => ['descripcion' => 'Rol en la ruta (titular, suplente, volante)', 'ejemplo' => 'titular'],
        'cobertura.desde' => ['descripcion' => 'Inicio de la cobertura (fecha y hora local)', 'ejemplo' => '12/12/2026 08:00'],
        'cobertura.hasta' => ['descripcion' => 'Fin de la cobertura (o «sin fecha de fin»)', 'ejemplo' => '14/12/2026 19:00'],
        'cartera.creditos' => ['descripcion' => 'Créditos traspasados a tu cartera', 'ejemplo' => '25'],
        'cartera.folio' => ['descripcion' => 'Folio del traspaso de cartera', 'ejemplo' => 'TC-000045'],
        'promesa.monto' => ['descripcion' => 'Monto de la promesa de pago', 'ejemplo' => '$500.00'],
        'promesa.fecha' => ['descripcion' => 'Fecha compromiso de la promesa', 'ejemplo' => '18/12/2026'],
        'revision.tipo' => ['descripcion' => 'Tipo de operación revisada', 'ejemplo' => 'pago'],
        'caja.monto' => ['descripcion' => 'Monto de la entrega de efectivo', 'ejemplo' => '$12,500.00'],
        'caja.minutos' => ['descripcion' => 'Minutos que lleva la entrega sin recibirse', 'ejemplo' => '30'],
    ];

    /**
     * @return array<string, array{descripcion: string, ejemplo: string}>
     */
    public static function todos(): array
    {
        return self::MARCADORES;
    }

    public static function permitido(string $marcador): bool
    {
        return array_key_exists($marcador, self::MARCADORES);
    }

    /**
     * Datos de ejemplo anidados (para vista previa).
     *
     * @return array<string, mixed>
     */
    public static function datosEjemplo(): array
    {
        $datos = [];
        foreach (self::MARCADORES as $clave => $def) {
            data_set($datos, $clave, $def['ejemplo']);
        }

        return $datos;
    }
}
