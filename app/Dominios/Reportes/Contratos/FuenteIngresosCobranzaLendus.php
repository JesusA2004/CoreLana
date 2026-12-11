<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Contratos;

use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Lendus\FuenteIngresosCobranzaLendusNula;
use Illuminate\Container\Attributes\Bind;

/**
 * Proveedor de filas de la exportación compatible Lendus — Ingresos Cobranza (B.2): una fila por pago × cuota con las columnas de concepto en paralelo (incluye DESCUENTO y CONDONACION con su Transacción), llaves = encabezados de LayoutsLendus::ingresos(). La implementará Pagos (aplicaciones_pago), resolviendo el rango contra cortes cerrados (corte_id) y marcando «Extemporáneo».
 * Parámetros en $contexto->parametros: desde, hasta (Y-m-d) o corte (uuid); sucursales en $contexto->sucursales.
 * Debe leer por cursor/lotes de $contexto->db() (réplica), montos como cadena decimal, fechas Y-m-d,
 * catálogos traducidos con EquivalenciasLendus y PII enmascarada si !$contexto->puedeVerPii.
 * Registro (gana sobre #[Bind]):  $this->app->bind(FuenteIngresosCobranzaLendus::class, MiImplementacion::class);
 */
#[Bind(FuenteIngresosCobranzaLendusNula::class)]
interface FuenteIngresosCobranzaLendus
{
    /**
     * @return iterable<int, array<string, mixed>>
     */
    public function filas(ContextoReporte $contexto): iterable;

    public function contar(ContextoReporte $contexto): ?int;
}
