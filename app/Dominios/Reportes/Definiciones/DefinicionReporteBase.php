<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Reportes\Contratos\DefinicionReporte;
use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Enums\FormatoReporte;
use Generator;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * Base de las definiciones de reporte: valores por omisión y utilidades de lectura en streaming.
 *
 * cursorServidor(): cursor de PostgreSQL del lado del servidor (DECLARE … NO SCROLL CURSOR + FETCH n)
 * dentro de una transacción de solo lectura en la conexión de reportes: ni PHP ni libpq retienen el
 * resultado completo, solo un lote. Funciona en una réplica (hot standby). Los parámetros se
 * incrustan con toRawSql() (escapados por PDO) porque DECLARE no admite parámetros enlazados.
 */
abstract class DefinicionReporteBase implements DefinicionReporte
{
    public const LOTE = 1000;

    public function descripcion(): string
    {
        return $this->nombre();
    }

    public function ordenables(): array
    {
        return [];
    }

    public function disenoPredeterminado(): array
    {
        return ['columnas' => array_map(fn (Columna $c) => $c->clave, $this->columnas()), 'agrupar' => [], 'orden' => []];
    }

    public function esLayoutFijo(): bool
    {
        return false;
    }

    public function nombreHoja(): string
    {
        return mb_substr($this->nombre(), 0, 31);
    }

    public function formatos(): array
    {
        return $this->esLayoutFijo() ? [FormatoReporte::Xlsx, FormatoReporte::Csv] : FormatoReporte::cases();
    }

    public function filasTitulo(ContextoReporte $contexto): ?array
    {
        return null;
    }

    public function contar(ContextoReporte $contexto): ?int
    {
        return null;
    }

    /**
     * Aplica el orden pedido (columnas de ordenables() mapeadas a expresiones SQL) + desempate estable.
     *
     * @param  array<string, literal-string>  $expresiones  clave de columna => expresión SQL (constantes del código)
     */
    protected function ordenar(Builder $consulta, ContextoReporte $contexto, array $expresiones, string $desempate): Builder
    {
        foreach ($contexto->orden as [$columna, $direccion]) {
            if (isset($expresiones[$columna])) {
                $consulta->orderByRaw($expresiones[$columna].' '.($direccion === 'desc' ? 'DESC' : 'ASC').' NULLS LAST');
            }
        }

        return $consulta->orderBy($desempate);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    protected function cursorServidor(Connection $db, Builder $consulta, int $lote = self::LOTE): Generator
    {
        $pdo = $db->getPdo();
        $propia = ! $pdo->inTransaction();
        $nombre = 'rep_'.Str::lower(Str::random(12));
        if ($propia) {
            $db->unprepared('BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        }
        try {
            // DECLARE no admite parámetros enlazados: se usa el SQL con valores ya escapados por la gramática.
            $pdo->exec("DECLARE {$nombre} NO SCROLL CURSOR FOR ".$consulta->toRawSql());
            while (true) {
                $filas = $db->select("FETCH {$lote} FROM {$nombre}");
                foreach ($filas as $fila) {
                    yield (array) $fila;
                }
                if (count($filas) < $lote) {
                    break;
                }
            }
            $pdo->exec("CLOSE {$nombre}");
        } finally {
            if ($propia) {
                $db->unprepared('COMMIT');
            }
        }
    }

    /** SI/NO al estilo Lendus. */
    protected static function siNo(mixed $valor): ?string
    {
        return $valor === null ? null : ((bool) $valor ? 'SI' : 'NO');
    }
}
