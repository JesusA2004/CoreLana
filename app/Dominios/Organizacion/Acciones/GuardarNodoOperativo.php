<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Enums\EstadoOperativoNodo;
use App\Dominios\Organizacion\Modelos\HistorialAsignacionNodo;
use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\TipoNodo;
use App\Dominios\Organizacion\Servicios\ServicioSuscripcion;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Alta o edición de nodo operativo. El cambio de responsable y de estado tiene acciones propias
 * (AsignarResponsableNodo, CambiarEstadoNodo) porque generan historial.
 */
final class GuardarNodoOperativo
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly ServicioSuscripcion $suscripcion,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @param  array<string, mixed>  $datos  codigo, nombre, limite_efectivo (cadena), latitud, longitud, cobertura (GeoJSON MultiPolygon/Polygon), responsable_usuario_id (solo alta)
     */
    public function ejecutar(?NodoOperativo $nodo, array $datos, ?Sucursal $sucursal = null, ?TipoNodo $tipo = null): NodoOperativo
    {
        if ($nodo === null && ($sucursal === null || $tipo === null)) {
            throw new InvalidArgumentException('Un nodo nuevo requiere sucursal y tipo.');
        }

        if ($tipo !== null && ! $tipo->activo) {
            throw new InvalidArgumentException('El tipo de nodo está inactivo.');
        }

        return DB::transaction(function () use ($nodo, $datos, $sucursal, $tipo): NodoOperativo {
            $nuevo = $nodo === null;

            if ($nuevo) {
                $this->suscripcion->verificarLimite($this->contexto->idRequerido(), 'nodos_operativos', NodoOperativo::query()->count());
            }

            $nodo ??= new NodoOperativo([
                'estado_operativo' => EstadoOperativoNodo::Activo,
                'responsable_usuario_id' => $datos['responsable_usuario_id'] ?? null,
            ]);
            $antes = $nuevo ? null : $nodo->only(['codigo', 'nombre', 'sucursal_id', 'tipo_nodo_id', 'limite_efectivo', 'latitud', 'longitud']);

            $nodo->fill(array_intersect_key($datos, array_flip(['codigo', 'nombre'])));

            if ($sucursal !== null) {
                $nodo->sucursal_id = $sucursal->id;
            }

            if ($tipo !== null) {
                $nodo->tipo_nodo_id = $tipo->id;
            }

            if (array_key_exists('limite_efectivo', $datos)) {
                $nodo->setAttribute('limite_efectivo', $datos['limite_efectivo'] === null ? null : BigDecimal::of((string) $datos['limite_efectivo']));
            }

            if (array_key_exists('latitud', $datos) || array_key_exists('longitud', $datos)) {
                $lat = $datos['latitud'] ?? null;
                $lng = $datos['longitud'] ?? null;
                $nodo->fijarUbicacion($lat === null ? null : (float) $lat, $lng === null ? null : (float) $lng);
            }

            $nodo->save();

            if (array_key_exists('cobertura', $datos)) {
                $this->fijarCobertura($nodo, $datos['cobertura']);
            }

            if ($nuevo) {
                HistorialAsignacionNodo::query()->create([
                    'nodo_operativo_id' => $nodo->id,
                    'responsable_usuario_id' => $nodo->responsable_usuario_id,
                    'estado_operativo' => EstadoOperativoNodo::Activo,
                    'vigente_desde' => now(),
                    'motivo' => 'Alta del nodo',
                    'registrado_por' => Auth::id(),
                ]);
            }

            $nodo->refresh();
            $this->auditoria->registrar($nuevo ? 'organizacion.nodo.creado' : 'organizacion.nodo.editado', $nodo, $antes,
                $nodo->only(['codigo', 'nombre', 'sucursal_id', 'tipo_nodo_id', 'limite_efectivo', 'latitud', 'longitud']));

            return $nodo;
        });
    }

    private function fijarCobertura(NodoOperativo $nodo, mixed $geojson): void
    {
        if ($geojson === null) {
            DB::update('UPDATE nodos_operativos SET cobertura = NULL WHERE id = ?', [$nodo->id]);

            return;
        }

        $json = json_encode($geojson, JSON_THROW_ON_ERROR);
        $valida = DB::selectOne('SELECT ST_IsValid(ST_GeomFromGeoJSON(?)) AS valida', [$json]);

        if (! ($valida->valida ?? false)) {
            throw new InvalidArgumentException('La cobertura no es un polígono válido.');
        }

        DB::update('UPDATE nodos_operativos SET cobertura = ST_Multi(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326))::geography WHERE id = ?', [$json, $nodo->id]);
    }
}
