<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios\Proveedores;

use App\Dominios\Riesgos\Contratos\ProveedorBuro;
use App\Dominios\Riesgos\Enums\ClaveProveedorBuro;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\ConfiguracionBuroEmpresa;

/**
 * Resuelve el adaptador configurado de una empresa. El simulador está prohibido en producción
 * (falla cerrado: nunca se entregan datos simulados como reales).
 */
final class FabricaProveedoresBuro
{
    public function __construct(private readonly ValidadorEndpointBuro $validador) {}

    public function para(ConfiguracionBuroEmpresa $configuracion): ProveedorBuro
    {
        return match ($configuracion->proveedor->clave) {
            ClaveProveedorBuro::Simulador => self::simuladorPermitido()
                ? new ProveedorBuroSimulador
                : throw new ErrorRiesgos('simulador_no_permitido', 'El simulador de buró no se puede usar en producción.'),
            ClaveProveedorBuro::BuroDeCredito => new ProveedorBuroDeCredito($configuracion, $this->validador),
            ClaveProveedorBuro::CirculoDeCredito => new ProveedorCirculoDeCredito($configuracion, $this->validador),
        };
    }

    public static function simuladorPermitido(): bool
    {
        return ! app()->isProduction();
    }
}
