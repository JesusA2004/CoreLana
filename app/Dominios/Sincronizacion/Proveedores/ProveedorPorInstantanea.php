<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Proveedores;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Sincronizacion\Contratos\ProveedorPaqueteSincronizacion;
use App\Dominios\Sincronizacion\Datos\PaginaCambios;
use App\Dominios\Sincronizacion\Servicios\DiferenciadorInstantaneas;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Base para secciones descritas como "conjunto vigente": el proveedor solo devuelve clave → datos de lo que el
 * dispositivo debe tener HOY y el servidor calcula altas/cambios/bajas contra lo acusado (DiferenciadorInstantaneas).
 * Recomendado para cualquier dominio: no requiere lápidas ni marcas de tiempo propias.
 */
abstract class ProveedorPorInstantanea implements ProveedorPaqueteSincronizacion
{
    /**
     * Conjunto vigente para el usuario/dispositivo. Claves estables ("tipo:uuid"), datos solo escalares/arreglos,
     * montos como cadena decimal.
     *
     * @return iterable<string, array<string, mixed>>
     */
    abstract protected function instantanea(User $usuario, Dispositivo $dispositivo, CarbonImmutable $instante): iterable;

    public function versionEsquema(): int
    {
        return 1;
    }

    public function permisoRequerido(): ?string
    {
        return null;
    }

    final public function cambiosDesde(User $usuario, Dispositivo $dispositivo, ?string $cursor, int $limite): PaginaCambios
    {
        $vigente = [];
        foreach ($this->instantanea($usuario, $dispositivo, CarbonImmutable::now()) as $clave => $datos) {
            $vigente[(string) $clave] = $datos;
        }

        return app(DiferenciadorInstantaneas::class)
            ->diferencias($this->seccion(), $dispositivo, $vigente, $cursor, $limite, $this->versionEsquema());
    }
}
