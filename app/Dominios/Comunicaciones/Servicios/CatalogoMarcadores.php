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
