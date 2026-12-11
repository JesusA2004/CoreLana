<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Contratos;

use App\Dominios\Desembolsos\Datos\OrdenDispersion;
use App\Dominios\Desembolsos\Datos\RespuestaDispersion;
use App\Dominios\Desembolsos\Servicios\SimuladorDispersion;
use Illuminate\Container\Attributes\Bind;

/**
 * Adaptador de dispersión SPEI (banco / STP / agregador). Se llama FUERA de toda transacción que bloquee
 * filas (ADR 0006 §3). Por omisión se usa el simulador sandbox: no hay llamadas a bancos reales.
 * Un adaptador real se registra con  $this->app->bind(ProveedorDispersion::class, MiAdaptador::class).
 * Las credenciales viven cifradas en cuentas_bancarias.credenciales_integracion_cifradas (Tesorería).
 */
#[Bind(SimuladorDispersion::class)]
interface ProveedorDispersion
{
    /** Identificador del proveedor (se guarda en intentos_desembolso.proveedor). */
    public function clave(): string;

    public function dispersar(OrdenDispersion $orden): RespuestaDispersion;

    /** Estado de un envío previo por su referencia (null = el proveedor no lo conoce). */
    public function consultar(string $referenciaEnvio): ?RespuestaDispersion;
}
