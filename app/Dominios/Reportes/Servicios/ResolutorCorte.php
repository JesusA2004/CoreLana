<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Datos\CorteResuelto;
use App\Dominios\Reportes\Excepciones\ErrorReportes;

/** Resuelve un corte CERRADO por uuid desde la conexión del reporte (los reportes nunca leen cortes abiertos). */
final class ResolutorCorte
{
    public static function cerrado(ContextoReporte $contexto, string $uuid, ?string $tipo = null): CorteResuelto
    {
        $corte = $contexto->db()->table('cortes')
            ->where('empresa_id', $contexto->empresaId)->where('uuid', $uuid)
            ->first(['id', 'fecha_corte', 'tipo', 'estado']);
        if ($corte === null) {
            throw new ErrorReportes('corte_inexistente', 'El corte indicado no existe.', null, 404);
        }
        if ($corte->estado !== 'cerrado') {
            throw new ErrorReportes('corte_no_cerrado', 'Solo se reporta desde cortes cerrados (reproducibles).', ['estado' => $corte->estado], 409);
        }
        if ($tipo !== null && $corte->tipo !== $tipo) {
            throw new ErrorReportes('corte_tipo_invalido', "El corte debe ser de tipo {$tipo}.");
        }

        return new CorteResuelto((int) $corte->id, substr((string) $corte->fecha_corte, 0, 10), (string) $corte->tipo);
    }
}
