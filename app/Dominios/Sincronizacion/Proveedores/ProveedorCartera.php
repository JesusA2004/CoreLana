<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Proveedores;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Contratos\FuenteCarteraDispositivo;
use App\Dominios\Sincronizacion\Permisos;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Sección "cartera": cuentas asignadas al gestor (FuenteCarteraDispositivo, implementada por Créditos) con PII
 * mínima. Un crédito retirado de la cartera sale como baja (revocación) y se reenvía hasta el acuse.
 *
 * Clave: "credito:<uuid>". Campos: ver ElementoCarteraDispositivo::aArreglo().
 */
final class ProveedorCartera extends ProveedorPorInstantanea
{
    public function __construct(private readonly FuenteCarteraDispositivo $fuente) {}

    public function seccion(): string
    {
        return 'cartera';
    }

    public function permisoRequerido(): string
    {
        return Permisos::OPERAR_OFFLINE;
    }

    protected function instantanea(User $usuario, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        foreach ($this->fuente->cartera($usuario, $dispositivo, $instante) as $elemento) {
            yield $elemento->clave() => $elemento->aArreglo();
        }
    }
}
