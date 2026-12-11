<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;

/**
 * Fechas de negocio (date) en la zona horaria de la empresa en contexto.
 */
final class RelojTesoreria
{
    /** @var array<int, string> */
    private array $zonas = [];

    public function __construct(private readonly ContextoEmpresa $contexto) {}

    public function zona(): string
    {
        $empresaId = $this->contexto->idRequerido();

        return $this->zonas[$empresaId] ??= (string) (Empresa::query()->whereKey($empresaId)->value('zona_horaria') ?: config('app.timezone'));
    }

    public function hoy(): CarbonImmutable
    {
        return CarbonImmutable::now($this->zona())->startOfDay();
    }
}
