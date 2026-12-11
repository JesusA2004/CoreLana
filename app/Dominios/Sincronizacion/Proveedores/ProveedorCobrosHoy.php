<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Proveedores;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Contratos\FuenteCarteraDispositivo;
use App\Dominios\Sincronizacion\Permisos;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Sección "cobros_hoy": cuotas exigibles del día de la cartera del gestor (FuenteCarteraDispositivo).
 *
 * Clave: "cobro:<credito_uuid>:<numero_cuota>". Campos: ver CobroDelDiaDispositivo::aArreglo().
 */
final class ProveedorCobrosHoy extends ProveedorPorInstantanea
{
    public function __construct(private readonly FuenteCarteraDispositivo $fuente) {}

    public function seccion(): string
    {
        return 'cobros_hoy';
    }

    public function permisoRequerido(): string
    {
        return Permisos::OPERAR_OFFLINE;
    }

    protected function instantanea(User $usuario, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        foreach ($this->fuente->cobrosDelDia($usuario, $dispositivo, $instante) as $cobro) {
            yield $cobro->clave() => $cobro->aArreglo();
        }
    }
}
