<?php

namespace App\Dominios\MotorFinanciero\Servicios;

use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Aritmética de fechas de negocio (sin hora, sin zona horaria efectiva: todo en UTC a medianoche).
 * Las fechas de negocio ya vienen expresadas en la zona horaria de la empresa.
 */
final class Fechas
{
    public static function de(DateTimeImmutable|string $fecha): DateTimeImmutable
    {
        $texto = $fecha instanceof DateTimeImmutable ? $fecha->format('Y-m-d') : trim($fecha);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $texto)) {
            throw new ExcepcionMotorFinanciero("Fecha inválida: [{$texto}]; se espera Y-m-d.");
        }

        $resultado = DateTimeImmutable::createFromFormat('!Y-m-d', $texto, new DateTimeZone('UTC'));
        if ($resultado === false || $resultado->format('Y-m-d') !== $texto) {
            throw new ExcepcionMotorFinanciero("Fecha inexistente: [{$texto}].");
        }

        return $resultado;
    }

    public static function texto(DateTimeImmutable $fecha): string
    {
        return $fecha->format('Y-m-d');
    }

    /**
     * Días naturales de $desde a $hasta (negativo si $hasta es anterior).
     */
    public static function diasEntre(DateTimeImmutable $desde, DateTimeImmutable $hasta): int
    {
        return (int) self::de($desde)->diff(self::de($hasta))->format('%r%a');
    }

    public static function sumarDias(DateTimeImmutable $fecha, int $dias): DateTimeImmutable
    {
        return self::de($fecha)->modify(($dias >= 0 ? '+' : '').$dias.' days');
    }

    public static function diasDelMes(int $anio, int $mes): int
    {
        return (int) self::de(sprintf('%04d-%02d-01', $anio, $mes))->format('t');
    }

    public static function esUltimoDiaDelMes(DateTimeImmutable $fecha): bool
    {
        return (int) $fecha->format('j') === (int) $fecha->format('t');
    }

    public static function ultimoDiaDelMes(DateTimeImmutable $fecha): DateTimeImmutable
    {
        return self::de($fecha->format('Y-m-t'));
    }

    public static function diasDelAnio(int $anio): int
    {
        return ($anio % 4 === 0 && $anio % 100 !== 0) || $anio % 400 === 0 ? 366 : 365;
    }

    /**
     * Suma meses conservando el día ancla y recortando al fin de mes cuando el mes destino
     * es más corto (31-ene + 1 mes = 28/29-feb). Con $finDeMes, si el ancla es el último día
     * de su mes, el resultado también es el último día del mes destino (30-abr → 31-may).
     */
    public static function sumarMeses(DateTimeImmutable $ancla, int $meses, bool $finDeMes = true): DateTimeImmutable
    {
        $anio = (int) $ancla->format('Y');
        $mes = (int) $ancla->format('n') - 1 + $meses;
        $anio += intdiv($mes, 12) - ($mes < 0 && $mes % 12 !== 0 ? 1 : 0);
        $mes = (($mes % 12) + 12) % 12 + 1;

        $diasMes = self::diasDelMes($anio, $mes);
        $dia = (int) $ancla->format('j');
        if ($finDeMes && self::esUltimoDiaDelMes($ancla)) {
            $dia = $diasMes;
        }

        return self::de(sprintf('%04d-%02d-%02d', $anio, $mes, min($dia, $diasMes)));
    }

    /**
     * Días entre fechas con la convención 30E/360 (europea): el día 31 se trata como 30
     * en ambas fechas; febrero no se ajusta.
     */
    public static function dias30E360(DateTimeImmutable $desde, DateTimeImmutable $hasta): int
    {
        $d1 = min((int) $desde->format('j'), 30);
        $d2 = min((int) $hasta->format('j'), 30);

        return 360 * ((int) $hasta->format('Y') - (int) $desde->format('Y'))
            + 30 * ((int) $hasta->format('n') - (int) $desde->format('n'))
            + ($d2 - $d1);
    }

    public static function maxima(DateTimeImmutable $a, DateTimeImmutable $b): DateTimeImmutable
    {
        return $a >= $b ? $a : $b;
    }

    public static function minima(DateTimeImmutable $a, DateTimeImmutable $b): DateTimeImmutable
    {
        return $a <= $b ? $a : $b;
    }
}
