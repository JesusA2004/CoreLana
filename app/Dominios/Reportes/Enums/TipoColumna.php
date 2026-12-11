<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Enums;

/**
 * Tipo de dato de una columna de reporte. Los valores llegan del generador de filas como:
 *  - texto/codigo/si_no/fecha_hora_texto: string
 *  - monto/decimal/porcentaje: cadena decimal (nunca float)
 *  - entero: int o cadena de dígitos
 *  - fecha: 'Y-m-d'
 * El escritor decide la celda (XLSX: número/fecha nativos; CSV/PDF: texto formateado).
 */
enum TipoColumna: string
{
    case Texto = 'texto';
    case Codigo = 'codigo';
    case Monto = 'monto';
    case Decimal = 'decimal';
    case Porcentaje = 'porcentaje';
    case Entero = 'entero';
    case Fecha = 'fecha';
    case FechaHoraTexto = 'fecha_hora_texto';
    case SiNo = 'si_no';

    public function esNumerico(): bool
    {
        return in_array($this, [self::Monto, self::Decimal, self::Porcentaje, self::Entero], true);
    }

    /** Formatos que el usuario puede elegir en una vista personalizada (moneda, fecha, porcentaje, texto, número, entero). */
    public static function desdeFormatoVista(string $formato): self
    {
        return match ($formato) {
            'moneda' => self::Monto,
            'fecha' => self::Fecha,
            'porcentaje' => self::Porcentaje,
            'numero' => self::Decimal,
            'entero' => self::Entero,
            default => self::Texto,
        };
    }

    public const FORMATOS_VISTA = ['moneda', 'fecha', 'porcentaje', 'texto', 'numero', 'entero'];
}
