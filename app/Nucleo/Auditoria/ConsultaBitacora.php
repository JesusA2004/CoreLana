<?php

declare(strict_types=1);

namespace App\Nucleo\Auditoria;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * Consulta de solo lectura de bitacoras_auditoria (docs/auditoria.md).
 *
 *  - Siempre filtra por empresa (la del contexto, la pasa el controlador).
 *  - Paginación por cursor sobre (creado_en, id) DESC: creado_en es la llave de partición, de
 *    modo que el rango [desde, hasta) poda particiones y el cursor recorre el índice
 *    (empresa_id, creado_en DESC, id DESC) sin OFFSET.
 *  - Cursor y referencia de detalle son opacos (cifrados con la APP_KEY): nunca se expone el id
 *    interno de la fila.
 *  - Lee del primario (la bitácora se escribe en la misma transacción de la operación auditada y
 *    se consulta justo después en investigaciones).
 */
final class ConsultaBitacora
{
    /**
     * @return array{filas: list<array<string, mixed>>, siguiente: string|null}
     */
    public function buscar(FiltrosBitacora $f): array
    {
        $porPagina = max(1, min(200, $f->porPagina));
        $filas = $this->construir($f)->limit($porPagina + 1)->get()->all();
        $siguiente = null;
        if (count($filas) > $porPagina) {
            $filas = array_slice($filas, 0, $porPagina);
            $ultima = $filas[$porPagina - 1];
            $siguiente = $this->cifrar('c', (string) $ultima->creado_en, (int) $ultima->id);
        }

        return [
            'filas' => array_values(array_map(fn (stdClass $fila) => $this->presentar($fila), $filas)),
            'siguiente' => $siguiente,
        ];
    }

    /** Consulta ordenada (sin LIMIT); pública para verificar el plan (poda de particiones) en pruebas. */
    public function construir(FiltrosBitacora $f): Builder
    {
        $q = $this->base($f->empresaId)
            ->addSelect(DB::raw('(b.valores_antes IS NOT NULL OR b.valores_despues IS NOT NULL) AS tiene_cambios'));

        if ($f->desde !== null) {
            $q->where('b.creado_en', '>=', $f->desde->utc()->format('Y-m-d H:i:s.uP'));
        }
        if ($f->hasta !== null) {
            $q->where('b.creado_en', '<', $f->hasta->utc()->format('Y-m-d H:i:s.uP'));
        }
        if ($f->usuarioId !== null) {
            $q->where('b.usuario_id', $f->usuarioId);
        }
        if ($f->accionPrefijo !== null && $f->accionPrefijo !== '') {
            $q->where('b.accion', 'like', addcslashes($f->accionPrefijo, '\\%_').'%');
        }
        if ($f->recursoTipos !== []) {
            $q->whereIn('b.recurso_tipo', $f->recursoTipos);
        }
        if ($f->recursoUuid !== null) {
            $q->where('b.recurso_uuid', $f->recursoUuid);
        }
        if ($f->ip !== null) {
            $q->whereRaw('b.ip <<= ?::inet', [$f->ip]);
        }
        if ($f->correlacion !== null) {
            $q->where('b.id_correlacion', $f->correlacion);
        }
        if ($f->cursor !== null) {
            [$creadoEn, $id] = $this->descifrar($f->cursor, 'c');
            $q->whereRaw('(b.creado_en, b.id) < (?::timestamptz, ?)', [$creadoEn, $id]);
        }

        return $q->orderByDesc('b.creado_en')->orderByDesc('b.id');
    }

    /**
     * Detalle con valores antes/después (ya enmascarados al escribir) y sus diferencias.
     *
     * @return array<string, mixed>|null
     */
    public function detalle(int $empresaId, string $referencia): ?array
    {
        [$creadoEn, $id] = $this->descifrar($referencia, 'r');

        $fila = $this->base($empresaId)
            ->addSelect(['b.valores_antes', 'b.valores_despues', 'b.metadatos', 'b.agente_usuario'])
            ->where('b.id', $id)
            ->whereRaw('b.creado_en = ?::timestamptz', [$creadoEn])
            ->first();

        if ($fila === null) {
            return null;
        }

        $antes = self::decodificar($fila->valores_antes);
        $despues = self::decodificar($fila->valores_despues);
        $fila->tiene_cambios = $antes !== null || $despues !== null;

        return $this->presentar($fila) + [
            'valores_antes' => $antes,
            'valores_despues' => $despues,
            'diferencias' => self::diferencias($antes ?? [], $despues ?? []),
            'metadatos' => self::decodificar($fila->metadatos),
            'agente_usuario' => $fila->agente_usuario,
        ];
    }

    /**
     * Diferencias campo a campo (claves anidadas en notación de punto).
     *
     * @param  array<mixed>  $antes
     * @param  array<mixed>  $despues
     * @return list<array{campo: string, antes: mixed, despues: mixed}>
     */
    public static function diferencias(array $antes, array $despues): array
    {
        $a = Arr::dot($antes);
        $d = Arr::dot($despues);
        $campos = array_unique([...array_keys($a), ...array_keys($d)]);
        sort($campos);

        $diferencias = [];
        foreach ($campos as $campo) {
            $va = $a[$campo] ?? null;
            $vd = $d[$campo] ?? null;
            if ($va !== $vd) {
                $diferencias[] = ['campo' => (string) $campo, 'antes' => $va, 'despues' => $vd];
            }
        }

        return $diferencias;
    }

    private function base(int $empresaId): Builder
    {
        return DB::table('bitacoras_auditoria as b')
            ->leftJoin('users as u', 'u.id', '=', 'b.usuario_id')
            ->where('b.empresa_id', $empresaId)
            ->select([
                'b.id', 'b.creado_en', 'b.accion', 'b.recurso_tipo', 'b.recurso_uuid', 'b.ip', 'b.id_correlacion',
                'u.uuid as usuario_uuid', 'u.name as usuario_nombre',
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentar(stdClass $fila): array
    {
        return [
            'referencia' => $this->cifrar('r', (string) $fila->creado_en, (int) $fila->id),
            'creado_en' => CarbonImmutable::parse((string) $fila->creado_en)->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'accion' => $fila->accion,
            'entidad' => $fila->recurso_uuid === null && $fila->recurso_tipo === null ? null : [
                'tipo' => CatalogoEntidadesAuditables::alias($fila->recurso_tipo),
                'uuid' => $fila->recurso_uuid,
            ],
            'usuario' => $fila->usuario_uuid === null ? null : ['uuid' => $fila->usuario_uuid, 'nombre' => $fila->usuario_nombre],
            'ip' => $fila->ip,
            'id_correlacion' => $fila->id_correlacion,
            'tiene_cambios' => (bool) $fila->tiene_cambios,
        ];
    }

    private function cifrar(string $tipo, string $creadoEn, int $id): string
    {
        return Crypt::encryptString(json_encode([$tipo, $creadoEn, $id], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function descifrar(string $valor, string $tipo): array
    {
        try {
            $datos = json_decode(Crypt::decryptString($valor), true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw new InvalidArgumentException('Referencia o cursor de bitácora inválido.');
        }

        if (! is_array($datos) || count($datos) !== 3 || $datos[0] !== $tipo || ! is_string($datos[1]) || ! is_int($datos[2])) {
            throw new InvalidArgumentException('Referencia o cursor de bitácora inválido.');
        }

        return [$datos[1], $datos[2]];
    }

    /**
     * @return array<mixed>|null
     */
    private static function decodificar(mixed $json): ?array
    {
        if ($json === null) {
            return null;
        }
        $datos = json_decode((string) $json, true);

        return is_array($datos) ? $datos : null;
    }
}
