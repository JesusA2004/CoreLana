<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Datos;

/**
 * Cambios de una sección del paquete offline desde un cursor.
 *
 *  - upserts: elementos nuevos o modificados {clave, datos}. La clave es estable y única en la sección
 *    (p. ej. "sucursal:<uuid>"); el dispositivo reemplaza el elemento completo.
 *  - eliminados: claves que el dispositivo debe borrar (revocaciones: cliente retirado de la cartera, ruta que
 *    ya no opera, cuenta de depósito retirada…).
 *  - siguienteCursor: cursor opaco que el dispositivo enviará en la siguiente descarga DESPUÉS de acusar.
 *  - versionEsquema: versión del formato de los datos de la sección (la app la compara con la que soporta).
 *  - hayMas: hay más páginas; el dispositivo acusa esta y vuelve a pedir.
 *  - reinicio: el dispositivo debe vaciar la sección antes de aplicar esta página (resincronización completa).
 *  - huellas: (uso interno del servidor) clave → hash entregado o null si se eliminó; se guarda en el manifiesto
 *    y al acusar se convierte en la línea base del dispositivo. Solo la llenan proveedores por instantánea.
 *  - versionBase: (uso interno) versión de la sección sobre la que se calculó la página.
 */
final readonly class PaginaCambios
{
    /**
     * @param  list<array{clave: string, datos: array<string, mixed>}>  $upserts
     * @param  list<string>  $eliminados
     * @param  array<string, string|null>  $huellas
     */
    public function __construct(
        public string $seccion,
        public array $upserts,
        public array $eliminados,
        public ?string $siguienteCursor,
        public int $versionEsquema = 1,
        public bool $hayMas = false,
        public bool $reinicio = false,
        public array $huellas = [],
        public ?int $versionBase = null,
    ) {}

    public function total(): int
    {
        return count($this->upserts) + count($this->eliminados);
    }

    public function vacia(): bool
    {
        return $this->total() === 0 && ! $this->reinicio;
    }

    /**
     * Forma pública (JSON) de la página. Las huellas y la versión base no se exponen.
     *
     * @return array<string, mixed>
     */
    public function aArreglo(): array
    {
        return [
            'seccion' => $this->seccion,
            'version_esquema' => $this->versionEsquema,
            'reinicio' => $this->reinicio,
            'upserts' => $this->upserts,
            'eliminados' => $this->eliminados,
            'siguiente_cursor' => $this->siguienteCursor,
            'hay_mas' => $this->hayMas,
        ];
    }
}
