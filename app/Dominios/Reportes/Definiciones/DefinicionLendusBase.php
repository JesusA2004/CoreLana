<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Reportes\Datos\ContextoReporte;

/**
 * Base de los layouts fijos compatibles Lendus (C.2): sin vistas personalizadas, solo XLSX/CSV, hoja
 * con el nombre exacto y filas de título de Lendus. Las filas las entrega el proveedor del dominio dueño.
 */
abstract class DefinicionLendusBase extends DefinicionReporteBase
{
    public function esLayoutFijo(): bool
    {
        return true;
    }

    protected function razonSocial(ContextoReporte $contexto): string
    {
        return (string) $contexto->db()->table('empresas')->where('id', $contexto->empresaId)->value('razon_social');
    }

    protected function lineaSucursales(ContextoReporte $contexto): string
    {
        $nombres = $contexto->db()->table('sucursales')->where('empresa_id', $contexto->empresaId)
            ->when($contexto->sucursales !== null, fn ($q) => $q->whereIn('id', $contexto->sucursales === [] ? [0] : $contexto->sucursales))
            ->orderBy('nombre')->pluck('nombre')->all();

        return 'Sucursal: '.implode(', ', $nombres);
    }
}
