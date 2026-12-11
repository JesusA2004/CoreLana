<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cribado de personas contra listas de control activas de la empresa. Criterios:
 *  - documento: curp_hash / rfc_hash iguales (similitud 1);
 *  - nombre: similarity(pg_trgm) entre personas.nombre_completo_busqueda y el nombre normalizado
 *    de la lista ≥ umbral (0.6 por defecto), descartando la coincidencia si AMBAS fechas de
 *    nacimiento existen y difieren.
 * Toda coincidencia nace "pendiente" y exige revisión humana. No duplica (UNIQUE persona+registro).
 */
final class CribadoListas
{
    public function __construct(private readonly ContextoEmpresa $contexto) {}

    /** @return int Coincidencias nuevas */
    public function cribar(?int $listaId, ?int $personaId): int
    {
        $empresa = $this->contexto->idRequerido();
        $umbral = ParametrosRiesgos::umbralSimilitudNombre();
        $filtros = '';
        $params = [$umbral, $empresa];
        if ($listaId !== null) {
            $filtros .= ' AND r.lista_control_id = ?';
            $params[] = $listaId;
        }
        if ($personaId !== null) {
            $filtros .= ' AND p.id = ?';
            $params[] = $personaId;
        }

        // Unión: coincidencias por documento (física o moral) y por nombre (operador % usa el índice GIN).
        $filas = DB::select("
            SELECT persona_id, registro_id, lista_id, max(similitud) AS similitud,
                   bool_or(por_curp) AS por_curp, bool_or(por_rfc) AS por_rfc, bool_or(por_nombre) AS por_nombre, bool_or(por_fecha) AS por_fecha
            FROM (
                SELECT p.id AS persona_id, r.id AS registro_id, r.lista_control_id AS lista_id,
                       CASE WHEN (r.curp_hash IS NOT NULL AND r.curp_hash = pf.curp_hash) OR (r.rfc_hash IS NOT NULL AND r.rfc_hash IN (pf.rfc_hash, pm.rfc_hash))
                            THEN 1.0 ELSE similarity(p.nombre_completo_busqueda, r.nombre_normalizado) END AS similitud,
                       (r.curp_hash IS NOT NULL AND r.curp_hash = pf.curp_hash) AS por_curp,
                       (r.rfc_hash IS NOT NULL AND r.rfc_hash IN (pf.rfc_hash, pm.rfc_hash)) AS por_rfc,
                       (similarity(p.nombre_completo_busqueda, r.nombre_normalizado) >= ?) AS por_nombre,
                       (r.fecha_nacimiento IS NOT NULL AND r.fecha_nacimiento = pf.fecha_nacimiento) AS por_fecha,
                       (r.fecha_nacimiento IS NOT NULL AND pf.fecha_nacimiento IS NOT NULL AND r.fecha_nacimiento <> pf.fecha_nacimiento) AS fecha_distinta
                FROM registros_lista_control r
                JOIN listas_control l ON l.id = r.lista_control_id AND l.activa
                JOIN personas p ON p.empresa_id = r.empresa_id AND p.estado <> 'fusionada'
                LEFT JOIN personas_fisicas pf ON pf.persona_id = p.id
                LEFT JOIN personas_morales pm ON pm.persona_id = p.id
                WHERE r.empresa_id = ?
                  AND ( (r.curp_hash IS NOT NULL AND r.curp_hash = pf.curp_hash)
                     OR (r.rfc_hash IS NOT NULL AND r.rfc_hash IN (pf.rfc_hash, pm.rfc_hash))
                     OR (p.nombre_completo_busqueda % r.nombre_normalizado) )
                  {$filtros}
            ) c
            WHERE por_curp OR por_rfc OR (similitud >= ? AND NOT fecha_distinta)
            GROUP BY persona_id, registro_id, lista_id
        ", [...$params, $umbral]);

        if ($filas === []) {
            return 0;
        }

        $ahora = CarbonImmutable::now();
        $nuevas = 0;
        foreach (array_chunk($filas, 500) as $lote) {
            $nuevas += DB::table('coincidencias_lista')->insertOrIgnore(array_map(fn ($f) => [
                'uuid' => (string) Str::uuid7(),
                'empresa_id' => $empresa,
                'persona_id' => $f->persona_id,
                'lista_control_id' => $f->lista_id,
                'registro_lista_control_id' => $f->registro_id,
                'similitud' => number_format(min(1.0, (float) $f->similitud), 4, '.', ''),
                'criterios' => json_encode(array_values(array_filter([
                    $f->por_curp ? 'curp' : null, $f->por_rfc ? 'rfc' : null, $f->por_nombre ? 'nombre' : null, $f->por_fecha ? 'fecha_nacimiento' : null,
                ]))),
                'estado' => 'pendiente',
                'detectada_en' => $ahora,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ], $lote));
        }

        return $nuevas;
    }
}
