<?php

declare(strict_types=1);

namespace App\Nucleo\Temporadas;

/**
 * Temporadas del año con que se ambienta la interfaz (docs/temporadas.md).
 * Las fechas viven en config/temporadas.php; el cálculo en ServicioTemporadas.
 */
enum Temporada: string
{
    case AnoNuevo = 'ano_nuevo';
    case DiaDeReyes = 'dia_de_reyes';
    case AmorYAmistad = 'amor_y_amistad';
    case DiaDeLaMujer = 'dia_de_la_mujer';
    case Primavera = 'primavera';
    case DiaDelNino = 'dia_del_nino';
    case DiaDelTrabajo = 'dia_del_trabajo';
    case DiaDeLasMadres = 'dia_de_las_madres';
    case DiaDelPadre = 'dia_del_padre';
    case Verano = 'verano';
    case FiestasPatrias = 'fiestas_patrias';
    case DiaDeMuertos = 'dia_de_muertos';
    case DiaDelHombre = 'dia_del_hombre';
    case Navidad = 'navidad';
    case FinDeAno = 'fin_de_ano';

    public function etiqueta(): string
    {
        return match ($this) {
            self::AnoNuevo => 'Año Nuevo',
            self::DiaDeReyes => 'Día de Reyes',
            self::AmorYAmistad => 'Amor y Amistad',
            self::DiaDeLaMujer => 'Día de la Mujer',
            self::Primavera => 'Primavera',
            self::DiaDelNino => 'Día del Niño',
            self::DiaDelTrabajo => 'Día del Trabajo',
            self::DiaDeLasMadres => 'Día de las Madres',
            self::DiaDelPadre => 'Día del Padre',
            self::Verano => 'Verano',
            self::FiestasPatrias => 'Fiestas Patrias',
            self::DiaDeMuertos => 'Día de Muertos',
            self::DiaDelHombre => 'Día del Hombre',
            self::Navidad => 'Navidad',
            self::FinDeAno => 'Fin de Año',
        };
    }

    /**
     * @return list<string>
     */
    public static function claves(): array
    {
        return array_map(static fn (self $t): string => $t->value, self::cases());
    }
}
