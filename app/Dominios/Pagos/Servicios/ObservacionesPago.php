<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

/**
 * Catálogo de observaciones de un pago: {codigo, mensaje} sin PII. Incluye las de Créditos
 * (ResultadoAplicacion::observaciones) y las propias de Pagos/Caja.
 */
final class ObservacionesPago
{
    private const MENSAJES = [
        'credito_liquidado' => 'El crédito ya estaba liquidado: el pago quedó como saldo a favor.',
        'credito_cancelado' => 'El crédito está cancelado: el pago quedó como saldo a favor.',
        'credito_reestructurado' => 'El crédito fue reestructurado: el pago quedó como saldo a favor para aplicarse a la versión vigente.',
        'credito_pendiente_desembolso' => 'El crédito aún no se desembolsa: el pago quedó como saldo a favor.',
        'credito_castigado' => 'El crédito está castigado: el pago quedó como saldo a favor.',
        'recuperacion_cartera_castigada' => 'Pago aplicado como recuperación de cartera castigada.',
        'excedente_a_saldo_a_favor' => 'El monto supera el saldo del crédito: el excedente quedó como saldo a favor.',
        'fecha_valor_anterior_al_desembolso' => 'La fecha valor era anterior al desembolso: se aplicó con la fecha del desembolso.',
        'abono_capital_no_aplicable_se_aplica_adelantado' => 'No fue posible abonar a capital: el excedente se aplicó a cuotas futuras.',
        'cobro_en_continuidad' => 'La caja del operador no estaba abierta: el cobro entró a su sesión de continuidad (alerta al supervisor).',
        'credito_no_identificado' => 'No se identificó el crédito del pago: queda en revisión.',
        'credito_no_encontrado' => 'El crédito indicado no existe en la empresa: queda en revisión.',
        'monto_invalido' => 'Monto inválido: queda en revisión.',
        'fecha_invalida' => 'Fecha valor inválida: queda en revisión.',
        'caja_no_disponible' => 'No fue posible registrar el cobro en caja: queda en revisión.',
        'seguridad' => 'El operador no tiene permiso para la operación: queda en revisión.',
        'error_aplicacion' => 'No fue posible aplicar el pago: queda en revisión.',
        'reverso_caja_pendiente' => 'La sesión de caja del cobro ya no está abierta: el reverso del efectivo queda pendiente para tesorería.',
        'resuelto_en_revision' => 'Pago resuelto y aplicado por un supervisor.',
    ];

    public static function mensaje(string $codigo): string
    {
        return self::MENSAJES[$codigo] ?? 'Observación: '.$codigo;
    }

    /** @return array{codigo: string, mensaje: string} */
    public static function de(string $codigo, ?string $mensaje = null): array
    {
        return ['codigo' => $codigo, 'mensaje' => $mensaje ?? self::mensaje($codigo)];
    }
}
