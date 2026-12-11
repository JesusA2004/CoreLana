<?php

namespace App\Dominios\Tesoreria\Contratos;

use App\Dominios\Tesoreria\Datos\OperacionConciliable;
use Carbon\CarbonImmutable;

/**
 * Fuente de operaciones internas que se concilian contra movimientos bancarios
 * (pagos por transferencia, desembolsos SPEI, depósitos de caja…).
 *
 * Cada dominio dueño la implementa y la etiqueta en su proveedor:
 *   $this->app->tag([PagosConciliables::class], FuenteOperacionesConciliables::ETIQUETA);
 * Tesorería ya aporta fondeos y remesas (FuenteTrasladosConciliables). Tesorería filtra las
 * operaciones ya conciliadas; la fuente solo devuelve las que afectan la cuenta bancaria.
 */
interface FuenteOperacionesConciliables
{
    public const ETIQUETA = 'tesoreria.fuentes_conciliacion';

    /**
     * Tipos de operación que maneja (p. ej. ['pago']). Únicos entre fuentes.
     *
     * @return list<string>
     */
    public function tipos(): array;

    /**
     * Operaciones que afectan la cuenta bancaria con fecha en [desde, hasta].
     *
     * @return iterable<OperacionConciliable>
     */
    public function candidatas(int $cuentaBancariaId, CarbonImmutable $desde, CarbonImmutable $hasta): iterable;

    public function buscar(string $tipo, string $uuid): ?OperacionConciliable;
}
