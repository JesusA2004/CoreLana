<?php

namespace App\Dominios\Contabilidad\Servicios;

use App\Dominios\Contabilidad\Enums\NaturalezaCuenta;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Ganchos de conciliación entre el libro mayor y los submayores operativos
 * (cartera, caja, bancos). Saldos en moneda base y con el signo de la naturaleza de la
 * cuenta (una cuenta deudora con más cargos que abonos tiene saldo positivo).
 *
 * Si la cuenta indicada es acumulativa se incluyen todas sus subcuentas.
 * Lecturas siempre en la conexión principal (se usan para decidir correcciones).
 */
final class ConciliacionContable
{
    public function __construct(private readonly ContextoEmpresa $contexto) {}

    /**
     * Saldo contable de una cuenta (y subcuentas) a una fecha.
     */
    public function saldoCuenta(string $codigoCuenta, ?CarbonImmutable $hasta = null): BigDecimal
    {
        $resultado = $this->saldos($codigoCuenta, null, null, null, $hasta, false);

        return $resultado[''] ?? BigDecimal::zero()->toScale(2);
    }

    /**
     * Saldo contable del auxiliar de un tercero (p. ej. cuenta 1.2.01, credito #15).
     * Identifique al tercero por id interno o por uuid.
     */
    public function saldoAuxiliar(string $codigoCuenta, string $terceroTipo, ?int $terceroId = null, ?string $terceroUuid = null, ?CarbonImmutable $hasta = null): BigDecimal
    {
        if ($terceroId === null && $terceroUuid === null) {
            throw new ErrorContable('Indique el id o el uuid del tercero.');
        }

        $resultado = $this->saldos($codigoCuenta, $terceroTipo, $terceroId, $terceroUuid, $hasta, false);

        return $resultado[''] ?? BigDecimal::zero()->toScale(2);
    }

    /**
     * Saldos por tercero (id interno) de una cuenta: para conciliar en lote, p. ej. el
     * saldo de capital de cada crédito contra cartera.
     *
     * @return array<int, BigDecimal>
     */
    public function saldosPorTercero(string $codigoCuenta, string $terceroTipo, ?CarbonImmutable $hasta = null): array
    {
        $resultado = [];
        foreach ($this->saldos($codigoCuenta, $terceroTipo, null, null, $hasta, true) as $id => $saldo) {
            $resultado[(int) $id] = $saldo;
        }

        return $resultado;
    }

    /**
     * Compara saldos operativos (id de tercero => saldo según el dominio dueño) contra el
     * libro mayor. Devuelve solo las diferencias (incluye terceros que existen en un lado
     * y no en el otro).
     *
     * @param  array<int, BigNumber|string|int>  $saldosOperativos
     * @return list<array{tercero_id: int, contable: string, operativo: string, diferencia: string}>
     */
    public function diferencias(string $codigoCuenta, string $terceroTipo, array $saldosOperativos, ?CarbonImmutable $hasta = null): array
    {
        $contables = $this->saldosPorTercero($codigoCuenta, $terceroTipo, $hasta);
        $ids = array_unique(array_merge(array_keys($contables), array_keys($saldosOperativos)));
        sort($ids);

        $diferencias = [];
        foreach ($ids as $id) {
            $contable = $contables[$id] ?? BigDecimal::zero();
            $operativo = Decimal::de($saldosOperativos[$id] ?? '0');
            if (! $contable->isEqualTo($operativo)) {
                $diferencias[] = [
                    'tercero_id' => $id,
                    'contable' => (string) $contable->toScale(2),
                    'operativo' => (string) $operativo->toScale(2),
                    'diferencia' => (string) $contable->minus($operativo)->toScale(2),
                ];
            }
        }

        return $diferencias;
    }

    /**
     * @return array<int|string, BigDecimal>
     */
    private function saldos(string $codigoCuenta, ?string $terceroTipo, ?int $terceroId, ?string $terceroUuid, ?CarbonImmutable $hasta, bool $agruparPorTercero): array
    {
        $empresaId = $this->contexto->idRequerido();
        $cuenta = DB::selectOne(
            'SELECT c.id, c.naturaleza FROM cuentas_contables c
               JOIN catalogos_contables cat ON cat.id = c.catalogo_id AND cat.vigente
              WHERE c.empresa_id = ? AND c.codigo = ?',
            [$empresaId, $codigoCuenta]
        ) ?? throw new ErrorContable("La cuenta {$codigoCuenta} no existe en el catálogo vigente.");

        $condiciones = ['p.empresa_id = ?', 'p.cuenta_id IN (SELECT id FROM sub)'];
        $parametros = [$cuenta->id, $empresaId];
        if ($terceroTipo !== null) {
            $condiciones[] = 'p.tercero_tipo = ?';
            $parametros[] = $terceroTipo;
        }
        if ($terceroId !== null) {
            $condiciones[] = 'p.tercero_id = ?';
            $parametros[] = $terceroId;
        }
        if ($terceroUuid !== null) {
            $condiciones[] = 'p.tercero_uuid = ?';
            $parametros[] = strtolower($terceroUuid);
        }
        if ($hasta !== null) {
            $condiciones[] = 'p.fecha_contable <= ?';
            $parametros[] = $hasta->toDateString();
        }
        if ($agruparPorTercero) {
            $condiciones[] = 'p.tercero_id IS NOT NULL';
        }

        $clave = $agruparPorTercero ? 'p.tercero_id' : "''";
        $filas = DB::select(
            'WITH RECURSIVE sub AS (
                SELECT id FROM cuentas_contables WHERE id = ?
                UNION ALL
                SELECT c.id FROM cuentas_contables c JOIN sub ON c.padre_id = sub.id
             )
             SELECT '.$clave.' AS clave,
                    SUM(CASE WHEN p.cargo > 0 THEN p.importe_moneda_base ELSE -p.importe_moneda_base END) AS neto
               FROM partidas_contables p
               JOIN polizas po ON po.id = p.poliza_id AND po.estado = \'contabilizada\'
              WHERE '.implode(' AND ', $condiciones).'
              GROUP BY 1',
            $parametros
        );

        $deudora = $cuenta->naturaleza === NaturalezaCuenta::Deudora->value;
        $resultado = [];
        foreach ($filas as $fila) {
            $neto = BigDecimal::of((string) $fila->neto)->toScale(2);
            $resultado[$fila->clave] = $deudora ? $neto : $neto->negated();
        }

        return $resultado;
    }
}
