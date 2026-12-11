<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Proveedores;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Sincronizacion\Servicios\ResolutorSucursalesOperativas;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Sección "catalogos": datos de la empresa para el ticket (nombre comercial, zona horaria, moneda), sucursales en
 * las que el gestor opera hoy y sus nodos operativos. Sin datos personales.
 *
 * Claves: "empresa:<uuid>", "sucursal:<uuid>", "nodo:<uuid>".
 */
final class ProveedorCatalogosOrganizacion extends ProveedorPorInstantanea
{
    public function __construct(private readonly ResolutorSucursalesOperativas $sucursales) {}

    public function seccion(): string
    {
        return 'catalogos';
    }

    protected function instantanea(User $usuario, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        $empresa = DB::table('empresas')->where('id', $dispositivo->empresa_id)
            ->first(['uuid', 'clave', 'nombre_comercial', 'zona_horaria', 'moneda_base']);

        if ($empresa !== null) {
            yield 'empresa:'.$empresa->uuid => [
                'tipo' => 'empresa',
                'uuid' => (string) $empresa->uuid,
                'clave' => (string) $empresa->clave,
                'nombre_comercial' => (string) $empresa->nombre_comercial,
                'zona_horaria' => (string) $empresa->zona_horaria,
                'moneda' => (string) $empresa->moneda_base,
            ];
        }

        $ids = $this->sucursales->de($usuario, $instante);
        if ($ids === []) {
            return;
        }

        $sucursales = Sucursal::query()->whereIn('id', $ids)->orderBy('id')->get();
        $uuids = $sucursales->pluck('uuid', 'id');

        foreach ($sucursales as $s) {
            yield 'sucursal:'.$s->uuid => [
                'tipo' => 'sucursal',
                'uuid' => $s->uuid,
                'codigo' => $s->codigo,
                'nombre' => $s->nombre,
                'estado' => $s->estado->value,
                'telefono' => $s->telefono,
                'zona_horaria' => $s->zona_horaria,
                'domicilio' => trim(implode(' ', array_filter([$s->calle, $s->numero_exterior, $s->colonia, $s->municipio, $s->estado_geografico, $s->codigo_postal]))),
                'latitud' => $s->latitud,
                'longitud' => $s->longitud,
            ];
        }

        $nodos = NodoOperativo::query()->whereIn('sucursal_id', $ids)->orderBy('id')->get();
        foreach ($nodos as $n) {
            yield 'nodo:'.$n->uuid => [
                'tipo' => 'nodo',
                'uuid' => $n->uuid,
                'sucursal_uuid' => (string) $uuids[$n->sucursal_id],
                'codigo' => $n->codigo,
                'nombre' => $n->nombre,
                'estado_operativo' => $n->estado_operativo->value,
                'latitud' => $n->latitud,
                'longitud' => $n->longitud,
            ];
        }
    }
}
