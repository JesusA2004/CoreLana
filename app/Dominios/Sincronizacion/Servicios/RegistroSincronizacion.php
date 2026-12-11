<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Sincronizacion\Contratos\ManejadorOperacionOffline;
use App\Dominios\Sincronizacion\Contratos\ProveedorPaqueteSincronizacion;
use App\Dominios\Sincronizacion\Manejadores\ManejadorImpresionTicket;
use App\Dominios\Sincronizacion\Manejadores\ManejadorVisita;
use App\Dominios\Sincronizacion\Proveedores\ProveedorCartera;
use App\Dominios\Sincronizacion\Proveedores\ProveedorCatalogosOrganizacion;
use App\Dominios\Sincronizacion\Proveedores\ProveedorCobrosHoy;
use App\Dominios\Sincronizacion\Proveedores\ProveedorCuentaDeposito;
use App\Dominios\Sincronizacion\Proveedores\ProveedorProductos;
use App\Dominios\Sincronizacion\Proveedores\ProveedorRutas;
use LogicException;

/**
 * Reúne las secciones del paquete y los manejadores de operaciones: los propios de Sincronización + los
 * etiquetados por otros dominios (ProveedorPaqueteSincronizacion::ETIQUETA, ManejadorOperacionOffline::ETIQUETA).
 * Una sección o un tipo duplicado es un error de configuración (falla al primer uso).
 */
final class RegistroSincronizacion
{
    /** @var list<class-string<ProveedorPaqueteSincronizacion>> */
    private const PROVEEDORES_PROPIOS = [
        ProveedorCatalogosOrganizacion::class,
        ProveedorRutas::class,
        ProveedorProductos::class,
        ProveedorCuentaDeposito::class,
        ProveedorCartera::class,
        ProveedorCobrosHoy::class,
    ];

    /** @var list<class-string<ManejadorOperacionOffline>> */
    private const MANEJADORES_PROPIOS = [
        ManejadorVisita::class,
        ManejadorImpresionTicket::class,
    ];

    /** @var array<string, ProveedorPaqueteSincronizacion>|null */
    private ?array $proveedores = null;

    /** @var array<string, ManejadorOperacionOffline>|null */
    private ?array $manejadores = null;

    /**
     * @return array<string, ProveedorPaqueteSincronizacion>
     */
    public function proveedores(): array
    {
        if ($this->proveedores !== null) {
            return $this->proveedores;
        }

        $lista = array_map(fn (string $clase) => app($clase), self::PROVEEDORES_PROPIOS);
        foreach (app()->tagged(ProveedorPaqueteSincronizacion::ETIQUETA) as $proveedor) {
            $lista[] = $proveedor;
        }

        $resultado = [];
        foreach ($lista as $proveedor) {
            if (! $proveedor instanceof ProveedorPaqueteSincronizacion) {
                continue;
            }

            $seccion = $proveedor->seccion();
            if (! preg_match('/^[a-z][a-z0-9_]{0,59}$/', $seccion) || isset($resultado[$seccion])) {
                throw new LogicException("Sección de sincronización inválida o duplicada: {$seccion}");
            }
            $resultado[$seccion] = $proveedor;
        }

        return $this->proveedores = $resultado;
    }

    public function proveedor(string $seccion): ?ProveedorPaqueteSincronizacion
    {
        return $this->proveedores()[$seccion] ?? null;
    }

    /**
     * @return array<string, ManejadorOperacionOffline>
     */
    public function manejadores(): array
    {
        if ($this->manejadores !== null) {
            return $this->manejadores;
        }

        $lista = array_map(fn (string $clase) => app($clase), self::MANEJADORES_PROPIOS);
        foreach (app()->tagged(ManejadorOperacionOffline::ETIQUETA) as $manejador) {
            $lista[] = $manejador;
        }

        $resultado = [];
        foreach ($lista as $manejador) {
            if (! $manejador instanceof ManejadorOperacionOffline) {
                continue;
            }

            $tipo = $manejador->tipo();
            if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $tipo) || isset($resultado[$tipo])) {
                throw new LogicException("Tipo de operación offline inválido o duplicado: {$tipo}");
            }
            $resultado[$tipo] = $manejador;
        }

        return $this->manejadores = $resultado;
    }

    public function manejador(string $tipo): ?ManejadorOperacionOffline
    {
        return $this->manejadores()[$tipo] ?? null;
    }
}
