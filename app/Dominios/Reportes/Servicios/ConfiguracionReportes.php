<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Organizacion\Servicios\ServicioConfiguracion;

/**
 * Configuración del motor de reportes. Infraestructura en config('corelana.reportes.*') (claves a
 * agregar en config/corelana.php, ver docs/reportes.md §7) con valores por omisión seguros; la
 * concurrencia por empresa admite sobrescritura en la tabla configuraciones (reportes.concurrencia_maxima).
 */
final class ConfiguracionReportes
{
    public function __construct(private readonly ServicioConfiguracion $configuracion) {}

    public function disco(): string
    {
        return (string) (config('corelana.reportes.disco') ?? config('filesystems.default', 'local'));
    }

    public function conexionLectura(): string
    {
        return (string) config('corelana.reportes.conexion', 'reportes');
    }

    public function maximoPorEmpresa(int $empresaId): int
    {
        return max(1, $this->configuracion->entero($empresaId, 'reportes.concurrencia_maxima', (int) config('corelana.reportes.concurrencia_por_empresa', 2)));
    }

    public function maximoGlobal(): int
    {
        return max(1, (int) config('corelana.reportes.concurrencia_global', 6));
    }

    public function diasExpiracion(): int
    {
        return max(1, (int) config('corelana.reportes.dias_expiracion', 7));
    }

    public function limiteFilasPdf(): int
    {
        return max(1, (int) config('corelana.reportes.limite_filas_pdf', 5000));
    }

    public function progresoCada(): int
    {
        return max(1, (int) config('corelana.reportes.progreso_cada', 500));
    }

    public function minutosHuerfano(): int
    {
        return max(1, (int) config('corelana.reportes.minutos_huerfano', 10));
    }

    public function minutosEnlace(): int
    {
        return max(1, (int) config('corelana.reportes.minutos_enlace', 5));
    }

    public function colorMarca(int $empresaId): string
    {
        $color = (string) $this->configuracion->obtener($empresaId, 'marca.color_primario', config('corelana.reportes.color_marca', '0F766E'));

        return preg_match('/^#?[0-9A-Fa-f]{6}$/', $color) === 1 ? strtoupper(ltrim($color, '#')) : '0F766E';
    }

    /** Logo de la empresa como data URI (configuración marca.logo_data_uri); sin recursos externos. */
    public function logo(int $empresaId): ?string
    {
        $logo = $this->configuracion->obtener($empresaId, 'marca.logo_data_uri');

        return is_string($logo) && preg_match('#^data:image/(png|jpeg|svg\+xml);base64,#', $logo) === 1 ? $logo : null;
    }
}
