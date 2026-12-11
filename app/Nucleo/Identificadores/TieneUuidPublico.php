<?php

namespace App\Nucleo\Identificadores;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Identificador público UUIDv7 (ordenable por tiempo) en la columna `uuid`.
 *
 * Contrato: la PK interna es bigint (`id`) y NUNCA se expone en API/URLs.
 * Rutas y API usan `uuid` (route key name).
 *
 * @mixin Model
 */
trait TieneUuidPublico
{
    public static function bootTieneUuidPublico(): void
    {
        static::creating(function (Model $modelo): void {
            if (empty($modelo->getAttribute('uuid'))) {
                $modelo->setAttribute('uuid', (string) Str::uuid7());
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
