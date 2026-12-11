<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Proveedores;

use App\Dominios\Cobranza\Permisos;
use App\Dominios\Cobranza\Servicios\ColaCobranza;
use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Proveedores\ProveedorPorInstantanea;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Sección "cobranza_hoy" del paquete offline: la cola priorizada del gestor para hoy (cuotas que vencen hoy,
 * vencidas y promesas), con su puntaje, motivos, promesa vigente y siguiente acción. Clave "credito:uuid".
 * Montos como cadena; son referencia para campo (el saldo definitivo lo confirma el servidor al sincronizar).
 */
final class ProveedorCobranzaHoy extends ProveedorPorInstantanea
{
    public function __construct(private readonly ColaCobranza $cola) {}

    public function seccion(): string
    {
        return 'cobranza_hoy';
    }

    public function permisoRequerido(): string
    {
        return Permisos::COLA_VER_PROPIA;
    }

    protected function instantanea(User $usuario, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        foreach ($this->cola->para($usuario, null, $instante) as $posicion => $e) {
            yield 'credito:'.$e->creditoUuid => ['posicion' => $posicion + 1] + $e->aArreglo();
        }
    }
}
