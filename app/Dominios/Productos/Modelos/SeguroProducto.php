<?php

namespace App\Dominios\Productos\Modelos;

/**
 * Seguro configurable de una versión (vida, desempleo, daños...). Concepto TipoConcepto::Seguro.
 *
 * @property string $aseguradora
 * @property bool $obligatorio
 */
class SeguroProducto extends ConceptoConfigurable
{
    protected $table = 'seguros_producto';

    public static function campos(): array
    {
        return [...self::CAMPOS_COMUNES, 'aseguradora', 'obligatorio'];
    }

    protected function casts(): array
    {
        return [...parent::casts(), 'obligatorio' => 'boolean'];
    }
}
