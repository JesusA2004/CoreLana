<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Modelos;

use App\Dominios\Riesgos\Enums\ClaveProveedorBuro;
use Illuminate\Database\Eloquent\Model;

/**
 * Catálogo de PLATAFORMA de proveedores de buró (tabla proveedores_buro, sin empresa_id).
 * hosts_permitidos es la allowlist anti-SSRF de endpoints por ambiente.
 *
 * @property int $id
 * @property ClaveProveedorBuro $clave
 * @property string $nombre
 * @property array<string, list<string>> $hosts_permitidos
 * @property bool $requiere_credenciales
 * @property bool $activo
 */
class CatalogoProveedorBuro extends Model
{
    protected $table = 'proveedores_buro';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'clave' => ClaveProveedorBuro::class,
            'hosts_permitidos' => 'array',
            'requiere_credenciales' => 'boolean',
            'activo' => 'boolean',
        ];
    }

    /** @return list<string> */
    public function hostsPara(string $ambiente): array
    {
        return array_map('strval', $this->hosts_permitidos[$ambiente] ?? []);
    }
}
