<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Dominios\Organizacion\Servicios\ServicioSuscripcion;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Alta o actualización de sucursal. Mantiene la consistencia jerárquica:
 * si tiene zona, su región es la de la zona (no se acepta una región distinta).
 */
final class GuardarSucursal
{
    private const CAMPOS = ['codigo', 'nombre', 'prefijo_contrato', 'calle', 'numero_exterior', 'numero_interior', 'colonia', 'municipio',
        'estado_geografico', 'codigo_postal', 'pais', 'telefono', 'responsable_usuario_id', 'zona_horaria'];

    public function __construct(private readonly Auditoria $auditoria, private readonly ServicioSuscripcion $suscripcion) {}

    /**
     * @param  array<string, mixed>  $datos  campos + latitud/longitud + limite_efectivo/limite_desembolso_diario (cadenas decimales)
     * @param  bool  $cambiarUbicacionJerarquica  si false, se conserva región/zona actuales
     */
    public function ejecutar(?Sucursal $sucursal, array $datos, ?Region $region = null, ?Zona $zona = null, bool $cambiarUbicacionJerarquica = true): Sucursal
    {
        if ($zona !== null) {
            if ($region !== null && $zona->region_id !== $region->id) {
                throw new InvalidArgumentException('La zona no pertenece a la región indicada.');
            }

            $region = $zona->region_id === null ? null : Region::query()->findOrFail($zona->region_id);
        }

        return DB::transaction(function () use ($sucursal, $datos, $region, $zona, $cambiarUbicacionJerarquica): Sucursal {
            $nueva = $sucursal === null;

            if ($nueva) {
                $this->suscripcion->verificarLimite((int) app(ContextoEmpresa::class)->idRequerido(), 'sucursales', Sucursal::query()->count());
            }

            $sucursal ??= new Sucursal(['estado' => EstadoUnidad::Activa]);
            $antes = $nueva ? null : $sucursal->only([...self::CAMPOS, 'region_id', 'zona_id', 'latitud', 'longitud']);

            $sucursal->fill(array_intersect_key($datos, array_flip(self::CAMPOS)));

            foreach (['limite_efectivo', 'limite_desembolso_diario'] as $limite) {
                if (array_key_exists($limite, $datos)) {
                    $sucursal->setAttribute($limite, $datos[$limite] === null ? null : BigDecimal::of((string) $datos[$limite]));
                }
            }

            if ($nueva || $cambiarUbicacionJerarquica) {
                $sucursal->region_id = $region?->id;
                $sucursal->zona_id = $zona?->id;
            }

            if (array_key_exists('latitud', $datos) || array_key_exists('longitud', $datos)) {
                $lat = $datos['latitud'] ?? null;
                $lng = $datos['longitud'] ?? null;
                $sucursal->fijarUbicacion($lat === null ? null : (float) $lat, $lng === null ? null : (float) $lng);
            }

            $sucursal->save();
            $sucursal->refresh();

            $despues = $sucursal->only([...self::CAMPOS, 'region_id', 'zona_id', 'latitud', 'longitud']);
            $this->auditoria->registrar($nueva ? 'organizacion.sucursal.creada' : 'organizacion.sucursal.editada', $sucursal, $antes, $despues);

            return $sucursal;
        });
    }
}
