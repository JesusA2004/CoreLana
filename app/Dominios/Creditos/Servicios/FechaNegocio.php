<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;

/**
 * "Hoy" de negocio en la zona horaria de la empresa en contexto (fechas de negocio = date local).
 */
final class FechaNegocio
{
    /** @var array<int, string> */
    private array $zonas = [];

    public function __construct(private readonly ContextoEmpresa $contexto) {}

    public function hoy(): CarbonImmutable
    {
        $empresaId = $this->contexto->idRequerido();
        $zona = $this->zonas[$empresaId] ??= (string) (Empresa::query()->whereKey($empresaId)->value('zona_horaria') ?: config('app.timezone'));

        return CarbonImmutable::createFromFormat('!Y-m-d', CarbonImmutable::now($zona)->format('Y-m-d')) ?: CarbonImmutable::today();
    }

    public static function de(string $fecha): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', substr($fecha, 0, 10)) ?: throw new \InvalidArgumentException("Fecha inválida: {$fecha}");
    }
}
