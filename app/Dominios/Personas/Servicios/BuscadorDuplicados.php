<?php

namespace App\Dominios\Personas\Servicios;

use App\Dominios\Personas\Modelos\Persona;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * Detección de probables duplicados dentro de la empresa en contexto:
 *  1. Coincidencia exacta por hash de CURP / RFC (certeza).
 *  2. Similitud trigram (pg_trgm, índice GIN) del nombre normalizado + misma fecha de nacimiento.
 * Nunca compara entre empresas.
 */
final class BuscadorDuplicados
{
    public function __construct(
        private readonly HasherPii $hasher,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @return list<array{persona_id: int, uuid: string, nombre_completo: string, motivo: string, similitud: string}>
     */
    public function buscar(?string $nombre, ?string $fechaNacimiento, ?string $curp = null, ?string $rfc = null, ?int $excluirPersonaId = null): array
    {
        $empresaId = $this->contexto->idRequerido();
        $resultados = [];

        foreach (['curp' => $curp, 'rfc' => $rfc] as $campo => $valor) {
            if ($valor === null || $valor === '') {
                continue;
            }
            $hash = $this->hasher->hash($campo, $valor, $empresaId);
            $filas = DB::select(
                "SELECT p.id, p.uuid, p.nombre_completo FROM personas p
                   LEFT JOIN personas_fisicas f ON f.persona_id = p.id
                   LEFT JOIN personas_morales m ON m.persona_id = p.id
                  WHERE p.empresa_id = ? AND p.estado <> 'fusionada'
                    AND (f.{$campo}_hash = ?".($campo === 'rfc' ? ' OR m.rfc_hash = ?' : '').')',
                $campo === 'rfc' ? [$empresaId, $hash, $hash] : [$empresaId, $hash]
            );
            foreach ($filas as $f) {
                $resultados[(int) $f->id] = ['persona_id' => (int) $f->id, 'uuid' => $f->uuid, 'nombre_completo' => $f->nombre_completo, 'motivo' => $campo.'_identico', 'similitud' => '1.000'];
            }
        }

        if ($nombre !== null && $nombre !== '' && $fechaNacimiento !== null) {
            $umbral = (float) config('personas.duplicados.umbral_similitud', 0.55);
            $filas = DB::select(
                "SELECT p.id, p.uuid, p.nombre_completo, similarity(p.nombre_completo_busqueda, ?) AS sim
                   FROM personas p JOIN personas_fisicas f ON f.persona_id = p.id
                  WHERE p.empresa_id = ? AND p.estado <> 'fusionada'
                    AND f.fecha_nacimiento = ?
                    AND p.nombre_completo_busqueda % ?
                    AND similarity(p.nombre_completo_busqueda, ?) >= ?
                  ORDER BY sim DESC LIMIT 20",
                [$n = HasherPii::nombreBusqueda($nombre), $empresaId, $fechaNacimiento, $n, $n, $umbral]
            );
            foreach ($filas as $f) {
                $resultados[(int) $f->id] ??= ['persona_id' => (int) $f->id, 'uuid' => $f->uuid, 'nombre_completo' => $f->nombre_completo, 'motivo' => 'nombre_y_fecha_nacimiento', 'similitud' => number_format((float) $f->sim, 3, '.', '')];
            }
        }

        unset($resultados[$excluirPersonaId ?? 0]);

        return array_values($resultados);
    }

    /**
     * Duplicados probables de una persona ya registrada.
     *
     * @return list<array{persona_id: int, uuid: string, nombre_completo: string, motivo: string, similitud: string}>
     */
    public function dePersona(Persona $persona): array
    {
        $fisica = $persona->fisica;

        return $this->buscar(
            $persona->nombre_completo,
            $fisica?->fecha_nacimiento?->toDateString(),
            $fisica?->curp_cifrado,
            $fisica !== null ? $fisica->rfc_cifrado : $persona->moral?->rfc_cifrado,
            $persona->id,
        );
    }
}
