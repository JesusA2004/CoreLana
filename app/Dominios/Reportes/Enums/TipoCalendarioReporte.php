<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Enums;

/**
 * Tipo de calendario de periodos de reporte (docs/cortes.md §1).
 *
 *  - mes_natural: 12 periodos M01–M12 (meses de calendario).
 *  - mes_operativo_4_semanas: 13 periodos P01–P13 de 28 días; el año operativo empieza en el día de
 *    inicio de semana más cercano a la fecha ancla (mes/día) y, cuando el año tiene 53 semanas, el
 *    periodo configurado (`periodo_semana_extra`, P13 por omisión) absorbe la semana extra (35 días).
 *  - semanal: semanas S01–S53 que inician en `dia_inicio_semana`; la semana pertenece al año de su
 *    cuarto día (regla ISO generalizada).
 *  - quincenal: Q01–Q24 (1–15 y 16–fin de mes).
 */
enum TipoCalendarioReporte: string
{
    case MesNatural = 'mes_natural';
    case MesOperativo4Semanas = 'mes_operativo_4_semanas';
    case Semanal = 'semanal';
    case Quincenal = 'quincenal';

    public function prefijo(): string
    {
        return match ($this) {
            self::MesNatural => 'M',
            self::MesOperativo4Semanas => 'P',
            self::Semanal => 'S',
            self::Quincenal => 'Q',
        };
    }

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }
}
