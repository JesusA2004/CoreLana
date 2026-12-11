<?php

namespace App\Dominios\Contabilidad\Servicios;

use App\Dominios\Contabilidad\Enums\NaturalezaCuenta;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Reportes de lectura del libro mayor: balanza de comprobación, libro mayor, libro
 * diario, estado de resultados y balance general.
 *
 * Todo se agrega en SQL (una consulta por reporte, sin N+1). La conexión es inyectable:
 * por defecto la principal; para reportes masivos/analítica construya el servicio con
 * la conexión 'reportes' (réplica):
 *     app()->makeWith(ReportesContables::class, ['conexion' => 'reportes'])
 * Las operaciones que validan antes de escribir (p. ej. cierre de periodo) usan siempre
 * la conexión principal.
 *
 * Importes en moneda base (importe_moneda_base) salvo que se pida una moneda: entonces se
 * usan los importes originales de las partidas en esa moneda.
 */
final class ReportesContables
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ?string $conexion = null,
    ) {}

    /**
     * Balanza de comprobación con saldo inicial, cargos, abonos y saldo final por cuenta,
     * acumulando a las cuentas padre. Los totales se calculan solo con cuentas de detalle.
     *
     * @return array{
     *     desde: string, hasta: string, moneda: string|null,
     *     cuentas: list<array{codigo: string, nombre: string, nivel: int, naturaleza: string, tipo: string, acepta_movimientos: bool, saldo_inicial: string, cargos: string, abonos: string, saldo_final: string}>,
     *     totales: array{cargos: string, abonos: string, saldo_inicial_deudor: string, saldo_inicial_acreedor: string, saldo_final_deudor: string, saldo_final_acreedor: string},
     *     cuadrada: bool
     * }
     */
    public function balanza(CarbonImmutable $desde, CarbonImmutable $hasta, ?string $moneda = null, bool $soloConSaldoOMovimiento = false): array
    {
        if ($hasta->lessThan($desde)) {
            throw new ErrorContable('El rango de fechas de la balanza es inválido.');
        }

        $empresaId = $this->contexto->idRequerido();
        $catalogoId = $this->catalogoVigenteId();
        [$cargoExpr, $abonoExpr, $filtroMoneda, $paramsMoneda] = $this->expresiones($moneda);

        $filas = $this->db()->select(
            "WITH RECURSIVE mov AS (
                SELECT p.cuenta_id,
                       SUM(CASE WHEN p.fecha_contable < ? THEN {$cargoExpr} - {$abonoExpr} ELSE 0 END) AS neto_inicial,
                       SUM(CASE WHEN p.fecha_contable >= ? THEN {$cargoExpr} ELSE 0 END) AS cargos,
                       SUM(CASE WHEN p.fecha_contable >= ? THEN {$abonoExpr} ELSE 0 END) AS abonos
                  FROM partidas_contables p
                  JOIN polizas po ON po.id = p.poliza_id AND po.estado = 'contabilizada'
                 WHERE p.empresa_id = ? AND p.fecha_contable <= ? {$filtroMoneda}
                 GROUP BY p.cuenta_id
             ), arbol AS (
                SELECT m.cuenta_id AS hoja_id, c.id AS cuenta_id, c.padre_id
                  FROM mov m JOIN cuentas_contables c ON c.id = m.cuenta_id
                UNION ALL
                SELECT a.hoja_id, c.id, c.padre_id
                  FROM arbol a JOIN cuentas_contables c ON c.id = a.padre_id
             ), acumulado AS (
                SELECT a.cuenta_id, SUM(m.neto_inicial) AS neto_inicial, SUM(m.cargos) AS cargos, SUM(m.abonos) AS abonos
                  FROM arbol a JOIN mov m ON m.cuenta_id = a.hoja_id
                 GROUP BY a.cuenta_id
             )
             SELECT c.codigo, c.nombre, c.nivel, c.naturaleza, c.tipo, c.acepta_movimientos,
                    COALESCE(ac.neto_inicial, 0) AS neto_inicial,
                    COALESCE(ac.cargos, 0) AS cargos,
                    COALESCE(ac.abonos, 0) AS abonos
               FROM cuentas_contables c
               LEFT JOIN acumulado ac ON ac.cuenta_id = c.id
              WHERE c.empresa_id = ? AND c.catalogo_id = ?
              ORDER BY c.codigo COLLATE \"C\"",
            array_merge(
                [$desde->toDateString(), $desde->toDateString(), $desde->toDateString(), $empresaId, $hasta->toDateString()],
                $paramsMoneda,
                [$empresaId, $catalogoId],
            )
        );

        $cuentas = [];
        $totalCargos = BigDecimal::zero();
        $totalAbonos = BigDecimal::zero();
        $inicialDeudor = BigDecimal::zero();
        $inicialAcreedor = BigDecimal::zero();
        $finalDeudor = BigDecimal::zero();
        $finalAcreedor = BigDecimal::zero();

        foreach ($filas as $fila) {
            $netoInicial = BigDecimal::of((string) $fila->neto_inicial);
            $cargos = BigDecimal::of((string) $fila->cargos);
            $abonos = BigDecimal::of((string) $fila->abonos);
            $netoFinal = $netoInicial->plus($cargos)->minus($abonos);
            $deudora = $fila->naturaleza === NaturalezaCuenta::Deudora->value;
            $detalle = (bool) $fila->acepta_movimientos;

            if ($detalle) {
                $totalCargos = $totalCargos->plus($cargos);
                $totalAbonos = $totalAbonos->plus($abonos);
                if ($netoInicial->isPositive()) {
                    $inicialDeudor = $inicialDeudor->plus($netoInicial);
                } else {
                    $inicialAcreedor = $inicialAcreedor->plus($netoInicial->negated());
                }
                if ($netoFinal->isPositive()) {
                    $finalDeudor = $finalDeudor->plus($netoFinal);
                } else {
                    $finalAcreedor = $finalAcreedor->plus($netoFinal->negated());
                }
            }

            if ($soloConSaldoOMovimiento && $netoInicial->isZero() && $cargos->isZero() && $abonos->isZero()) {
                continue;
            }

            $cuentas[] = [
                'codigo' => (string) $fila->codigo,
                'nombre' => (string) $fila->nombre,
                'nivel' => (int) $fila->nivel,
                'naturaleza' => (string) $fila->naturaleza,
                'tipo' => (string) $fila->tipo,
                'acepta_movimientos' => $detalle,
                'saldo_inicial' => self::texto($deudora ? $netoInicial : $netoInicial->negated()),
                'cargos' => self::texto($cargos),
                'abonos' => self::texto($abonos),
                'saldo_final' => self::texto($deudora ? $netoFinal : $netoFinal->negated()),
            ];
        }

        return [
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'moneda' => $moneda,
            'cuentas' => $cuentas,
            'totales' => [
                'cargos' => self::texto($totalCargos),
                'abonos' => self::texto($totalAbonos),
                'saldo_inicial_deudor' => self::texto($inicialDeudor),
                'saldo_inicial_acreedor' => self::texto($inicialAcreedor),
                'saldo_final_deudor' => self::texto($finalDeudor),
                'saldo_final_acreedor' => self::texto($finalAcreedor),
            ],
            'cuadrada' => $totalCargos->isEqualTo($totalAbonos)
                && $inicialDeudor->isEqualTo($inicialAcreedor)
                && $finalDeudor->isEqualTo($finalAcreedor),
        ];
    }

    /**
     * Libro mayor de una cuenta (si es acumulativa incluye sus subcuentas) con saldo
     * inicial y saldo corrido por movimiento (función de ventana en SQL).
     *
     * @return array{
     *     cuenta: array{codigo: string, nombre: string, naturaleza: string},
     *     desde: string, hasta: string, saldo_inicial: string, cargos: string, abonos: string, saldo_final: string,
     *     movimientos: list<array{fecha: string, poliza_uuid: string, folio: string|null, tipo_poliza: string, concepto: string, cuenta: string, linea: int, descripcion: string|null, tercero_tipo: string|null, tercero_uuid: string|null, cargo: string, abono: string, saldo: string}>
     * }
     */
    public function libroMayor(string $codigoCuenta, CarbonImmutable $desde, CarbonImmutable $hasta, ?string $moneda = null, int $limite = 5000): array
    {
        $empresaId = $this->contexto->idRequerido();
        $cuenta = $this->db()->selectOne(
            'SELECT id, codigo, nombre, naturaleza FROM cuentas_contables WHERE empresa_id = ? AND catalogo_id = ? AND codigo = ?',
            [$empresaId, $this->catalogoVigenteId(), $codigoCuenta]
        ) ?? throw new ErrorContable("La cuenta {$codigoCuenta} no existe.");

        [$cargoExpr, $abonoExpr, $filtroMoneda, $paramsMoneda] = $this->expresiones($moneda);
        $subcuentas = 'WITH RECURSIVE sub AS (
                SELECT id FROM cuentas_contables WHERE id = ?
                UNION ALL
                SELECT c.id FROM cuentas_contables c JOIN sub ON c.padre_id = sub.id
            )';

        $inicial = $this->db()->selectOne(
            "{$subcuentas}
             SELECT COALESCE(SUM({$cargoExpr} - {$abonoExpr}), 0) AS neto
               FROM partidas_contables p
               JOIN polizas po ON po.id = p.poliza_id AND po.estado = 'contabilizada'
              WHERE p.empresa_id = ? AND p.cuenta_id IN (SELECT id FROM sub) AND p.fecha_contable < ? {$filtroMoneda}",
            array_merge([$cuenta->id, $empresaId, $desde->toDateString()], $paramsMoneda)
        );

        $filas = $this->db()->select(
            "{$subcuentas}
             SELECT p.fecha_contable, po.uuid AS poliza_uuid, po.folio, po.tipo, po.concepto, c.codigo, p.numero_linea,
                    p.descripcion, p.tercero_tipo, p.tercero_uuid,
                    {$cargoExpr} AS cargo, {$abonoExpr} AS abono,
                    SUM({$cargoExpr} - {$abonoExpr}) OVER (ORDER BY p.fecha_contable, po.contabilizada_en, po.id, p.numero_linea ROWS UNBOUNDED PRECEDING) AS acumulado
               FROM partidas_contables p
               JOIN polizas po ON po.id = p.poliza_id AND po.estado = 'contabilizada'
               JOIN cuentas_contables c ON c.id = p.cuenta_id
              WHERE p.empresa_id = ? AND p.cuenta_id IN (SELECT id FROM sub)
                AND p.fecha_contable BETWEEN ? AND ? {$filtroMoneda}
              ORDER BY p.fecha_contable, po.contabilizada_en, po.id, p.numero_linea
              LIMIT ?",
            array_merge([$cuenta->id, $empresaId, $desde->toDateString(), $hasta->toDateString()], $paramsMoneda, [$limite])
        );

        $deudora = $cuenta->naturaleza === NaturalezaCuenta::Deudora->value;
        $netoInicial = BigDecimal::of((string) ($inicial->neto ?? '0'));
        $signo = fn (BigDecimal $neto) => $deudora ? $neto : $neto->negated();

        $movimientos = [];
        $cargos = BigDecimal::zero();
        $abonos = BigDecimal::zero();
        foreach ($filas as $fila) {
            $cargo = BigDecimal::of((string) $fila->cargo);
            $abono = BigDecimal::of((string) $fila->abono);
            $cargos = $cargos->plus($cargo);
            $abonos = $abonos->plus($abono);
            $movimientos[] = [
                'fecha' => substr((string) $fila->fecha_contable, 0, 10),
                'poliza_uuid' => (string) $fila->poliza_uuid,
                'folio' => $fila->folio,
                'tipo_poliza' => (string) $fila->tipo,
                'concepto' => (string) $fila->concepto,
                'cuenta' => (string) $fila->codigo,
                'linea' => (int) $fila->numero_linea,
                'descripcion' => $fila->descripcion,
                'tercero_tipo' => $fila->tercero_tipo,
                'tercero_uuid' => $fila->tercero_uuid,
                'cargo' => self::texto($cargo),
                'abono' => self::texto($abono),
                'saldo' => self::texto($signo($netoInicial->plus(BigDecimal::of((string) $fila->acumulado)))),
            ];
        }

        return [
            'cuenta' => ['codigo' => (string) $cuenta->codigo, 'nombre' => (string) $cuenta->nombre, 'naturaleza' => (string) $cuenta->naturaleza],
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'saldo_inicial' => self::texto($signo($netoInicial)),
            'cargos' => self::texto($cargos),
            'abonos' => self::texto($abonos),
            'saldo_final' => self::texto($signo($netoInicial->plus($cargos)->minus($abonos))),
            'movimientos' => $movimientos,
        ];
    }

    /**
     * Libro diario: pólizas contabilizadas del rango con sus partidas (2 consultas).
     *
     * @return list<array{uuid: string, folio: string|null, tipo: string, fecha: string, concepto: string, moneda: string, poliza_reversada_uuid: string|null, partidas: list<array{linea: int, cuenta: string, nombre_cuenta: string, cargo: string, abono: string, moneda: string, importe_moneda_base: string, descripcion: string|null, tercero_tipo: string|null, tercero_uuid: string|null}>}>
     */
    public function libroDiario(CarbonImmutable $desde, CarbonImmutable $hasta, int $limitePolizas = 1000): array
    {
        $empresaId = $this->contexto->idRequerido();

        $polizas = $this->db()->select(
            "SELECT po.id, po.uuid, po.folio, po.tipo, po.fecha_contable, po.concepto, po.moneda, orig.uuid AS reversada_uuid
               FROM polizas po
               LEFT JOIN polizas orig ON orig.id = po.poliza_reversada_id
              WHERE po.empresa_id = ? AND po.estado = 'contabilizada' AND po.fecha_contable BETWEEN ? AND ?
              ORDER BY po.fecha_contable, po.contabilizada_en, po.id
              LIMIT ?",
            [$empresaId, $desde->toDateString(), $hasta->toDateString(), $limitePolizas]
        );

        if ($polizas === []) {
            return [];
        }

        $ids = array_map(fn ($p) => (int) $p->id, $polizas);
        $marcadores = implode(',', array_fill(0, count($ids), '?'));
        $partidas = $this->db()->select(
            "SELECT p.poliza_id, p.numero_linea, c.codigo, c.nombre, p.cargo, p.abono, p.moneda, p.importe_moneda_base,
                    p.descripcion, p.tercero_tipo, p.tercero_uuid
               FROM partidas_contables p JOIN cuentas_contables c ON c.id = p.cuenta_id
              WHERE p.empresa_id = ? AND p.poliza_id IN ({$marcadores})
              ORDER BY p.poliza_id, p.numero_linea",
            array_merge([$empresaId], $ids)
        );

        $porPoliza = [];
        foreach ($partidas as $p) {
            $porPoliza[(int) $p->poliza_id][] = [
                'linea' => (int) $p->numero_linea,
                'cuenta' => (string) $p->codigo,
                'nombre_cuenta' => (string) $p->nombre,
                'cargo' => (string) $p->cargo,
                'abono' => (string) $p->abono,
                'moneda' => (string) $p->moneda,
                'importe_moneda_base' => (string) $p->importe_moneda_base,
                'descripcion' => $p->descripcion,
                'tercero_tipo' => $p->tercero_tipo,
                'tercero_uuid' => $p->tercero_uuid,
            ];
        }

        return array_values(array_map(fn ($po) => [
            'uuid' => (string) $po->uuid,
            'folio' => $po->folio,
            'tipo' => (string) $po->tipo,
            'fecha' => substr((string) $po->fecha_contable, 0, 10),
            'concepto' => (string) $po->concepto,
            'moneda' => (string) $po->moneda,
            'poliza_reversada_uuid' => $po->reversada_uuid,
            'partidas' => $porPoliza[(int) $po->id] ?? [],
        ], $polizas));
    }

    /**
     * Estado de resultados del rango (moneda base). Excluye pólizas de cierre para que el
     * traspaso de resultados a capital no anule el reporte.
     *
     * @return array{desde: string, hasta: string, ingresos: list<array{codigo: string, nombre: string, importe: string}>, gastos: list<array{codigo: string, nombre: string, importe: string}>, total_ingresos: string, total_gastos: string, resultado: string}
     */
    public function estadoResultados(CarbonImmutable $desde, CarbonImmutable $hasta): array
    {
        $empresaId = $this->contexto->idRequerido();

        $filas = $this->db()->select(
            "SELECT c.codigo, c.nombre, c.tipo,
                    SUM(CASE WHEN p.cargo > 0 THEN p.importe_moneda_base ELSE 0 END) AS cargos,
                    SUM(CASE WHEN p.abono > 0 THEN p.importe_moneda_base ELSE 0 END) AS abonos
               FROM partidas_contables p
               JOIN polizas po ON po.id = p.poliza_id AND po.estado = 'contabilizada' AND po.tipo <> 'cierre'
               JOIN cuentas_contables c ON c.id = p.cuenta_id
              WHERE p.empresa_id = ? AND p.fecha_contable BETWEEN ? AND ? AND c.tipo IN ('ingreso', 'gasto')
              GROUP BY c.codigo, c.nombre, c.tipo
              ORDER BY c.codigo COLLATE \"C\"",
            [$empresaId, $desde->toDateString(), $hasta->toDateString()]
        );

        $ingresos = [];
        $gastos = [];
        $totalIngresos = BigDecimal::zero();
        $totalGastos = BigDecimal::zero();
        foreach ($filas as $fila) {
            $cargos = BigDecimal::of((string) $fila->cargos);
            $abonos = BigDecimal::of((string) $fila->abonos);
            if ($fila->tipo === 'ingreso') {
                $importe = $abonos->minus($cargos);
                $totalIngresos = $totalIngresos->plus($importe);
                $ingresos[] = ['codigo' => (string) $fila->codigo, 'nombre' => (string) $fila->nombre, 'importe' => self::texto($importe)];
            } else {
                $importe = $cargos->minus($abonos);
                $totalGastos = $totalGastos->plus($importe);
                $gastos[] = ['codigo' => (string) $fila->codigo, 'nombre' => (string) $fila->nombre, 'importe' => self::texto($importe)];
            }
        }

        return [
            'desde' => $desde->toDateString(),
            'hasta' => $hasta->toDateString(),
            'ingresos' => $ingresos,
            'gastos' => $gastos,
            'total_ingresos' => self::texto($totalIngresos),
            'total_gastos' => self::texto($totalGastos),
            'resultado' => self::texto($totalIngresos->minus($totalGastos)),
        ];
    }

    /**
     * Balance general a una fecha (moneda base): activo = pasivo + capital + resultado
     * acumulado no traspasado a capital. Las cuentas de orden se excluyen.
     *
     * @return array{fecha: string, activo: string, pasivo: string, capital: string, resultado_no_traspasado: string, cuadra: bool, rubros: list<array{codigo: string, nombre: string, tipo: string, saldo: string}>}
     */
    public function balanceGeneral(CarbonImmutable $fecha): array
    {
        $balanza = $this->balanza(CarbonImmutable::create(1900, 1, 1), $fecha);

        $totales = ['activo' => BigDecimal::zero(), 'pasivo' => BigDecimal::zero(), 'capital' => BigDecimal::zero(), 'ingreso' => BigDecimal::zero(), 'gasto' => BigDecimal::zero()];
        $rubros = [];
        foreach ($balanza['cuentas'] as $cuenta) {
            if ($cuenta['tipo'] === 'orden') {
                continue;
            }
            if ($cuenta['nivel'] <= 2 && in_array($cuenta['tipo'], ['activo', 'pasivo', 'capital'], true)) {
                $rubros[] = ['codigo' => $cuenta['codigo'], 'nombre' => $cuenta['nombre'], 'tipo' => $cuenta['tipo'], 'saldo' => $cuenta['saldo_final']];
            }
            if (! $cuenta['acepta_movimientos']) {
                continue;
            }
            // Saldo con signo de la naturaleza habitual del tipo (las complementarias restan).
            $saldo = BigDecimal::of($cuenta['saldo_final']);
            $habitual = match ($cuenta['tipo']) {
                'activo', 'gasto' => 'deudora',
                default => 'acreedora',
            };
            $totales[$cuenta['tipo']] = $totales[$cuenta['tipo']]->plus($cuenta['naturaleza'] === $habitual ? $saldo : $saldo->negated());
        }

        $resultado = $totales['ingreso']->minus($totales['gasto']);

        return [
            'fecha' => $fecha->toDateString(),
            'activo' => self::texto($totales['activo']),
            'pasivo' => self::texto($totales['pasivo']),
            'capital' => self::texto($totales['capital']),
            'resultado_no_traspasado' => self::texto($resultado),
            'cuadra' => $totales['activo']->isEqualTo($totales['pasivo']->plus($totales['capital'])->plus($resultado)),
            'rubros' => $rubros,
        ];
    }

    private function catalogoVigenteId(): int
    {
        $fila = $this->db()->selectOne('SELECT id FROM catalogos_contables WHERE empresa_id = ? AND vigente', [$this->contexto->idRequerido()]);
        if ($fila === null) {
            throw new ErrorContable('La empresa no tiene catálogo contable vigente.');
        }

        return (int) $fila->id;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: list<string>}
     */
    private function expresiones(?string $moneda): array
    {
        if ($moneda === null) {
            return [
                '(CASE WHEN p.cargo > 0 THEN p.importe_moneda_base ELSE 0 END)',
                '(CASE WHEN p.abono > 0 THEN p.importe_moneda_base ELSE 0 END)',
                '',
                [],
            ];
        }

        if (! preg_match('/^[A-Z]{3}$/', $moneda)) {
            throw new ErrorContable("Moneda inválida: {$moneda}.");
        }

        return ['p.cargo', 'p.abono', 'AND p.moneda = ?', [$moneda]];
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->conexion);
    }

    private static function texto(BigDecimal $valor): string
    {
        return (string) $valor->toScale(2);
    }
}
