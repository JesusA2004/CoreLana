<?php

declare(strict_types=1);

namespace App\Nucleo\Auditoria;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Particiones mensuales de bitacoras_auditoria (PARTITION BY RANGE (creado_en) + DEFAULT).
 *
 * crear(): mes actual + N. Si DEFAULT ya contiene filas del rango, no se borran fila por fila
 * (la bitácora es inmutable): se separa DEFAULT, se crean las particiones y un DEFAULT nuevo,
 * se reinsertan las filas por la tabla madre (conservando id con OVERRIDING SYSTEM VALUE), se
 * verifica el conteo y se elimina la tabla DEFAULT anterior. Todo en una transacción.
 *
 * Los límites de las particiones son meses UTC.
 */
final class ParticionesAuditoria
{
    public const TABLA = 'bitacoras_auditoria';

    public const PREFIJO = 'bitacoras_auditoria_';

    private const COLUMNAS = 'id, creado_en, empresa_id, usuario_id, accion, recurso_tipo, recurso_id, recurso_uuid, valores_antes, valores_despues, metadatos, ip, agente_usuario, id_correlacion';

    public static function nombre(CarbonImmutable $mes): string
    {
        return self::PREFIJO.$mes->format('Y_m');
    }

    /**
     * @return list<string> particiones creadas
     */
    public function crear(int $mesesFuturos, ?CarbonImmutable $hoy = null, ?CarbonImmutable $desdeMes = null): array
    {
        $inicio = ($desdeMes ?? $hoy ?? CarbonImmutable::now())->utc()->startOfMonth();
        $fin = ($hoy ?? CarbonImmutable::now())->utc()->startOfMonth()->addMonths(max(0, $mesesFuturos));
        $creadas = [];

        for ($desde = $inicio; $desde->lessThanOrEqualTo($fin); $desde = $desde->addMonth()) {
            $nombre = self::nombre($desde);
            if ($this->existe($nombre)) {
                continue;
            }
            $this->crearMes($desde);
            $creadas[] = $nombre;
        }

        return $creadas;
    }

    public function existe(string $nombre): bool
    {
        return DB::selectOne('SELECT to_regclass(?) AS t', [$nombre])->t !== null;
    }

    /**
     * Particiones mensuales adjuntas, de la más antigua a la más reciente.
     *
     * @return list<array{nombre: string, mes: CarbonImmutable}>
     */
    public function listar(): array
    {
        $filas = DB::select(
            "SELECT c.relname AS nombre FROM pg_inherits i
               JOIN pg_class c ON c.oid = i.inhrelid JOIN pg_class p ON p.oid = i.inhparent
              WHERE p.relname = ? AND c.relname ~ '^bitacoras_auditoria_[0-9]{4}_[0-9]{2}$'
              ORDER BY c.relname",
            [self::TABLA]
        );

        $particiones = [];
        foreach ($filas as $fila) {
            $mes = CarbonImmutable::createFromFormat('Y_m_d H:i:s', substr((string) $fila->nombre, strlen(self::PREFIJO)).'_01 00:00:00', 'UTC');
            if ($mes !== null) {
                $particiones[] = ['nombre' => (string) $fila->nombre, 'mes' => $mes];
            }
        }

        return $particiones;
    }

    /**
     * Particiones cuyo mes terminó hace más de $mesesEnLinea meses.
     *
     * @return list<array{nombre: string, mes: CarbonImmutable}>
     */
    public function archivables(int $mesesEnLinea, ?CarbonImmutable $hoy = null): array
    {
        $limite = ($hoy ?? CarbonImmutable::now())->utc()->startOfMonth()->subMonths(max(1, $mesesEnLinea));

        return array_values(array_filter(
            $this->listar(),
            fn (array $p) => $p['mes']->addMonth()->lessThanOrEqualTo($limite),
        ));
    }

    private function crearMes(CarbonImmutable $desde): void
    {
        $nombre = self::nombre($desde);
        $a = $desde->format('Y-m-d H:i:sP');
        $b = $desde->addMonth()->format('Y-m-d H:i:sP');

        DB::transaction(function () use ($nombre, $a, $b): void {
            $default = self::TABLA.'_default';
            $enDefault = (int) DB::selectOne("SELECT count(*) AS n FROM {$default} WHERE creado_en >= ? AND creado_en < ?", [$a, $b])->n;

            if ($enDefault === 0) {
                DB::statement(sprintf("CREATE TABLE %s PARTITION OF %s FOR VALUES FROM ('%s') TO ('%s')", $nombre, self::TABLA, $a, $b));

                return;
            }

            // DEFAULT tiene filas del rango: reacomodo sin DELETE (ver docblock).
            $total = (int) DB::selectOne("SELECT count(*) AS n FROM {$default}")->n;
            $anterior = $default.'_reacomodo';
            DB::statement(sprintf('ALTER TABLE %s DETACH PARTITION %s', self::TABLA, $default));
            DB::statement("ALTER TABLE {$default} RENAME TO {$anterior}");
            DB::statement(sprintf("CREATE TABLE %s PARTITION OF %s FOR VALUES FROM ('%s') TO ('%s')", $nombre, self::TABLA, $a, $b));
            DB::statement(sprintf('CREATE TABLE %s PARTITION OF %s DEFAULT', $default, self::TABLA));
            $movidas = DB::affectingStatement(sprintf(
                'INSERT INTO %s (%s) OVERRIDING SYSTEM VALUE SELECT %s FROM %s',
                self::TABLA, self::COLUMNAS, self::COLUMNAS, $anterior,
            ));
            if ($movidas !== $total) {
                throw new RuntimeException("Reacomodo de {$default} incompleto: {$movidas} de {$total} filas.");
            }
            DB::statement("DROP TABLE {$anterior}");
        });
    }
}
