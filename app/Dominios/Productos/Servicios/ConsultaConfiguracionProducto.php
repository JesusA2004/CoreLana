<?php

namespace App\Dominios\Productos\Servicios;

use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\VersionProducto;
use DateTimeInterface;

/**
 * API de lectura para OTROS dominios (Originación, Créditos, Pagos, Cobranza, Reportes).
 *
 *  - Un crédito guarda version_producto_id al originarse y SIEMPRE lee su configuración con
 *    versionCompleta($id): la versión publicada es inmutable, así que el resultado es estable.
 *  - Para originar se usa versionVigente($producto) (la vigente para créditos NUEVOS).
 *  - configuracion($id) devuelve el arreglo plano documentado (TraductorConfiguracionMotor::aArreglo).
 *
 * Todas las consultas respetan el aislamiento por empresa (PerteneceAEmpresa).
 */
final class ConsultaConfiguracionProducto
{
    public const RELACIONES = [...ValidadorVersionProducto::RELACIONES, 'producto'];

    public function __construct(private readonly TraductorConfiguracionMotor $traductor) {}

    public function versionCompleta(int $versionProductoId): VersionProducto
    {
        /** @var VersionProducto */
        return VersionProducto::query()->with(self::RELACIONES)->findOrFail($versionProductoId);
    }

    public function versionCompletaPorUuid(string $uuid): VersionProducto
    {
        /** @var VersionProducto */
        return VersionProducto::query()->with(self::RELACIONES)->where('uuid', $uuid)->firstOrFail();
    }

    /**
     * Versión vigente para originar créditos nuevos.
     *
     * @throws ErrorConfiguracionProducto 409 si el producto no está activo o no tiene versión vigente
     */
    public function versionVigente(ProductoCrediticio $producto): VersionProducto
    {
        if (! $producto->estado->permiteOriginar() || $producto->version_vigente_id === null) {
            throw ErrorConfiguracionProducto::conflicto("El producto {$producto->clave} no está activo o no tiene versión vigente.");
        }

        return $this->versionCompleta($producto->version_vigente_id);
    }

    /**
     * Versión publicada que estaba vigente en un instante (auditoría / reportes históricos).
     */
    public function versionVigenteEn(ProductoCrediticio $producto, DateTimeInterface $instante): ?VersionProducto
    {
        // Formato explícito con microsegundos: el binding por defecto de fechas los trunca.
        $instante = $instante->format('Y-m-d H:i:s.uP');

        /** @var VersionProducto|null */
        return VersionProducto::query()->with(self::RELACIONES)
            ->where('producto_crediticio_id', $producto->id)
            ->where('estado', '<>', 'borrador')
            ->where('vigente_desde', '<=', $instante)
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', $instante))
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function configuracion(int $versionProductoId): array
    {
        return $this->traductor->aArreglo($this->versionCompleta($versionProductoId));
    }
}
